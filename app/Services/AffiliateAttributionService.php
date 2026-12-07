<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AffiliateAttributionService
{
    public const COOKIE_NAME = 'affiliate_attribution';

    public const WINDOW_DAYS = 7;

    /** @return array{listingId: ?string, destinationPath: ?string, attributionId: string}|null */
    public function recordClick(Request $request, string $token): ?array
    {
        return DB::transaction(function () use ($request, $token): ?array {
            $link = DB::table('affiliate_short_links')
                ->where('token', $token)
                ->where('status', 'active')
                ->select('id', 'affiliate_user_id', 'listing_id', 'destination_path')
                ->first();

            if (! $link
                || ! DB::table('affiliate_accounts')->where('user_id', $link->affiliate_user_id)->where('status', 'approved')->exists()
                || ($link->listing_id !== null
                    && DB::table('affiliate_listing_exclusions')->where('listing_id', $link->listing_id)->exists())) {
                return null;
            }

            $clickedAt = now();
            $expiresAt = $clickedAt->copy()->addDays(self::WINDOW_DAYS);
            $cookieValue = $request->cookie(self::COOKIE_NAME);
            $attribution = is_string($cookieValue) && Str::isUuid($cookieValue)
                ? DB::table('affiliate_attributions')->where('id', $cookieValue)->lockForUpdate()->first()
                : null;

            if ($attribution && Carbon::parse($attribution->expires_at)->isAfter($clickedAt)) {
                DB::table('affiliate_attributions')->where('id', $attribution->id)->update([
                    'affiliate_user_id' => $link->affiliate_user_id,
                    'affiliate_short_link_id' => $link->id,
                    'listing_id' => $link->listing_id,
                    'last_clicked_at' => $clickedAt,
                    'expires_at' => $expiresAt,
                    'updated_at' => $clickedAt,
                ]);
                $attributionId = $attribution->id;
            } else {
                $attributionId = (string) Str::uuid();
                DB::table('affiliate_attributions')->insert([
                    'id' => $attributionId,
                    'affiliate_user_id' => $link->affiliate_user_id,
                    'affiliate_short_link_id' => $link->id,
                    'listing_id' => $link->listing_id,
                    'first_clicked_at' => $clickedAt,
                    'last_clicked_at' => $clickedAt,
                    'expires_at' => $expiresAt,
                    'created_at' => $clickedAt,
                    'updated_at' => $clickedAt,
                ]);
            }

            DB::table('affiliate_clicks')->insert([
                'affiliate_short_link_id' => $link->id,
                'affiliate_attribution_id' => $attributionId,
                'clicked_at' => $clickedAt,
                'created_at' => $clickedAt,
                'updated_at' => $clickedAt,
            ]);

            return [
                'listingId' => $link->listing_id,
                'destinationPath' => $link->destination_path,
                'attributionId' => $attributionId,
            ];
        });
    }

    /** @param array<int, string> $acceptedListingIds */
    public function recordConversion(?string $attributionId, array $acceptedListingIds, string $orderId): bool
    {
        if (! Str::isUuid($attributionId ?? '')) {
            return false;
        }

        return DB::transaction(function () use ($attributionId, $acceptedListingIds, $orderId): bool {
            $attribution = DB::table('affiliate_attributions')->where('id', $attributionId)->lockForUpdate()->first();
            $conversionListingId = $attribution?->listing_id ?? ($acceptedListingIds[0] ?? null);
            if (! is_string($conversionListingId) || ! $this->eligibleAttribution($attribution, $conversionListingId, $acceptedListingIds)) {
                return false;
            }

            if (DB::table('affiliate_conversions')->where('direct_booking_order_id', $orderId)->exists()) {
                return true;
            }

            DB::table('affiliate_conversions')->insert($this->conversionAttributes($attribution, $conversionListingId) + [
                'direct_booking_order_id' => $orderId,
                'partner_checkout_order_id' => null,
                'commission_base_cents' => null,
            ]);

            return true;
        });
    }

    public function recordPartnerConversion(?string $attributionId, string $listingId, string $orderId): bool
    {
        if (! Str::isUuid($attributionId ?? '') || ! preg_match('/\\Aimobsys-crcn-[1-9]\\d{0,8}-[1-9]\\d{0,11}\\z/D', $listingId)) {
            return false;
        }

        return DB::transaction(function () use ($attributionId, $listingId, $orderId): bool {
            $order = DB::table('partner_checkout_orders')->where('id', $orderId)->lockForUpdate()->first();
            if (! $order || $order->supplier_property_id !== $listingId) {
                return false;
            }

            $attribution = DB::table('affiliate_attributions')->where('id', $attributionId)->lockForUpdate()->first();
            if (! $this->eligibleAttribution($attribution, $listingId, [$listingId])) {
                return false;
            }

            if (DB::table('affiliate_conversions')->where('partner_checkout_order_id', $orderId)->exists()) {
                return true;
            }

            DB::table('affiliate_conversions')->insert($this->conversionAttributes($attribution, $listingId, 350) + [
                'direct_booking_order_id' => null,
                'partner_checkout_order_id' => $orderId,
                'commission_base_cents' => $order->payment_cents,
            ]);

            return true;
        });
    }

    /** @param array<int, string> $acceptedListingIds */
    private function eligibleAttribution(?object $attribution, string $listingId, array $acceptedListingIds): bool
    {
        return $attribution !== null
            && Carbon::parse($attribution->expires_at)->isFuture()
            && ($attribution->listing_id === null || in_array($attribution->listing_id, $acceptedListingIds, true))
            && DB::table('affiliate_accounts')->where('user_id', $attribution->affiliate_user_id)->where('status', 'approved')->exists()
            && DB::table('affiliate_short_links')->where('id', $attribution->affiliate_short_link_id)->where('status', 'active')->exists()
            && ! DB::table('affiliate_listing_exclusions')->where('listing_id', $listingId)->exists();
    }

    /** @return array<string, mixed> */
    private function conversionAttributes(object $attribution, string $listingId, ?int $commissionBasisPoints = null): array
    {
        return [
            'affiliate_user_id' => $attribution->affiliate_user_id,
            'affiliate_short_link_id' => $attribution->affiliate_short_link_id,
            'affiliate_attribution_id' => $attribution->id,
            'listing_id' => $listingId,
            'attributed_at' => now(),
            'last_clicked_at' => $attribution->last_clicked_at,
            'commission_basis_points' => $commissionBasisPoints ?? DB::table('affiliate_accounts')->where('user_id', $attribution->affiliate_user_id)->value('commission_basis_points'),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
