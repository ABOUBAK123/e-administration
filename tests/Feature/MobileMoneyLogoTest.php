<?php

namespace Tests\Feature;

use App\Models\ActRequestSubmission;
use App\Models\IssuingAdministration;
use App\Models\MobileMoneyProviderConfig;
use App\Models\RequestedAct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileMoneyLogoTest extends TestCase
{
    use RefreshDatabase;

    private function payload(IssuingAdministration $a, array $extra = []): array
    {
        return array_merge([
            'mm_admin_id' => $a->id, 'mm_admin_type' => 'emitter', 'provider' => 'wave', 'is_active' => '1',
            'endpoint' => 'https://api.wave.com', 'environment' => 'sandbox', 'currency' => 'XOF', 'api_key' => 'k',
        ], $extra);
    }

    public function test_logo_can_be_uploaded_replaced_kept_and_removed(): void
    {
        Storage::fake('public');
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $a = IssuingAdministration::create(['id' => (string) Str::uuid(), 'name' => 'Adm', 'code' => 'A-' . Str::random(5), 'is_active' => true]);

        // Ajout
        $this->post(route('admin.mobile-money.store'), $this->payload($a, ['logo' => UploadedFile::fake()->image('wave.png', 80, 80)]))
            ->assertSessionHasNoErrors();
        $cfg = MobileMoneyProviderConfig::where('provider', 'wave')->firstOrFail();
        $first = $cfg->logo_path;
        $this->assertNotEmpty($first);
        Storage::disk('public')->assertExists($first);
        $this->assertStringContainsString('storage/' . $first, $cfg->logo_url);

        // Mise à jour sans nouveau fichier : le logo est conservé
        $this->post(route('admin.mobile-money.store'), $this->payload($a, ['label' => 'Wave CI']))->assertSessionHasNoErrors();
        $this->assertSame($first, $cfg->fresh()->logo_path);

        // Remplacement : l'ancien fichier est supprimé
        $this->post(route('admin.mobile-money.store'), $this->payload($a, ['logo' => UploadedFile::fake()->image('wave2.jpg', 80, 80)]));
        $second = $cfg->fresh()->logo_path;
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        // Retrait
        $this->post(route('admin.mobile-money.store'), $this->payload($a, ['remove_logo' => '1']));
        $this->assertNull($cfg->fresh()->logo_path);
        Storage::disk('public')->assertMissing($second);
    }

    public function test_invalid_logo_files_are_refused(): void
    {
        Storage::fake('public');
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $a = IssuingAdministration::create(['id' => (string) Str::uuid(), 'name' => 'Adm', 'code' => 'A-' . Str::random(5), 'is_active' => true]);

        $this->post(route('admin.mobile-money.store'), $this->payload($a, ['logo' => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml')]))
            ->assertSessionHasErrors('logo');
        $this->post(route('admin.mobile-money.store'), $this->payload($a, ['logo' => UploadedFile::fake()->image('gros.png')->size(2048)]))
            ->assertSessionHasErrors('logo');
        $this->assertDatabaseCount('mobile_money_provider_configs', 0);
    }

    public function test_logo_is_shown_on_admin_screen_and_public_payment_page(): void
    {
        Storage::fake('public');
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $a = IssuingAdministration::create(['id' => (string) Str::uuid(), 'name' => 'Adm', 'code' => 'A-' . Str::random(5), 'is_active' => true]);
        $this->post(route('admin.mobile-money.store'), $this->payload($a, ['logo' => UploadedFile::fake()->image('wave.png', 80, 80)]));
        $logoUrl = MobileMoneyProviderConfig::where('provider', 'wave')->firstOrFail()->logo_url;

        $this->get(route('admin.index', ['tab' => 'mobile-money', 'mm_admin_type' => 'emitter', 'mm_admin_id' => $a->id]))
            ->assertOk()->assertSee($logoUrl, false);

        $act = RequestedAct::create([
            'id' => (string) Str::uuid(), 'administration_id' => $a->id, 'document_name' => 'Extrait', 'required_documents' => [],
            'applicant_fields' => [], 'is_active' => true, 'is_paid' => true, 'amount' => 2000,
        ]);
        auth()->logout();
        $this->post(route('public.act-requests.store', [$a->id, $act->id]), [
            'applicant_full_name' => 'Jean Test', 'applicant_email' => 'jean@example.com', 'applicant_phone' => '0708091011', 'nni' => '1234567890123',
        ]);
        $submission = ActRequestSubmission::where('requested_act_id', $act->id)->firstOrFail();

        $this->get(route('public.act-requests.payment', $submission->tracking_token))->assertOk()->assertSee($logoUrl, false);
    }
}
