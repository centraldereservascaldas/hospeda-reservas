<?php

use App\Jobs\RefreshStaysAccommodationCatalog;
use App\Jobs\WarmStaysOffers;
use App\Services\PartnerCheckoutAvailability;
use App\Services\StaysAccommodationCatalog;
use App\Services\StaysExternalApiClient;
use App\Services\StaysOfferWarmup;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('affiliates:prune-documents', function (): void {
    $cutoff = now();
    $cleared = DB::table('affiliate_applications')->where('documents_expire_at', '<=', $cutoff)
        ->whereNotNull('identity_document')->update([
            'identity_document' => null,
            'identity_extension' => null,
            'company_document' => null,
            'company_extension' => null,
        ]);

    $this->info("Documentos removidos de {$cleared} cadastro(s).");
})->purpose('Remove os arquivos vencidos de candidaturas de afiliados');

Schedule::command('affiliates:prune-documents')->hourly()->withoutOverlapping(10)->onOneServer();
Schedule::call(function (): void {
    DB::table('hospeda_site_events')->where('recorded_at', '<', now()->subDays(90))->delete();
})->name('hospeda:prune-site-measurement')->dailyAt('04:45')->onOneServer()->withoutOverlapping(10);

Schedule::command('direct-booking:recover-reservations')->everyFiveMinutes()->withoutOverlapping(5);
Schedule::command('direct-booking:recover-confirmation-emails')->everyFiveMinutes()->withoutOverlapping(5)->onOneServer();
Schedule::command('direct-booking:prune-expired-resume-tokens')->dailyAt('03:30')->withoutOverlapping(10);
Schedule::command('direct-booking:prune-existing-checkout-recovery-credentials')->dailyAt('03:40')->withoutOverlapping(10);

Schedule::command('partner-checkout:recover-sandbox')->everyFiveMinutes()->withoutOverlapping(5)
    ->when(fn (): bool => app(PartnerCheckoutAvailability::class)->enabled());

Schedule::command('stays:enqueue-affiliate-polling')->everyTenMinutes()->withoutOverlapping(5)
    ->when(fn (): bool => (bool) config('services.stays.affiliate_sync_enabled'));

Schedule::command('stays:process-affiliate-webhooks')->everyMinute()->withoutOverlapping(3)
    ->when(fn (): bool => (bool) config('services.stays.affiliate_sync_enabled'));

Schedule::command('stays:process-general-webhooks')->everyMinute()->withoutOverlapping(3)
    ->when(fn (): bool => (bool) config('services.stays.webhook_enabled'));

Schedule::command('stays:webhook-health')->everyFiveMinutes()->withoutOverlapping(3)->onOneServer()
    ->when(fn (): bool => (bool) config('services.stays.webhook_enabled') || (bool) config('services.stays.affiliate_sync_enabled'));

Schedule::command('stays:sync-discovery')->hourly()->withoutOverlapping(120)->onOneServer()->runInBackground();

Schedule::command('stays:prune-search-cache')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground();

Schedule::job(new RefreshStaysAccommodationCatalog(app(StaysAccommodationCatalog::class)->key()))
    ->everyFiveMinutes()
    ->when(fn (): bool => app(StaysExternalApiClient::class)->isConfigured());

Schedule::job(new WarmStaysOffers(app(StaysOfferWarmup::class)->key()))
    ->everyFiveMinutes()
    ->when(fn (): bool => app(StaysOfferWarmup::class)->enabled());

Schedule::command('lagoa:notify-sales')->everyMinute()->withoutOverlapping(5)->onOneServer()
    ->when(fn (): bool => config('services.lagoa_alerts.enabled') === true);
