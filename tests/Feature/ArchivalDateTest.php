<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\ArchivalSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArchivalDateTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_proposes_archival_dates_and_threshold_combines_with_delay(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $date = now()->subDays(10)->toDateString();

        $this->put(route('admin.settings.save'), [
            'tab' => 'courrier-archiving', 'archival_admin_scope' => '',
            'courrier_archival_days' => '', 'courrier_archival_date' => $date,
            'reception_archival_days' => '365', 'reception_archival_date' => now()->subDays(400)->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->assertSame($date, AppSetting::where('key', 'courrier_archival_date')->value('value'));

        // Date seule : seuil = la date.
        $this->assertSame($date, ArchivalSettings::threshold('courrier', null)->toDateString());
        // Délai (365 j) + date plus ancienne (400 j) : le plus récent des deux = le délai.
        $this->assertSame(now()->subDays(365)->toDateString(), ArchivalSettings::threshold('reception', null)->toDateString());

        // Date plus récente que le délai : la date l'emporte.
        $this->put(route('admin.settings.save'), ['tab' => 'courrier-archiving', 'reception_archival_date' => now()->subDays(30)->toDateString()]);
        $this->assertSame(now()->subDays(30)->toDateString(), ArchivalSettings::threshold('reception', null)->toDateString());

        // Effacer la date : retour au délai seul.
        $this->put(route('admin.settings.save'), ['tab' => 'courrier-archiving', 'courrier_archival_date' => '']);
        $this->assertNull(ArchivalSettings::threshold('courrier', null));
    }

    public function test_future_or_invalid_date_is_refused(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->put(route('admin.settings.save'), ['tab' => 'courrier-archiving', 'courrier_archival_date' => now()->addDays(3)->toDateString()])
            ->assertSessionHasErrors('courrier_archival_date');
        $this->put(route('admin.settings.save'), ['tab' => 'courrier-archiving', 'courrier_archival_date' => '31/12/2020'])
            ->assertSessionHasErrors('courrier_archival_date');
        $this->assertNull(AppSetting::where('key', 'courrier_archival_date')->first());
    }

    public function test_scoped_date_overrides_global_and_screen_renders(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $adm = (string) \Illuminate\Support\Str::uuid();
        AppSetting::create(['key' => 'courrier_archival_date', 'value' => now()->subDays(100)->toDateString()]);
        AppSetting::create(['key' => 'courrier_archival_date:emitter:' . $adm, 'value' => now()->subDays(5)->toDateString()]);

        $this->assertSame(now()->subDays(5)->toDateString(), ArchivalSettings::threshold('courrier', 'emitter:' . $adm)->toDateString());
        $this->assertSame(now()->subDays(100)->toDateString(), ArchivalSettings::threshold('courrier', null)->toDateString());

        $html = $this->get(route('admin.index', ['tab' => 'courrier-archiving']))->assertOk()->getContent();
        $this->assertStringContainsString('name="courrier_archival_date"', $html);
        $this->assertStringContainsString('name="reception_archival_date"', $html);
        $this->assertStringContainsString(now()->subDays(100)->toDateString(), $html);
    }
}
