<?php

use App\Http\Controllers\Api\AccommodationController;
use App\Http\Controllers\Api\AdminGrowthController;
use App\Http\Controllers\Api\AdminStaysController;
use App\Http\Controllers\Api\AdminTransactionsController;
use App\Http\Controllers\Api\AdminWorkspaceController;
use App\Http\Controllers\Api\AffiliateAccessController;
use App\Http\Controllers\Api\AffiliateAdminController;
use App\Http\Controllers\Api\AffiliateApplicationController;
use App\Http\Controllers\Api\AffiliateCommissionAdminController;
use App\Http\Controllers\Api\AffiliateDashboardController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\CheckoutCancellationController;
use App\Http\Controllers\Api\CheckoutGuestsController;
use App\Http\Controllers\Api\CheckoutPaymentController;
use App\Http\Controllers\Api\CieloSopController;
use App\Http\Controllers\Api\CieloWebhookController;
use App\Http\Controllers\Api\ExistingReservationCheckoutController;
use App\Http\Controllers\Api\ExistingReservationContractController;
use App\Http\Controllers\Api\GuestReservationController;
use App\Http\Controllers\Api\ImobSysPreviewController;
use App\Http\Controllers\Api\MercadoPagoQrOrderWebhookController;
use App\Http\Controllers\Api\MercadoPagoWebhookController;
use App\Http\Controllers\Api\OwnerAccessController;
use App\Http\Controllers\Api\OwnerAdminController;
use App\Http\Controllers\Api\OwnerDashboardController;
use App\Http\Controllers\Api\PartnerSandboxCheckoutController;
use App\Http\Controllers\Api\PartnerSandboxOperationsController;
use App\Http\Controllers\Api\PropertyMetadataController;
use App\Http\Controllers\Api\PublicLegalPageController;
use App\Http\Controllers\Api\SharedWishlistController;
use App\Http\Controllers\Api\StaysWebhookController;
use App\Http\Controllers\Api\StaysWishlistController;
use App\Http\Middleware\RequireAdminEmailVerification;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

$sessionMiddleware = [
    EncryptCookies::class,
    AddQueuedCookiesToResponse::class,
    StartSession::class,
    PreventRequestForgery::class,
];

Route::post('/metrics/events', [AdminGrowthController::class, 'recordMetric'])->middleware('throttle:120,1,hospeda-metrics');
Route::get('/public/accommodations/{identifier}/reviews', [AdminGrowthController::class, 'publicReviews'])
    ->where('identifier', '[A-Za-z0-9_-]{1,80}')->middleware('throttle:60,1,hospeda-public-reviews');
Route::post('/my-direct-booking-orders/{publicReference}/review', [AdminGrowthController::class, 'submitReview'])
    ->where('publicReference', '[A-Za-z0-9]{40}')->middleware([...$sessionMiddleware, 'auth', 'account.verified', 'throttle:5,1,hospeda-submit-review']);

