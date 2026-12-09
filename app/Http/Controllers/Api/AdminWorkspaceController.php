<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminWorkspaceProfileRequest;
use App\Models\User;
use App\Services\HospedaAdminAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminWorkspaceController extends Controller
{
    public function __construct(private readonly HospedaAdminAccess $access) {}

    public function session(Request $request): JsonResponse
    {
        return response()->json([
            'user' => ['name' => $request->user()->name, 'identityId' => $request->user()->identity_uuid],
            'profile' => $request->attributes->get('hospeda_admin_profile'),
        ]);
    }

    public function profiles(): JsonResponse
    {
        $profiles = DB::table('hospeda_admin_profiles')->orderBy('name')->get()
            ->map(fn (object $profile): array => ['id' => $profile->id, 'name' => $profile->name, 'permissions' => json_decode($profile->permissions, true)]);
        $members = DB::table('hospeda_admin_members as member')->join('users', 'users.id', '=', 'member.user_id')
            ->orderBy('users.name')->get(['users.name', 'users.email', 'member.profile_id']);

        return response()->json([
            'permissions' => HospedaAdminAccess::ASSIGNABLE,
            'presets' => HospedaAdminAccess::PRESETS,
            'profiles' => $profiles,
            'members' => $members,
        ]);
    }

    public function createProfile(AdminWorkspaceProfileRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            $id = DB::table('hospeda_admin_profiles')->insertGetId([
                'name' => $request->validated('name'),
                'permissions' => json_encode($request->validated('permissions'), JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->access->record($request->user(), 'perfil_criado', (string) $id);

            return response()->json(['id' => $id], 201);
        });
    }

    public function updateProfile(AdminWorkspaceProfileRequest $request, int $profile): JsonResponse
    {
        return DB::transaction(function () use ($request, $profile): JsonResponse {
            abort_unless(DB::table('hospeda_admin_profiles')->where('id', $profile)->lockForUpdate()->first(), 404);
            DB::table('hospeda_admin_profiles')->where('id', $profile)->update([
                'name' => $request->validated('name'),
                'permissions' => json_encode($request->validated('permissions'), JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
            $this->access->record($request->user(), 'perfil_atualizado', (string) $profile);

            return response()->json(['id' => $profile]);
        });
    }

    public function assign(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:254'],
            'profileId' => ['present', 'nullable', 'integer', 'exists:hospeda_admin_profiles,id'],
        ]);
        $user = User::query()->where('email', mb_strtolower(trim($data['email'])))->first();
        if (! $user?->hasVerifiedEmail() || ! $user->hasValidIdentityUuid()) {
            return response()->json(['message' => 'A conta precisa existir e ter e-mail confirmado.'], 422);
        }

        DB::transaction(function () use ($request, $user, $data): void {
            if ($data['profileId'] === null) {
                $removed = DB::table('hospeda_admin_members')->where('user_id', $user->getKey())->delete();
                if ($removed !== 0) {
                    $this->access->record($request->user(), 'perfil_revogado', (string) $user->getKey());
                }

                return;
            }

            DB::table('hospeda_admin_members')->upsert([
                'user_id' => $user->getKey(),
                'profile_id' => $data['profileId'],
                'created_at' => now(),
                'updated_at' => now(),
            ], ['user_id'], ['profile_id', 'updated_at']);
            $this->access->record($request->user(), 'perfil_atribuido', $user->getKey().':'.$data['profileId']);
        });

        return response()->json(['success' => true]);
    }

    public function affiliates(Request $request): JsonResponse
    {
        $page = (int) ($request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:5000']])['page'] ?? 1);
        $accounts = DB::table('affiliate_accounts')->whereIn('status', ['approved', 'suspended', 'rejected'])
            ->orderBy('full_name')->orderBy('user_id')->simplePaginate(30, ['user_id', 'full_name', 'nickname', 'status', 'commission_basis_points'], 'page', $page);
        $userIds = $accounts->getCollection()->pluck('user_id');
        $approved = DB::table('affiliate_conversions as conversion')
            ->join('direct_booking_orders as booking', 'booking.id', '=', 'conversion.direct_booking_order_id')
            ->leftJoin('affiliate_stays_syncs as sync', 'sync.direct_booking_order_id', '=', 'booking.id')
            ->whereIn('conversion.affiliate_user_id', $userIds)->where('conversion.status', 'approved')
            ->where('booking.status', 'concluido')->where('booking.payment_status', 'approved')->where('booking.reservation_status', 'booked')
            ->whereDate('booking.check_out', '<', now('America/Sao_Paulo')->toDateString());
        if (config('services.stays.affiliate_sync_enabled')) {
            $approved->where('sync.state', 'matched')->where('sync.reservation_status', 'booked')->where('sync.payment_state', 'verified')
                ->where('sync.checked_at', '>=', now()->subMinutes(20))->whereColumn('sync.order_updated_at', 'booking.updated_at')
                ->whereColumn('sync.checked_at', '>', 'booking.updated_at');
        }
        $balances = $approved->groupBy('conversion.affiliate_user_id')
            ->select('conversion.affiliate_user_id')->selectRaw('SUM(conversion.approved_amount_cents) AS amount')->pluck('amount', 'affiliate_user_id');
        $paid = DB::table('affiliate_conversions')->whereIn('affiliate_user_id', $userIds)->where('status', 'paid')
            ->groupBy('affiliate_user_id')->select('affiliate_user_id')->selectRaw('SUM(approved_amount_cents) AS amount')->pluck('amount', 'affiliate_user_id');
        $items = $accounts->getCollection()->map(fn (object $account): array => [
            ...(array) $account,
            'approved_balance_cents' => (int) ($balances[$account->user_id] ?? 0),
            'paid_cents' => (int) ($paid[$account->user_id] ?? 0),
        ]);

        return response()->json(['accounts' => $items, 'hasMore' => $accounts->hasMorePages()]);
    }

    public function audit(Request $request): JsonResponse
    {
        $rows = DB::table('hospeda_admin_events as event')
            ->leftJoin('users', 'users.id', '=', 'event.actor_id')
            ->orderByDesc('event.id')
            ->simplePaginate(30, ['event.id', 'event.action', 'event.target', 'event.created_at', 'users.name as actor'], 'page',
                (int) ($request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:5000']])['page'] ?? 1));

        return response()->json(['items' => $rows->items(), 'hasMore' => $rows->hasMorePages()]);
    }
}
