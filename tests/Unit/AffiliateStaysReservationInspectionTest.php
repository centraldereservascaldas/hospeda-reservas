<?php

namespace Tests\Unit;

use App\Models\DirectBookingOrder;
use App\Services\AffiliateStaysReservationInspection;
use App\Services\DirectStaysReservationMatcher;
use App\Services\StaysExternalApiClient;
use PHPUnit\Framework\TestCase;

class AffiliateStaysReservationInspectionTest extends TestCase
{
    public function test_cancelled_reservation_and_debit_require_review(): void
    {
        $order = new DirectBookingOrder;
        $order->stays_reservation_id = 'reservation-123';
        $stays = $this->createMock(StaysExternalApiClient::class);
        $stays->method('get')->willReturnMap([
            ['/booking/reservations/reservation-123', [], null, ['type' => 'canceled']],
            ['/booking/reservations/reservation-123/payments', [], null, [['type' => 'debit', 'status' => 'completed', '_f_val' => 10]]],
        ]);
        $matcher = $this->createMock(DirectStaysReservationMatcher::class);
        $matcher->method('matches')->willReturn(true);

        $result = (new AffiliateStaysReservationInspection($stays, $matcher))->inspect($order);

        $this->assertSame('review_required', $result['status']);
        $this->assertContains('reservation_not_booked', $result['reasons']);
        $this->assertContains('debit_requires_review', $result['reasons']);
        $this->assertContains('manual_confirmation_required', $result['reasons']);
    }

    public function test_mismatched_reservation_and_unrecognized_payment_are_reported(): void
    {
        $order = new DirectBookingOrder;
        $order->stays_reservation_id = 'reservation-123';
        $stays = $this->createMock(StaysExternalApiClient::class);
        $stays->method('get')->willReturnMap([
            ['/booking/reservations/reservation-123', [], null, ['type' => 'booked']],
            ['/booking/reservations/reservation-123/payments', [], null, [['type' => 'credit', 'status' => 'unknown', '_f_val' => 100]]],
        ]);
        $matcher = $this->createMock(DirectStaysReservationMatcher::class);
        $matcher->method('matches')->willReturn(false);

        $result = (new AffiliateStaysReservationInspection($stays, $matcher))->inspect($order);

        $this->assertContains('reservation_details_mismatch', $result['reasons']);
        $this->assertContains('payment_details_unrecognized', $result['reasons']);
        $this->assertFalse($result['observations']['reservation_matches_order']);
    }

    public function test_missing_external_data_does_not_confirm_the_stay(): void
    {
        $order = new DirectBookingOrder;
        $order->stays_reservation_id = 'reservation-123';
        $stays = $this->createMock(StaysExternalApiClient::class);
        $stays->method('get')->willReturn(null);
        $matcher = $this->createMock(DirectStaysReservationMatcher::class);

        $result = (new AffiliateStaysReservationInspection($stays, $matcher))->inspect($order);

        $this->assertSame('review_required', $result['status']);
        $this->assertSame(['stays_data_unavailable'], $result['reasons']);
    }

    public function test_booked_reservation_with_completed_payment_still_requires_stay_confirmation(): void
    {
        $order = new DirectBookingOrder;
        $order->stays_reservation_id = 'reservation-123';
        $stays = $this->createMock(StaysExternalApiClient::class);
        $stays->method('get')->willReturnMap([
            ['/booking/reservations/reservation-123', [], null, ['type' => 'booked']],
            ['/booking/reservations/reservation-123/payments', [], null, [['type' => 'credit', 'status' => 'completed', '_f_val' => 100]]],
        ]);
        $matcher = $this->createMock(DirectStaysReservationMatcher::class);
        $matcher->method('matches')->willReturn(true);

        $result = (new AffiliateStaysReservationInspection($stays, $matcher))->inspect($order);

        $this->assertSame('review_required', $result['status']);
        $this->assertSame(['manual_confirmation_required'], $result['reasons']);
    }
}