Route::middleware([...$sessionMiddleware, 'auth', 'account.verified', RequireAdminEmailVerification::class, 'throttle:120,1,hospeda-admin'])->prefix('admin')->group(function (): void {
    Route::get('/session', [AdminWorkspaceController::class, 'session'])->middleware('hospeda.admin');
    Route::middleware('hospeda.admin:equipe')->group(function (): void {
        Route::get('/profiles', [AdminWorkspaceController::class, 'profiles']);
        Route::post('/profiles', [AdminWorkspaceController::class, 'createProfile'])->middleware('throttle:10,1,hospeda-profile-write');
        Route::put('/profiles/{profile}', [AdminWorkspaceController::class, 'updateProfile'])->whereNumber('profile')->middleware('throttle:10,1,hospeda-profile-write');
        Route::put('/members', [AdminWorkspaceController::class, 'assign'])->middleware('throttle:10,1,hospeda-profile-write');
    });
    Route::get('/audit', [AdminWorkspaceController::class, 'audit'])->middleware('hospeda.admin:auditoria');
    Route::get('/reservations', [AdminTransactionsController::class, 'reservations'])->middleware('hospeda.admin:reservas');
    Route::middleware('hospeda.admin:financeiro')->group(function (): void {
        Route::get('/transactions', [AdminTransactionsController::class, 'index']);
        Route::get('/account-movements', [AdminTransactionsController::class, 'movements'])->middleware('throttle:20,1,hospeda-remote-read');
        Route::get('/transactions/{attempt}', [AdminTransactionsController::class, 'show'])->whereUuid('attempt');
    });
    Route::middleware('hospeda.admin:propriedades')->group(function (): void {
        Route::get('/catalog', [AdminStaysController::class, 'catalog']);
        Route::get('/catalog/{kind}/{identifier}', [AdminStaysController::class, 'content'])
            ->whereIn('kind', ['properties', 'listings'])->where('identifier', '[A-Za-z0-9_-]{1,80}')->middleware('throttle:30,1,hospeda-catalog-read');
        Route::post('/catalog/{kind}/{identifier}', [AdminStaysController::class, 'updateContent'])
            ->whereIn('kind', ['properties', 'listings'])->where('identifier', '[A-Za-z0-9_-]{1,80}')->middleware(['hospeda.admin:conteudo', 'throttle:5,1,hospeda-catalog-write']);
        Route::get('/catalog/listings/{identifier}/calendar', [AdminStaysController::class, 'calendar'])
            ->where('identifier', '[A-Za-z0-9_-]{1,80}')->middleware('throttle:30,1,hospeda-catalog-read');
        Route::get('/catalog/listings/{identifier}/reservations', [AdminStaysController::class, 'reservations'])
            ->where('identifier', '[A-Za-z0-9_-]{1,80}')->middleware('throttle:30,1,hospeda-catalog-read');
    });
    Route::get('/owner-requests', [OwnerAdminController::class, 'requests'])->middleware('hospeda.admin:proprietarios');
    Route::middleware('hospeda.admin:afiliados')->group(function (): void {
        Route::get('/affiliate-requests', [AffiliateAdminController::class, 'index']);
        Route::get('/affiliates', [AdminWorkspaceController::class, 'affiliates']);
        Route::get('/commissions', [AffiliateCommissionAdminController::class, 'index']);
        Route::get('/commissions/{id}/events', [AffiliateCommissionAdminController::class, 'events'])->whereNumber('id');
    });
    Route::get('/metrics', [AdminGrowthController::class, 'metrics'])->middleware('hospeda.admin:metricas');
    Route::middleware('hospeda.admin:avaliacoes')->group(function (): void {
        Route::get('/reviews', [AdminGrowthController::class, 'reviews']);
        Route::get('/stays-reviews', [AdminGrowthController::class, 'importedReviews'])->middleware('throttle:20,1,hospeda-remote-read');
        Route::patch('/reviews/{review}', [AdminGrowthController::class, 'moderate'])->whereNumber('review')
            ->middleware(['hospeda.admin:moderacao', 'throttle:15,1,hospeda-review-moderation']);
    });
});

Route::post('/webhooks/stays/affiliate', StaysWebhookController::class)->middleware('throttle:300,1');
Route::post('/webhooks/stays', StaysWebhookController::class)->name('stays.webhook')->middleware('throttle:300,1');

Route::get('/health', fn () => response()->json(['success' => true, 'service' => 'hospeda-reservas-api']));
Route::post('/shared-wishlists', [SharedWishlistController::class, 'store'])->middleware('throttle:10,1');
Route::get('/shared-wishlists/{token}', [SharedWishlistController::class, 'show'])
    ->where('token', '[a-f0-9]{64}')->middleware('throttle:60,1');
Route::get('/public/stays-wishlists/{short}', [StaysWishlistController::class, 'show'])
    ->where('short', '[a-f0-9]{24}')->middleware('throttle:30,1');
