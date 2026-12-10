<?php

namespace App\Http\Controllers\Api;

use App\Data\VerifiedGuest;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateAffiliateDestinationLinkRequest;
use App\Models\AffiliateAccount;
use App\Services\AffiliateDestinationUrl;
use App\Services\AffiliateLinkCode;
use App\Services\AffiliateListingCatalog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AffiliateAccessController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $guest = $request->attributes->get('verified_guest');
        if (! $guest instanceof VerifiedGuest) {
            return response()->json(['success' => false, 'code' => 'invalid_session'], 401);
        }

        $account = AffiliateAccount::query()->find($guest->id);

        $response = ['success' => true, 'status' => $account?->status ?? 'none'];
        if (! $account || $account->status === 'pending') {
            $response['documentsRequired'] = (bool) config('services.hospeda.affiliate_documents_enabled');
            $application = DB::table('affiliate_applications')->where('affiliate_user_id', $guest->id)
                ->first(['profile_type', 'company_name', 'promotion_channel', 'documents_expire_at']);
            $response['application'] = $application ? [
                'profileType' => $application->profile_type,
                'companyName' => $application->company_name,
                'promotionChannel' => $application->promotion_channel,
                'documentsCurrent' => AffiliateApplicationController::documentsAreCurrent($application),
            ] : null;
        }
        if (is_string($account?->nickname)) {
            $response['nickname'] = $account->nickname;
        }
        if ($account?->status === 'approved') {
            $response['commissionBasisPoints'] = $account->commission_basis_points;
        }

        return response()->json($response)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $guest = $request->attributes->get('verified_guest');
        if (! $guest instanceof VerifiedGuest) {
            return response()->json(['success' => false, 'code' => 'invalid_session'], 401);
        }

        $account = AffiliateAccount::query()->firstOrCreate(
            ['user_id' => $guest->id],
            ['full_name' => $guest->fullName, 'status' => 'pending'],
        );

        if (in_array($account->status, ['suspended', 'rejected'], true)) {
            return response()->json(['success' => false, 'code' => 'affiliate_access_unavailable'], 403);
        }

        return response()->json(['success' => true, 'status' => $account->status]);
    }

    public function catalog(
        Request $request,
        AffiliateListingCatalog $catalog,
    ): JsonResponse {
        $guest = $request->attributes->get('verified_guest');
        if (! $guest instanceof VerifiedGuest || ! AffiliateAccount::query()->whereKey($guest->id)->where('status', 'approved')->exists()) {
            return response()->json(['success' => false, 'code' => 'affiliate_not_approved'], 403);
        }
        $items = $catalog->get();
        if (! is_array($items)) {
            return response()->json(['success' => false, 'code' => 'catalog_unavailable'], 503);
        }
        $excluded = DB::table('affiliate_listing_exclusions')->pluck('listing_id')->all();
        $items = collect($items)->filter(fn ($item) => is_array($item) && is_string($item['id'] ?? null) && ! in_array($item['id'], $excluded, true))->values();

        return response()->json(['success' => true, 'data' => $items])->header('Cache-Control', 'private, no-store');
    }

    public function link(
        Request $request,
        string $listingId,
        AffiliateListingCatalog $catalog,
    ): JsonResponse {
        $guest = $request->attributes->get('verified_guest');
        if (! $guest instanceof VerifiedGuest) {
            return response()->json(['success' => false, 'code' => 'invalid_session'], 401);
        }
        $account = AffiliateAccount::query()->find($guest->id);
        if (! $account || $account->status !== 'approved') {
            return response()->json(['success' => false, 'code' => 'affiliate_not_approved'], 403);
        }
        if (DB::table('affiliate_listing_exclusions')->where('listing_id', $listingId)->exists()) {
            return response()->json(['success' => false, 'code' => 'listing_not_available'], 404);
        }
        if (str_starts_with($listingId, 'parceiro-crcn-')) {
            return response()->json(['success' => false, 'code' => 'listing_not_available'], 404);
        }
        $lookup = $catalog->find($listingId);
        if (! $lookup['available']) {
            return response()->json(['success' => false, 'code' => 'catalog_unavailable'], 503);
        }
        $listing = $lookup['listing'];
        if (! $listing) {
            return response()->json(['success' => false, 'code' => 'listing_not_available'], 404);
        }
        $link = DB::table('affiliate_short_links')
            ->where('affiliate_user_id', $account->user_id)
            ->where('listing_id', $listingId)
            ->whereNull('destination_key')
            ->where('status', 'active')
            ->first();

        if (! $link) {
            for ($attempt = 0; $attempt < 3 && $link === null; $attempt++) {
                try {
                    DB::transaction(fn () => DB::table('affiliate_short_links')->insert([
                        'id' => (string) Str::uuid(),
                        'affiliate_user_id' => $account->user_id,
                        'token' => AffiliateLinkCode::generate(),
                        'listing_id' => $listingId,
                        'status' => 'active',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]));
                } catch (UniqueConstraintViolationException) {
                    // Another request may have created this link, or a token may have collided.
                }

                $link = DB::table('affiliate_short_links')
                    ->where('affiliate_user_id', $account->user_id)
                    ->where('listing_id', $listingId)
                    ->whereNull('destination_key')
                    ->where('status', 'active')
                    ->first();
            }
        }

        if ($link === null) {
            return response()->json(['success' => false, 'code' => 'short_link_unavailable'], 503);
        }

        return response()->json([
            'success' => true,
            'nickname' => $account->nickname,
            'shortUrl' => rtrim((string) config('app.url'), '/').'/a/'.$link->token,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function createDestinationLink(
        CreateAffiliateDestinationLinkRequest $request,
        AffiliateListingCatalog $affiliateCatalog,
    ): JsonResponse {
        $guest = $request->attributes->get('verified_guest');
        if (! $guest instanceof VerifiedGuest) {
            return response()->json(['success' => false, 'code' => 'invalid_session'], 401);
        }

        $account = AffiliateAccount::query()->find($guest->id);
        if (! $account || $account->status !== 'approved') {
            return response()->json(['success' => false, 'code' => 'affiliate_not_approved'], 403);
        }

        $destinationPath = AffiliateDestinationUrl::normalize($request->validated('destinationUrl'));
        if ($destinationPath === null) {
            return response()->json(['success' => false, 'code' => 'invalid_destination'], 422);
        }

        $listingId = null;
        $destinationRoutePath = parse_url($destinationPath, PHP_URL_PATH) ?: '';
        if (preg_match('#^/apartamento/([A-Za-z0-9_-]{1,100})(?:/|$)#', $destinationRoutePath, $matches)) {
            $listingId = $matches[1];
            if (str_starts_with($listingId, 'parceiro-crcn-')) {
                if (! preg_match('/^parceiro-crcn-([1-9]\d{0,8}-[1-9]\d{0,11})$/D', $listingId, $partner)) {
                    return response()->json(['success' => false, 'code' => 'listing_not_available'], 404);
                }
                $listingId = 'imobsys-crcn-'.$partner[1];
            }
            if (DB::table('affiliate_listing_exclusions')->where('listing_id', $listingId)->exists()) {
                return response()->json(['success' => false, 'code' => 'listing_not_available'], 404);
            }
            $lookup = $affiliateCatalog->find($listingId);
            if (! $lookup['available']) {
                return response()->json(['success' => false, 'code' => 'catalog_unavailable'], 503);
            }
            $listing = $lookup['listing'];
            if (! $listing) {
                return response()->json(['success' => false, 'code' => 'listing_not_available'], 404);
            }

            if ($destinationPath === '/apartamento/'.$listingId) {
                $listingLink = DB::table('affiliate_short_links')
                    ->where('affiliate_user_id', $account->user_id)
                    ->where('listing_id', $listingId)
                    ->whereNull('destination_key')
                    ->where('status', 'active')
                    ->first();

                if ($listingLink) {
                    return response()->json([
                        'success' => true,
                        'shortUrl' => rtrim((string) config('app.url'), '/').'/a/'.$listingLink->token,
                        'destinationPath' => $destinationPath,
                    ])->header('Cache-Control', 'private, no-store');
                }
            }
        }

        $destinationKey = hash('sha256', $destinationPath);
        $link = DB::table('affiliate_short_links')
            ->where('affiliate_user_id', $account->user_id)
            ->where('destination_key', $destinationKey)
            ->where('status', 'active')
            ->first();

        if (! $link) {
            for ($attempt = 0; $attempt < 3 && $link === null; $attempt++) {
                try {
                    DB::transaction(fn () => DB::table('affiliate_short_links')->insert([
                        'id' => (string) Str::uuid(),
                        'affiliate_user_id' => $account->user_id,
                        'token' => AffiliateLinkCode::generate(),
                        'listing_id' => $listingId,
                        'destination_path' => $destinationPath,
                        'destination_key' => $destinationKey,
                        'status' => 'active',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]));
                } catch (UniqueConstraintViolationException) {
                    // A simultaneous request may have created this link, or the token may have collided.
                }

                $link = DB::table('affiliate_short_links')
                    ->where('affiliate_user_id', $account->user_id)
                    ->where('destination_key', $destinationKey)
                    ->where('status', 'active')
                    ->first();
            }
        }

        if ($link === null) {
            return response()->json(['success' => false, 'code' => 'short_link_unavailable'], 503);
        }

        return response()->json([
            'success' => true,
            'shortUrl' => rtrim((string) config('app.url'), '/').'/a/'.$link->token,
            'destinationPath' => $destinationPath,
        ])->header('Cache-Control', 'private, no-store');
    }
}
