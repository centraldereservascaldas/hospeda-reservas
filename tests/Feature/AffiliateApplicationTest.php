<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\AffiliateApprovedNotification;
use App\Services\AffiliateDocumentScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class AffiliateApplicationTest extends TestCase
{
    use RefreshDatabase;

    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAASwAAAEsAQAAAABRBrPYAAAAIklEQVR42u3BMQEAAADCoPVPbQo/oAAAAAAAAAAAAAAAeBkttAABAZVTBAAAAABJRU5ErkJggg==';

    public function test_verified_user_can_submit_profile_while_document_upload_is_disabled(): void
    {
        $this->postJson('/api/affiliate/application', ['profileType' => 'individual'])->assertUnauthorized();
        $this->actingAs(User::factory()->unverified()->create()->fresh())
            ->postJson('/api/affiliate/application', ['profileType' => 'individual'])->assertForbidden();
        $user = User::factory()->create()->fresh();
        $this->actingAs($user);

        $this->post('/api/affiliate/application', [
            'profileType' => 'individual',
            'identityDocument' => $this->image(),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('identityDocument');
        $this->postJson('/api/affiliate/application', [
            'profileType' => 'individual',
            'promotionChannel' => 'Instagram',
            'status' => 'approved',
        ])->assertOk()->assertJsonPath('status', 'pending');

        $this->getJson('/api/affiliate/access')->assertOk()
            ->assertJsonPath('documentsRequired', false)
            ->assertJsonPath('application.promotionChannel', 'Instagram')
            ->assertJsonMissingPath('application.identityDocument');
        $this->postJson('/api/affiliate/links/JQ08G')->assertForbidden();
    }

    public function test_document_upload_requires_valid_images_and_a_working_scanner(): void
    {
        $this->enableDocuments();
        $this->actingAs(User::factory()->create()->fresh());
        $this->post('/api/affiliate/application', [
            'profileType' => 'individual',
            'identityDocument' => UploadedFile::fake()->createWithContent('document.png', 'Ordinary text'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('identityDocument');
        $this->post('/api/affiliate/application', [
            'profileType' => 'individual',
            'identityDocument' => $this->image()->size(2049),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('identityDocument');
        $this->post('/api/affiliate/application', [
            'profileType' => 'company',
            'companyName' => 'Empresa Exemplo',
            'identityDocument' => $this->image(),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('companyDocument');

        config(['services.hospeda.affiliate_document_scanner' => '/missing/scanner']);
        $this->post('/api/affiliate/application', [
            'profileType' => 'individual',
            'identityDocument' => $this->image(),
        ], ['Accept' => 'application/json'])->assertServiceUnavailable();
        $this->assertDatabaseCount('affiliate_applications', 0);
        $this->assertDatabaseCount('affiliate_accounts', 0);
    }

    public function test_admin_must_review_current_documents_and_expired_files_are_removed(): void
    {
        $this->enableDocuments();
        Notification::fake();
        $this->mock(AffiliateDocumentScanner::class)->shouldReceive('scan')->times(4)->andReturnNull();
        $applicant = User::factory()->create()->fresh();
        $admin = User::factory()->create()->fresh();
        config(['services.hospeda.owner_admin_emails' => [$admin->email]]);
        $this->actingAs($applicant);
        $userId = $applicant->identity_uuid;
        $endpoint = '/api/owner/admin/affiliates/'.$userId;

        $this->submitCompany();
        $submission = DB::table('affiliate_applications')->first();
        $this->assertNotSame(self::PNG_BASE64, $submission->identity_document);
        $this->assertSame('png', $submission->identity_extension);

        $this->getJson($endpoint.'/documents/identity?version='.$submission->version)->assertForbidden();
        $this->actingAs($admin)->getJson('/api/owner/admin/affiliates')->assertOk()
            ->assertJsonPath('accounts.0.application.documentsCurrent', true)
            ->assertJsonMissingPath('accounts.0.application.identity_document');
        $download = $this->get($endpoint.'/documents/identity?version='.$submission->version)
            ->assertOk()->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Disposition', 'attachment; filename="documento-identity.png"');
        $this->assertSame(base64_decode(self::PNG_BASE64), $download->getContent());

        $this->postJson($endpoint.'/approve', ['commissionBasisPoints' => 350])->assertConflict();

        $this->actingAs($applicant);
        $this->submitCompany();
        $this->actingAs($admin)->postJson($endpoint.'/approve', [
            'commissionBasisPoints' => 350,
            'documentsReviewed' => true,
            'applicationVersion' => $submission->version,
        ])->assertConflict();
        $version = DB::table('affiliate_applications')->value('version');
        $this->get($endpoint.'/documents/identity?version='.Str::uuid())->assertNotFound();
        $this->get($endpoint.'/documents/identity?version='.$version)->assertOk();

        $this->travel(8)->days();
        $this->actingAs($admin);
        $this->get($endpoint.'/documents/identity?version='.$version)->assertNotFound();
        $this->postJson($endpoint.'/approve', [
            'commissionBasisPoints' => 350,
            'documentsReviewed' => true,
            'applicationVersion' => $version,
        ])->assertConflict();
        $this->artisan('affiliates:prune-documents')->assertSuccessful();
        $this->assertDatabaseHas('affiliate_applications', [
            'version' => $version,
            'identity_document' => null,
            'company_document' => null,
        ]);
        Notification::assertNothingSent();
    }

    public function test_admin_can_confirm_current_documents_and_approve(): void
    {
        $this->enableDocuments();
        Notification::fake();
        $this->mock(AffiliateDocumentScanner::class)->shouldReceive('scan')->once()->andReturnNull();
        $applicant = User::factory()->create()->fresh();
        $admin = User::factory()->create()->fresh();
        config(['services.hospeda.owner_admin_emails' => [$admin->email]]);
        $this->actingAs($applicant)->post('/api/affiliate/application', [
            'profileType' => 'individual',
            'identityDocument' => $this->image(),
        ], ['Accept' => 'application/json'])->assertOk();

        $version = DB::table('affiliate_applications')->value('version');
        $endpoint = '/api/owner/admin/affiliates/'.$applicant->identity_uuid;
        $this->actingAs($admin)->postJson($endpoint.'/approve', [
            'commissionBasisPoints' => 350,
            'documentsReviewed' => true,
            'applicationVersion' => $version,
        ])->assertOk()->assertJsonPath('status', 'approved');
        $this->get($endpoint.'/documents/identity?version='.$version)->assertNotFound();
        Notification::assertSentToTimes($applicant, AffiliateApprovedNotification::class, 1);
    }

    private function enableDocuments(): void
    {
        config([
            'services.hospeda.affiliate_documents_enabled' => true,
            'services.hospeda.affiliate_document_retention_days' => 7,
        ]);
    }

    private function image(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('document.png', base64_decode(self::PNG_BASE64));
    }

    private function submitCompany(): void
    {
        $this->post('/api/affiliate/application', [
            'profileType' => 'company',
            'companyName' => 'Empresa Exemplo',
            'identityDocument' => $this->image(),
            'companyDocument' => $this->image(),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'pending');
    }
}