Route::prefix('auth')->middleware('throttle:10,1')->group(function () use ($sessionMiddleware): void {
    Route::get('/csrf', [AuthController::class, 'csrf'])->middleware($sessionMiddleware);
    Route::post('/register', [AuthController::class, 'register'])->middleware($sessionMiddleware);
    Route::post('/login', [AuthController::class, 'login'])->middleware($sessionMiddleware);
    Route::post('/request-verification', [AuthController::class, 'requestVerification'])->middleware('throttle:6,1');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware($sessionMiddleware);
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware($sessionMiddleware);
    Route::get('/verify-email/{id}/{hash}', [AuthController::class, 'verify'])->middleware('signed:relative')->name('verification.verify');
});
Route::middleware($sessionMiddleware)->prefix('auth/admin')->group(function (): void {
    Route::post('/email-code', [AuthController::class, 'verifyAdminEmail'])->middleware('throttle:10,1');
    Route::post('/email-code/resend', [AuthController::class, 'resendAdminEmail'])->middleware('throttle:3,10');
});
Route::middleware($sessionMiddleware)->prefix('auth')->group(function (): void {
    Route::get('/user', [AuthController::class, 'current']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::middleware('auth')->group(function (): void {
        Route::post('/email/verification-notification', [AuthController::class, 'resendVerification'])->middleware('throttle:6,1');
    });
});
Route::get('/public/property-metadata/{id}', [PropertyMetadataController::class, 'show'])
    ->where('id', '[A-Za-z0-9_-]+');
Route::get('/public/legal-pages', [PublicLegalPageController::class, 'index']);
Route::get('/public/legal-pages/{slug}', [PublicLegalPageController::class, 'show'])
    ->whereIn('slug', ['privacidade', 'termos', 'cancelamento', 'contrato']);
Route::get('/ready', function () {
    try {
        DB::connection()->select('SELECT 1');

        return response()->json(['success' => true, 'service' => 'hospeda-reservas-api']);
    } catch (Throwable) {
        return response()->json(['success' => false, 'service' => 'hospeda-reservas-api'], 503);
    }
});

Route::get('/resorts', [AccommodationController::class, 'resorts'])->middleware('throttle:stays-public-read');
Route::get('/imobsys/offers', [ImobSysPreviewController::class, 'index'])->middleware('throttle:30,1,hospeda-imobsys-quotes');
Route::get('/accommodations', [AccommodationController::class, 'index'])->middleware('throttle:stays-public-read');
Route::get('/accommodations/{id}/media', [AccommodationController::class, 'media'])
    ->middleware('throttle:30,1,hospeda-property-media');
Route::get('/accommodations/{id}', [AccommodationController::class, 'show'])->middleware('throttle:stays-public-read');
Route::post('/search', [AccommodationController::class, 'search'])->middleware('throttle:stays-public-search');
Route::get('/accommodations/{id}/calendar', [AccommodationController::class, 'calendar'])->middleware('throttle:stays-public-read');
Route::post('/price', [BookingController::class, 'price'])->middleware('throttle:stays-public-search');
Route::middleware(['existing-reservation.owner', 'throttle:existing-reservation-global'])->group(function (): void {
    Route::get('/existing-reservations/{code}/checkout-summary', [ExistingReservationCheckoutController::class, 'show'])->middleware('throttle:existing-reservation-summary');
    Route::post('/existing-reservations/{code}/checkout', [ExistingReservationCheckoutController::class, 'store'])->middleware('throttle:existing-reservation-checkout');
    Route::post('/existing-reservations/{code}/recover', [ExistingReservationCheckoutController::class, 'recover'])->middleware('throttle:existing-reservation-recover');
    Route::post('/existing-reservations/{code}/recovery-credential', [ExistingReservationCheckoutController::class, 'recoveryCredential'])->middleware('throttle:existing-reservation-credential');
});
Route::get('/stays/status', [BookingController::class, 'staysStatus'])->middleware('throttle:10,1');
Route::get('/stays-checkout/readiness', [BookingController::class, 'staysCheckoutReadiness'])
    ->middleware('throttle:30,1');
Route::post('/stays-checkout', [BookingController::class, 'startStaysCheckout'])
    ->middleware('throttle:5,1');

Route::middleware([...$sessionMiddleware, 'auth', 'account.verified'])->group(function (): void {
    Route::get('/affiliate/access', [AffiliateAccessController::class, 'show']);
    Route::post('/affiliate/access', [AffiliateAccessController::class, 'store'])->middleware('throttle:5,1');
    Route::post('/affiliate/application', [AffiliateApplicationController::class, 'store'])->middleware('throttle:5,1');
    Route::get('/affiliate/catalog', [AffiliateAccessController::class, 'catalog'])->middleware('throttle:30,1');
    Route::get('/affiliate/dashboard', [AffiliateDashboardController::class, 'index'])->middleware('throttle:30,1');
    Route::post('/affiliate/links', [AffiliateAccessController::class, 'createDestinationLink'])->middleware('throttle:30,1');
    Route::post('/affiliate/links/{listingId}', [AffiliateAccessController::class, 'link'])->where('listingId', '[A-Za-z0-9_-]{1,100}')->middleware('throttle:30,1');

    Route::post('/auth/sync-stays', [GuestReservationController::class, 'sync']);
    Route::get('/my-reservations', [GuestReservationController::class, 'index']);
    Route::get('/my-direct-booking-orders', [GuestReservationController::class, 'directBookingOrders'])
        ->middleware('throttle:direct-booking-orders');
    Route::get('/my-direct-booking-orders/{publicReference}/checkout', [BookingController::class, 'resumeCheckout'])->middleware('throttle:checkout-resume');
    Route::post('/my-direct-booking-orders/{publicReference}/checkout/guests', [CheckoutGuestsController::class, 'store'])->middleware('throttle:5,1');
    Route::post('/my-direct-booking-orders/{publicReference}/checkout/payments', [CheckoutPaymentController::class, 'store'])->middleware('throttle:5,1');
    Route::post('/my-direct-booking-orders/{publicReference}/checkout/payments/cielo-sop-token', [CheckoutPaymentController::class, 'cieloSopToken'])->middleware('throttle:10,1');
    Route::post('/my-direct-booking-orders/{publicReference}/cancel', [GuestReservationController::class, 'requestDirectBookingCancellation'])->middleware('throttle:5,1');
    Route::post('/my-reservations/{reservationId}/cancel', [GuestReservationController::class, 'cancel']);
    Route::get('/owner/access', [OwnerAccessController::class, 'show']);
    Route::post('/owner/access/request', [OwnerAccessController::class, 'requestAccess']);
    Route::get('/owner/dashboard', [OwnerDashboardController::class, 'show']);
    Route::get('/owner/accounting/entries/{entryId}/details', [OwnerDashboardController::class, 'accountingEntryDetails'])->middleware('throttle:30,1');
    Route::post('/owner/calendar/blocks', [OwnerDashboardController::class, 'storeBlock'])->middleware('throttle:10,1');
});
Route::get('/owner/admin/status', [OwnerAdminController::class, 'status'])->middleware([...$sessionMiddleware, 'auth', 'account.verified', RequireAdminEmailVerification::class]);
Route::middleware([...$sessionMiddleware, 'auth', 'account.verified', RequireAdminEmailVerification::class, 'owner.admin:reviewer'])->prefix('owner/admin')->group(function (): void {
    Route::get('/requests', [OwnerAdminController::class, 'requests']);
    Route::get('/stays-owners', [OwnerAdminController::class, 'staysOwners']);
    Route::post('/approve', [OwnerAdminController::class, 'approve']);
    Route::post('/reject', [OwnerAdminController::class, 'reject']);
});
Route::middleware([...$sessionMiddleware, 'auth', 'account.verified', RequireAdminEmailVerification::class, 'owner.admin'])->prefix('owner/admin')->group(function (): void {
    Route::get('/affiliates', [AffiliateAdminController::class, 'index']);
    Route::get('/affiliates/{userId}/documents/{document}', [AffiliateApplicationController::class, 'download'])
        ->whereUuid('userId')->whereIn('document', ['identity', 'company'])->middleware('throttle:15,1');
    Route::get('/affiliate-listings', [AffiliateAdminController::class, 'listings']);
    Route::post('/affiliate-listings/{listingId}', [AffiliateAdminController::class, 'updateListing'])->where('listingId', '[A-Za-z0-9_-]{1,100}')->middleware('throttle:30,1');
    Route::post('/affiliates/{userId}/status', [AffiliateAdminController::class, 'changeStatus'])->whereUuid('userId')->middleware('throttle:10,1');
    Route::get('/affiliates/approved', [AffiliateAdminController::class, 'approvedAccounts']);
    Route::post('/affiliates/{userId}/approve', [AffiliateAdminController::class, 'approve'])->whereUuid('userId')->middleware('throttle:10,1');
    Route::post('/affiliates/{userId}/rate', [AffiliateAdminController::class, 'updateRate'])->whereUuid('userId')->middleware('throttle:10,1');
    Route::get('/affiliate-commissions', [AffiliateCommissionAdminController::class, 'index']);
    Route::post('/affiliate-commissions/{id}/reconcile-cancellation', [AffiliateCommissionAdminController::class, 'reconcileCancellation'])->whereNumber('id')->middleware('throttle:10,1');
    Route::get('/affiliate-commissions/{id}/reconciliation', [AffiliateCommissionAdminController::class, 'reconciliation'])->whereNumber('id')->middleware('throttle:10,1');
    Route::post('/affiliate-commissions/{id}/verify-stays', [AffiliateCommissionAdminController::class, 'verifyStays'])->whereNumber('id')->middleware('throttle:10,1');
    Route::post('/affiliate-commissions/{id}/confirm-stay', [AffiliateCommissionAdminController::class, 'confirmStay'])->whereNumber('id')->middleware('throttle:10,1');
    Route::get('/affiliate-commissions/{id}/events', [AffiliateCommissionAdminController::class, 'events'])->whereNumber('id');
    Route::post('/affiliate-commissions/{id}/approve', [AffiliateCommissionAdminController::class, 'approve'])->whereNumber('id')->middleware('throttle:10,1');
    Route::post('/affiliate-commissions/{id}/mark-paid', [AffiliateCommissionAdminController::class, 'markPaid'])->whereNumber('id')->middleware('throttle:10,1');

    Route::get('/partner-sandbox/orders', [PartnerSandboxOperationsController::class, 'index']);
    Route::get('/partner-sandbox/orders/{id}/supplier-status', [PartnerSandboxOperationsController::class, 'supplierStatus'])->middleware('throttle:10,1');
    Route::post('/partner-sandbox/orders/{id}/supplier-review', [PartnerSandboxOperationsController::class, 'review'])->middleware('throttle:10,1');
    Route::post('/partner-sandbox/orders/{id}/manual-payment', [PartnerSandboxOperationsController::class, 'record'])->middleware('throttle:10,1');
    Route::get('/partner-checkout/orders', [PartnerSandboxOperationsController::class, 'index']);
    Route::get('/partner-checkout/orders/{id}/supplier-status', [PartnerSandboxOperationsController::class, 'supplierStatus'])->middleware('throttle:10,1');
    Route::post('/partner-checkout/orders/{id}/supplier-review', [PartnerSandboxOperationsController::class, 'review'])->middleware('throttle:10,1');
    Route::post('/partner-checkout/orders/{id}/manual-payment', [PartnerSandboxOperationsController::class, 'record'])->middleware('throttle:10,1');
    Route::get('/direct-booking-orders', [OwnerAdminController::class, 'directBookingOrders']);
    Route::post('/direct-booking-webhooks/{webhookId}/retry', [OwnerAdminController::class, 'retryDirectBookingWebhook'])->middleware('throttle:10,1');
    Route::post('/direct-booking-orders/{publicReference}/start-manual-cancellation', [OwnerAdminController::class, 'startManualDirectBookingCancellation'])->middleware('throttle:10,1');
    Route::post('/direct-booking-orders/{publicReference}/verify-manual-stays-cancellation', [OwnerAdminController::class, 'verifyManualDirectBookingStaysCancellation'])->middleware('throttle:10,1');
    Route::post('/direct-booking-orders/{publicReference}/verify-manual-gateway-refund', [OwnerAdminController::class, 'verifyManualDirectBookingGatewayRefund'])->middleware('throttle:10,1');
    Route::post('/direct-booking-orders/{publicReference}/revoke-resume-token', [OwnerAdminController::class, 'revokeDirectBookingResumeToken'])->middleware('throttle:10,1');
});
Route::post('/checkout', [BookingController::class, 'createCheckoutOrder'])->middleware([EncryptCookies::class, 'throttle:5,1']);
Route::post('/partner-sandbox/checkout', [PartnerSandboxCheckoutController::class, 'store'])->middleware('throttle:5,1');
Route::get('/partner-sandbox/checkout/{reference}', [PartnerSandboxCheckoutController::class, 'show'])->middleware('throttle:checkout-resume');
Route::post('/partner-sandbox/checkout/{reference}/reconcile', [PartnerSandboxCheckoutController::class, 'reconcile'])->middleware('throttle:10,1');
Route::post('/partner-sandbox/checkout/{reference}/payment', [PartnerSandboxCheckoutController::class, 'payment'])->middleware('throttle:5,1');
Route::post('/partner-sandbox/checkout/{reference}/card-token', [PartnerSandboxCheckoutController::class, 'cardToken'])->middleware('throttle:5,1');
Route::post('/partner-checkout', [PartnerSandboxCheckoutController::class, 'store'])->middleware([EncryptCookies::class, 'throttle:5,1']);
Route::get('/partner-checkout/availability', [PartnerSandboxCheckoutController::class, 'availability'])->middleware('throttle:30,1');
Route::get('/partner-checkout/{reference}', [PartnerSandboxCheckoutController::class, 'show'])->middleware('throttle:checkout-resume');
Route::post('/partner-checkout/{reference}/reconcile', [PartnerSandboxCheckoutController::class, 'reconcile'])->middleware('throttle:10,1');
Route::post('/partner-checkout/{reference}/payment', [PartnerSandboxCheckoutController::class, 'payment'])->middleware('throttle:5,1');
Route::post('/partner-checkout/{reference}/card-token', [PartnerSandboxCheckoutController::class, 'cardToken'])->middleware('throttle:5,1');
Route::get('/checkout/terms/{listingId}', [BookingController::class, 'checkoutTerms'])->middleware('throttle:30,1');
Route::get('/checkout/readiness/{listingId}', [BookingController::class, 'checkoutReadiness'])->middleware('throttle:30,1');
Route::get('/checkout/{publicReference}', [BookingController::class, 'resumeCheckout'])->middleware('throttle:checkout-resume');
Route::post('/checkout/{publicReference}/existing-contract', [ExistingReservationContractController::class, 'store'])->middleware('throttle:5,1');
Route::post('/checkout/{publicReference}/guests', [CheckoutGuestsController::class, 'store'])->middleware('throttle:5,1');
Route::post('/checkout/{publicReference}/cielo-checkout', [CheckoutPaymentController::class, 'createCieloCheckout'])->middleware('throttle:5,1');
Route::post('/checkout/{publicReference}/payments', [CheckoutPaymentController::class, 'store'])->middleware('throttle:5,1');
Route::post('/checkout/{publicReference}/payments/cielo-sop-token', [CheckoutPaymentController::class, 'cieloSopToken'])->middleware('throttle:10,1');
Route::post('/checkout/{publicReference}/cancel', [CheckoutCancellationController::class, 'store'])->middleware('throttle:5,1');
Route::get('/checkout/{publicReference}/cielo/sop-token', [CieloSopController::class, 'accessToken'])->middleware('throttle:10,1');
Route::post('/webhooks/cielo-checkout', [CheckoutPaymentController::class, 'cieloCheckoutNotification'])->middleware('throttle:120,1');
Route::post('/webhooks/mercadopago', MercadoPagoWebhookController::class)->middleware('throttle:120,1');
Route::post('/webhooks/mercadopago-site-pix-orders', MercadoPagoQrOrderWebhookController::class)->middleware('throttle:120,1');
Route::post('/webhooks/cielo', CieloWebhookController::class)->middleware('throttle:30,1');

Route::get('/external/v1/content/listings', [AccommodationController::class, 'staysListings'])->middleware('throttle:stays-public-read');
Route::get('/external/v1/content/listings/{id}', [AccommodationController::class, 'staysListing'])->middleware('throttle:stays-public-read');
Route::get('/accommodations/{id}/rooms', [AccommodationController::class, 'rooms'])->middleware('throttle:stays-public-read');
Route::get('/external/v1/content/listing-rooms/{id}', [AccommodationController::class, 'rooms'])->middleware('throttle:stays-public-read');
Route::get('/external/v1/translation/listing-amenities', [AccommodationController::class, 'listingAmenities']);
Route::get('/external/v1/translation/property-amenities', [AccommodationController::class, 'propertyAmenities']);
Route::post('/external/v1/booking/search-listings', [AccommodationController::class, 'searchListings'])->middleware('throttle:stays-public-search');
Route::get('/external/v1/calendar/listing/{id}', [AccommodationController::class, 'legacyCalendar']);
Route::post('/external/v1/booking/calculate-price', [BookingController::class, 'staysPrice'])->middleware('throttle:stays-public-search');
Route::post('/external/v1/book-request', fn () => response()->json(['error' => 'Use o checkout hospedado da Stays.'], 410));
