<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChatSettingsSaveTest extends TestCase
{
    use RefreshDatabase;

    public function test_chat_scope_and_toggle_are_saved(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->put(route('admin.settings.save'), [
            'tab' => 'email-notifications', 'chat_enabled' => '1', 'chat_scope' => 'same_admin', 'chat_administration_id' => '',
        ])->assertSessionHasNoErrors();

        $this->assertSame('same_admin', AppSetting::where('key', 'chat_scope')->value('value'));
        $this->assertSame('1', AppSetting::where('key', 'chat_enabled')->value('value'));

        $this->put(route('admin.settings.save'), ['tab' => 'email-notifications', 'chat_enabled' => '0', 'chat_scope' => 'all']);
        $this->assertSame('all', AppSetting::where('key', 'chat_scope')->value('value'));
        $this->assertSame('0', AppSetting::where('key', 'chat_enabled')->value('value'));
    }

    public function test_invalid_chat_scope_is_ignored(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->put(route('admin.settings.save'), ['tab' => 'email-notifications', 'chat_scope' => 'n_importe_quoi']);
        $this->assertNull(AppSetting::where('key', 'chat_scope')->first());
    }
}
