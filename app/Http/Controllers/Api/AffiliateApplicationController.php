<?php

namespace App\Http\Controllers\Api;

use App\Data\VerifiedGuest;
use App\Http\Controllers\Controller;
use App\Http\Requests\SubmitAffiliateApplicationRequest;
use App\Models\AffiliateAccount;
use App\Services\AffiliateDocumentScanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AffiliateApplicationController extends Controller
{
    public function store(SubmitAffiliateApplicationRequest $request, AffiliateDocumentScanner $scanner): JsonResponse
    {
        $guest = $request->attributes->get('verified_guest');
        abort_unless($guest instanceof VerifiedGuest, 401);

        $existing = AffiliateAccount::query()->find($guest->id);
        abort_if($existing && $existing->status !== 'pending', 409, 'Este cadastro já foi analisado.');

        $data = $request->validated();
        $documents = [
            'identity_document' => null,
            'identity_extension' => null,
            'company_document' => null,
            'company_extension' => null,
            'documents_expire_at' => null,
        ];

        if (config('services.hospeda.affiliate_documents_enabled')) {
            $retentionDays = (int) config('services.hospeda.affiliate_document_retention_days');
            abort_if($retentionDays < 1, 503, 'O envio de documentos está temporariamente indisponível.');
            $identity = $data['identityDocument'];
            $company = $data['companyDocument'] ?? null;
            $documents['identity_document'] = $this->encryptImage($identity, 'identityDocument', $scanner);
            $documents['identity_extension'] = $identity->getMimeType() === 'image/png' ? 'png' : 'jpg';
            if ($company instanceof UploadedFile) {
                $documents['company_document'] = $this->encryptImage($company, 'companyDocument', $scanner);
                $documents['company_extension'] = $company->getMimeType() === 'image/png' ? 'png' : 'jpg';
            }
            $documents['documents_expire_at'] = now()->addDays($retentionDays);
        }

        DB::transaction(function () use ($guest, $data, $documents): void {
            AffiliateAccount::query()->firstOrCreate(
                ['user_id' => $guest->id],
                ['full_name' => $guest->fullName, 'status' => 'pending'],
            );
            $account = AffiliateAccount::query()->whereKey($guest->id)->lockForUpdate()->firstOrFail();
            abort_unless($account->status === 'pending', 409, 'Este cadastro já foi analisado.');
            abort_if(
                ! config('services.hospeda.affiliate_documents_enabled')
                    && DB::table('affiliate_applications')->where('affiliate_user_id', $guest->id)->whereNotNull('documents_expire_at')->exists(),
                503,
                'A edição deste cadastro está temporariamente indisponível.',
            );

            DB::table('affiliate_applications')->upsert([[
                'affiliate_user_id' => $guest->id,
                'version' => (string) Str::uuid(),
                'profile_type' => $data['profileType'],
                'company_name' => $data['companyName'] ?? null,
                'promotion_channel' => $data['promotionChannel'] ?? null,
                ...$documents,
                'created_at' => now(),
                'updated_at' => now(),
            ]], ['affiliate_user_id'], [
                'version', 'profile_type', 'company_name', 'promotion_channel', ...array_keys($documents), 'updated_at',
            ]);
        });

        return response()->json(['success' => true, 'status' => 'pending'])->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, string $userId, string $document): Response
    {
        $reviewer = $request->attributes->get('verified_guest');
        abort_unless($reviewer instanceof VerifiedGuest, 401);
        abort_unless(config('services.hospeda.affiliate_documents_enabled'), 404);
        $version = $request->validate(['version' => ['required', 'uuid']])['version'];
        [$payloadColumn, $extensionColumn] = match ($document) {
            'identity' => ['identity_document', 'identity_extension'],
            'company' => ['company_document', 'company_extension'],
            default => abort(404),
        };

        $application = DB::table('affiliate_applications')
            ->join('affiliate_accounts', 'affiliate_accounts.user_id', '=', 'affiliate_applications.affiliate_user_id')
            ->where('affiliate_user_id', $userId)
            ->where('affiliate_accounts.status', 'pending')
            ->where('version', $version)
            ->where('documents_expire_at', '>', now())
            ->first([$payloadColumn, $extensionColumn]);
        abort_unless($application && is_string($application->{$payloadColumn}), 404);

        $contents = Crypt::decryptString($application->{$payloadColumn});
        Log::notice('affiliate_document_downloaded', [
            'reviewer_id' => $reviewer->id,
            'affiliate_user_id' => $userId,
            'application_version' => $version,
            'document_type' => $document,
        ]);

        return response($contents, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="documento-'.$document.'.'.$application->{$extensionColumn}.'"',
            'Content-Length' => strlen($contents),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function documentsAreCurrent(?object $application): bool
    {
        return $application?->documents_expire_at !== null
            && Carbon::parse($application->documents_expire_at)->isFuture();
    }

    private function encryptImage(UploadedFile $file, string $field, AffiliateDocumentScanner $scanner): string
    {
        $scanner->scan($file, $field);
        $contents = $file->get();
        abort_unless(is_string($contents) && strlen($contents) <= 2 * 1024 * 1024, 422);

        return Crypt::encryptString($contents);
    }
}
