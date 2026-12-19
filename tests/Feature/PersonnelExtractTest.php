<?php

namespace Tests\Feature;

use App\Models\IssuingAdministration;
use App\Models\PersonnelEmployee;
use App\Models\SubEntity;
use App\Models\User;
use App\Services\PersonnelExtractService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PersonnelExtractTest extends TestCase
{
    use RefreshDatabase;

    private $adm;

    private function emp(string $nom, ?string $gender, ?string $birth, array $meta = [], ?string $job = null, ?string $entity = null, string $status = 'active', $adm = null): PersonnelEmployee
    {
        $adm = $adm ?? $this->adm;

        return PersonnelEmployee::forceCreate([
            'id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $adm->id,
            'employee_number' => 'M-' . Str::random(5), 'first_name' => 'P', 'last_name' => $nom,
            'gender' => $gender, 'birth_date' => $birth, 'metadata' => $meta, 'job_title' => $job,
            'sub_entity_id' => $entity, 'employment_status' => $status,
        ]);
    }

    public function test_filters_by_gender_age_entity_grade_category_and_job(): void
    {
        $this->adm = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Adm X', 'code' => 'AX', 'is_active' => true]);
        $other = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Adm Y', 'code' => 'AY', 'is_active' => true]);
        $ent = SubEntity::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Direction Z', 'code' => 'DZ', 'scope_type' => 'emitter', 'scope_id' => $this->adm->id]);

        $y = fn (int $age) => now()->subYears($age)->subMonths(2)->toDateString();
        $this->emp('AMA', 'F', $y(30), ['grade' => 'G1', 'categorie' => 'A'], 'Attaché', $ent->id);
        $this->emp('BOB', 'M', $y(30), ['grade' => 'G1', 'categorie' => 'B'], 'Attaché', $ent->id);
        $this->emp('CLA', 'Femme', $y(58), ['grade' => 'G2', 'categorie' => 'A'], 'Inspecteur');
        $this->emp('DAN', 'masculin', $y(61), ['grade' => 'G2', 'categorie' => 'A'], 'Inspecteur');
        $this->emp('EVE', null, null, [], null);
        $this->emp('OLD', 'F', $y(30), ['grade' => 'G1', 'categorie' => 'A'], 'Attaché', null, 'inactive');
        $this->emp('AUT', 'F', $y(30), ['grade' => 'G1', 'categorie' => 'A'], 'Attaché', null, 'active', $other);

        $svc = new PersonnelExtractService(['type' => 'emitter', 'id' => $this->adm->id]);
        $f = fn (array $o = []) => array_merge(['gender' => '', 'age_band' => '', 'entity' => '', 'grade' => '', 'category' => '', 'job' => '', 'status' => 'active'], $o);
        $names = fn ($rows) => $rows->pluck('nom')->sort()->values()->all();

        $this->assertSame(['AMA', 'BOB', 'CLA', 'DAN', 'EVE'], $names($svc->rows($f())));              // actifs, administration seule
        $this->assertSame(['AMA', 'BOB', 'CLA', 'DAN', 'EVE', 'OLD'], $names($svc->rows($f(['status' => 'all']))));
        $this->assertSame(['AMA', 'CLA'], $names($svc->rows($f(['gender' => 'F']))));                  // « Femme » normalisé
        $this->assertSame(['BOB', 'DAN'], $names($svc->rows($f(['gender' => 'M']))));
        $this->assertSame(['EVE'], $names($svc->rows($f(['gender' => 'N']))));
        $this->assertSame(['AMA', 'BOB'], $names($svc->rows($f(['age_band' => '25_34']))));
        $this->assertSame(['CLA'], $names($svc->rows($f(['age_band' => '55_59']))));
        $this->assertSame(['DAN'], $names($svc->rows($f(['age_band' => '60p']))));
        $this->assertSame(['AMA', 'BOB'], $names($svc->rows($f(['entity' => $ent->id]))));
        $this->assertSame(['CLA', 'DAN'], $names($svc->rows($f(['grade' => 'G2']))));
        $this->assertSame(['AMA', 'CLA', 'DAN'], $names($svc->rows($f(['category' => 'A']))));
        $this->assertSame(['CLA', 'DAN'], $names($svc->rows($f(['job' => 'Inspecteur']))));
        $this->assertSame(['AMA'], $names($svc->rows($f(['gender' => 'F', 'age_band' => '25_34', 'grade' => 'G1', 'category' => 'A', 'job' => 'Attaché']))));

        $opt = $svc->options();
        $this->assertSame(['G1', 'G2'], $opt['grades']);
        $this->assertContains('Inspecteur', $opt['jobs']);
        $this->assertSame('Direction Z', $opt['entities']->first()->name);
    }

    public function test_csv_export_route_returns_filtered_rows(): void
    {
        $this->adm = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Adm X', 'code' => 'AX', 'is_active' => true]);
        $this->emp('AMA', 'F', now()->subYears(30)->toDateString(), ['grade' => 'G1', 'categorie' => 'A'], 'Attaché');
        $this->emp('BOB', 'M', now()->subYears(30)->toDateString());

        $admin = User::factory()->create(['role' => 'admin']);
        $res = $this->actingAs($admin)->get(route('admin.personnel.extract.export', ['lf_gender' => 'F', 'format' => 'csv']));
        $res->assertOk();
        $csv = $res->streamedContent();
        $this->assertStringContainsString('AMA', $csv);
        $this->assertStringNotContainsString('BOB', $csv);
        $this->assertStringContainsString('Matricule;Nom;Pr', $csv);
    }
}
