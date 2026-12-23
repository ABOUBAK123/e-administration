<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\PersonnelReferenceController;
use App\Http\Controllers\Admin\PersonnelStaffingRequestController;
use App\Models\AdministrationProfile;
use App\Models\User;
use App\Services\Personnel\PersonnelSubAccess;
use App\Services\UserPermissionsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PersonnelSubAccessTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(string $profileName, array $perms): User
    {
        $profile = AdministrationProfile::forceCreate([
            'id' => (string) Str::uuid(), 'name' => $profileName, 'description' => '',
            'permissions' => ['menuPermissions' => $perms],
        ]);

        return User::factory()->create(['role' => 'user', 'profile_id' => $profile->id]);
    }

    public function test_new_keys_are_listed_in_profile_catalog(): void
    {
        $catalog = (new \ReflectionClass(UserPermissionsService::class))->getConstants();
        $flat = collect($catalog)->filter(fn ($v) => is_array($v))->flatMap(fn ($g) => collect($g)->flatMap(fn ($m) => $m['children'] ?? []))->keys()->all();
        foreach (array_keys(PersonnelSubAccess::KEYS) as $key) {
            $this->assertContains($key, $flat, "Clé absente du catalogue : $key");
        }
        $this->assertStringContainsString('personnel.career.staffing-review', file_get_contents(resource_path('views/admin/index.blade.php')));
    }

    public function test_staffing_request_follows_checkbox_when_profile_is_configured(): void
    {
        $withBox = $this->userWith('AGENT COURRIER', ['personnel', 'personnel.career', PersonnelSubAccess::STAFFING_REQUEST]);
        $this->assertTrue(PersonnelStaffingRequestController::canRequest($withBox));
        $this->assertFalse(PersonnelStaffingRequestController::canReview($withBox));

        $review = $this->userWith('AGENT COURRIER', ['personnel', 'personnel.career', PersonnelSubAccess::STAFFING_REVIEW]);
        $this->assertTrue(PersonnelStaffingRequestController::canReview($review));

        // Directeur configuré sans la case : refusé (la case fait autorité)
        $directorNoBox = $this->userWith('DIRECTEUR GENERAL', ['personnel', 'personnel.career', PersonnelSubAccess::EMPLOYEES_LIST]);
        $this->assertFalse(PersonnelStaffingRequestController::canRequest($directorNoBox));
    }

    public function test_legacy_profile_without_new_boxes_keeps_name_based_access(): void
    {
        $director = $this->userWith('DIRECTEUR DES ETUDES', ['personnel', 'personnel.career']);
        $this->assertTrue(PersonnelStaffingRequestController::canRequest($director));
        $plain = $this->userWith('AGENT COURRIER', ['personnel', 'personnel.career']);
        $this->assertFalse(PersonnelStaffingRequestController::canRequest($plain));
    }

    public function test_references_and_super_admin(): void
    {
        $drhConfigured = $this->userWith('DRH', ['personnel', 'personnel.employees', PersonnelSubAccess::EMPLOYEES_LIST]);
        $this->assertFalse(PersonnelReferenceController::canManage($drhConfigured));
        $drhBox = $this->userWith('AGENT COURRIER', ['personnel', 'personnel.employees', PersonnelSubAccess::EMPLOYEES_REFERENCES]);
        $this->assertTrue(PersonnelReferenceController::canManage($drhBox));
        $drhLegacy = $this->userWith('DRH', ['personnel', 'personnel.employees']);
        $this->assertTrue(PersonnelReferenceController::canManage($drhLegacy));

        $super = $this->userWith('SUPER ADMIN', []);
        $this->assertTrue(PersonnelSubAccess::allows($super, PersonnelSubAccess::PLANNING, false));
    }

    public function test_child_box_grants_parent_tab(): void
    {
        $perms = [PersonnelSubAccess::EMPLOYEES_LIST => true, 'personnel' => true];
        $this->assertTrue(PersonnelSubAccess::hasNewChildOf($perms, 'personnel.employees'));
        $this->assertFalse(PersonnelSubAccess::hasNewChildOf($perms, 'personnel.career'));
    }
}
