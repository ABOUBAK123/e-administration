<?php

namespace Tests\Feature;

use App\Models\IssuingAdministration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\TestCase;

class DocumentTypesViewTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_card_renders_for_admin_and_hides_for_plain_user(): void
    {
        $a = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Adm Render', 'code' => 'AR', 'is_active' => true]);
        $errors = new \Illuminate\Support\ViewErrorBag();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $html = View::make('admin.partials.document-types-settings', ['errors' => $errors, 'emitters' => collect([$a]), 'recipients' => collect(), 'adminScope' => ['type' => 'emitter', 'id' => $a->id]])->render();
        $this->assertStringContainsString('Types de documents des agents', $html);
        $this->assertStringContainsString('Personnaliser cette liste', $html);

        $this->actingAs(User::factory()->create(['role' => 'user']));
        $html = View::make('admin.partials.document-types-settings', ['errors' => $errors, 'adminScope' => null])->render();
        $this->assertStringNotContainsString('Types de documents des agents', $html);
    }
}
