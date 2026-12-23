<?php

namespace Tests\Feature;

use App\Models\IssuingAdministration;
use App\Models\PersonnelEmployee;
use App\Models\PersonnelLeaveRequest;
use App\Models\PersonnelLeaveType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class LeaveMultiAttachmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_several_justification_files_are_stored_listed_and_downloadable(): void
    {
        Storage::fake('local');
        $adm = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Adm L', 'code' => 'AL', 'is_active' => true]);
        $type = PersonnelLeaveType::forceCreate(['id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $adm->id, 'code' => 'MALADIE', 'name' => 'Maladie', 'unit' => 'day']);
        $emp = PersonnelEmployee::forceCreate([
            'id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $adm->id,
            'employee_number' => 'ZZ-1', 'first_name' => 'Ana', 'last_name' => 'Test',
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);

        $this->post(route('admin.personnel.leave-requests.store'), [
            'employee_id' => $emp->id, 'leave_type_id' => $type->id,
            'start_date' => now()->addDay()->toDateString(), 'end_date' => now()->addDays(3)->toDateString(),
            'attachments' => [
                UploadedFile::fake()->createWithContent('certificat.pdf', '%PDF-1 un'),
                UploadedFile::fake()->createWithContent('ordonnance.pdf', '%PDF-1 deux'),
            ],
        ])->assertSessionHasNoErrors();

        $lr = PersonnelLeaveRequest::firstOrFail();
        $files = $lr->attachmentList();
        $this->assertCount(2, $files);
        $this->assertSame('certificat.pdf', $files[0]['original_name']);
        $this->assertSame('certificat.pdf', $lr->attachment_original_name); // colonne historique = 1er fichier
        $this->assertSame(['certificat.pdf', 'ordonnance.pdf'], collect($files)->pluck('original_name')->all());

        $this->get(route('admin.personnel.leave-requests.attachment.file', [$lr, 1]))->assertOk()
            ->assertHeader('content-disposition');
        $this->get(route('admin.personnel.leave-requests.attachment.file', [$lr, 5]))->assertNotFound();
        $this->get(route('admin.personnel.leave-requests.attachment.download', $lr))->assertOk(); // ancien lien = 1er fichier
    }

    public function test_legacy_single_file_request_is_still_listed(): void
    {
        $lr = new PersonnelLeaveRequest(['attachment_disk' => 'local', 'attachment_path' => 'x/old.pdf', 'attachment_original_name' => 'old.pdf', 'attachment_size' => 10]);
        $list = $lr->attachmentList();
        $this->assertCount(1, $list);
        $this->assertSame('old.pdf', $list[0]['original_name']);
    }
}
