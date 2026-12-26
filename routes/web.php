<?php

use App\Http\Controllers\AffiliateRedirectController;
use App\Http\Controllers\Api\AccommodationController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\MercadoPagoQrOrderWebhookController;
use App\Http\Controllers\CondominiumPageController;
use App\Http\Controllers\LegacyRedirectController;
use App\Http\Controllers\PublicCatalogController;
use App\Http\Controllers\SearchDiscoveryController;
use App\Http\Controllers\SpaController;
use Illuminate\Support\Facades\Route;

Route::post('/webhook/mercado-pago-crcn', MercadoPagoQrOrderWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('webhooks.mercadopago.site-pix-orders');

Route::get('/external/v1/content/listings', [AccommodationController::class, 'staysListings'])->middleware('throttle:stays-public-read');
Route::get('/external/v1/content/listings/{id}', [AccommodationController::class, 'staysListing'])->middleware('throttle:stays-public-read');
Route::get('/external/v1/content/listing-rooms/{id}', [AccommodationController::class, 'rooms'])->middleware('throttle:stays-public-read');
Route::get('/external/v1/translation/listing-amenities', [AccommodationController::class, 'listingAmenities']);
Route::get('/external/v1/translation/property-amenities', [AccommodationController::class, 'propertyAmenities']);
Route::post('/external/v1/booking/search-listings', [AccommodationController::class, 'searchListings'])->middleware('throttle:stays-public-search');
Route::get('/external/v1/calendar/listing/{id}', [AccommodationController::class, 'legacyCalendar']);
Route::post('/external/v1/booking/calculate-price', [BookingController::class, 'staysPrice'])->middleware('throttle:stays-public-search');
Route::post('/external/v1/book-request', fn () => response()->json(['error' => 'Use o checkout hospedado da Stays.'], 410));

Route::get('/condominios', [SpaController::class, 'condominiums'])->name('condominiums.index');
Route::get('/a/{token}', AffiliateRedirectController::class)->where('token', '(?:[A-Za-z0-9]{5}|[A-Za-z0-9]{24})')->middleware('throttle:120,1')->name('affiliate.redirect');
Route::get('/contato', [PublicCatalogController::class, 'contact'])->name('contact.show');
Route::get('/sobre', [PublicCatalogController::class, 'about'])->name('about.show');
Route::post('/contato', [PublicCatalogController::class, 'storeContact'])->middleware('throttle:5,1')->name('contact.store');
Route::get('/pt', [PublicCatalogController::class, 'legacyHome']);
Route::get('/pt/search', [PublicCatalogController::class, 'legacySearch']);
Route::get('/pt/contact', [PublicCatalogController::class, 'legacyContact']);
Route::get('/pt/page/6a19b3f70041957cc73f00ce', fn () => abort(404));
Route::get('/pt/apartments/{page}', [PublicCatalogController::class, 'index'])->whereNumber('page');
Route::get('/pt/apartment/{code}/{slug?}', [PublicCatalogController::class, 'legacyApartment'])
    ->where('code', '[a-zA-Z0-9_-]{1,80}')->where('slug', '[a-zA-Z0-9_-]{1,200}');
Route::get('/pt/terms-and-conditions', [PublicCatalogController::class, 'legacyLegal'])->defaults('slug', 'termos');
Route::get('/pt/politica-de-privacidade', [PublicCatalogController::class, 'legacyLegal'])->defaults('slug', 'privacidade');
Route::get('/pt/building/{id}/{slug?}', [CondominiumPageController::class, 'show'])
    ->where('id', '[a-zA-Z0-9_-]{1,80}')->where('slug', '[a-z0-9-]+')->name('condominiums.show');
Route::get('/condominios/{id}/{slug?}', [CondominiumPageController::class, 'show'])
    ->where('id', '[a-zA-Z0-9_-]{1,80}')->where('slug', '[a-z0-9-]+')->name('condominiums.legacy');

Route::get('/robots.txt', [SearchDiscoveryController::class, 'robots'])->name('seo.robots');
Route::get('/sitemap.xml', [SearchDiscoveryController::class, 'sitemap'])->name('seo.sitemap');
Route::get('/{section}/{slug}', [SearchDiscoveryController::class, 'show'])
    ->whereIn('section', ['destinos', 'guias'])->where('slug', '[a-z0-9-]+')->name('seo.page');

Route::get('/blog/{path?}', fn () => abort(404))->where('path', '.*');

Route::get('/{legacySlug}', LegacyRedirectController::class)
    ->whereIn('legacySlug', array_keys(config('legacy_redirects.condominiums')));

Route::get('/{path?}', SpaController::class)
    ->where('path', '^(?!api(?:/|$)|external(?:/|$)).*');
