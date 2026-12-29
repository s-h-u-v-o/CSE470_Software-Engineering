<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\CalibrationRecord;
use App\Models\User;
use App\Services\AuditChainService;
use App\Services\CalibrationService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CalibrationRecordHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $engineer;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->engineer = $this->user(Role::ENGINEER);
        $category = AssetCategory::create(['name' => 'Calibration-required equipment', 'requires_calibration' => true]);
        $this->asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'Test device',
            'serial_number' => 'CAL-001',
            'lifecycle_state' => 'commissioned',
        ]);
    }

    public function test_engineer_can_record_readings_and_upload_audited_certificate(): void
    {
        $this->actingAs($this->engineer)
            ->post(route('calibration-records.store', $this->asset), $this->recordPayload())
            ->assertRedirect(route('assets.show', $this->asset))
            ->assertSessionHas('success');

        $record = CalibrationRecord::query()->firstOrFail();
        $this->assertSame([
            ['name' => 'Output voltage', 'value' => '12.5', 'unit' => 'V'],
            ['name' => 'Leakage current', 'value' => '0.02', 'unit' => 'mA'],
        ], $record->readings);
        $this->assertSame('verified', $record->certificateVerification()['status']);
        $this->assertSame(
            hash_file('sha256', Storage::disk('local')->path($record->certificate_path)),
            $record->certificate_sha256
        );

        $entry = AuditEntry::query()->where('event_type', 'calibration.recorded')->firstOrFail();
        $this->assertSame($record->id, $entry->payload['calibration_record_id']);
        $this->assertSame($record->certificate_sha256, $entry->payload['certificate_sha256']);
        $this->assertSame($this->engineer->id, $entry->actor_id);
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);

        $this->actingAs($this->engineer)
            ->get(route('calibration-records.download', [$this->asset, $record]))
            ->assertOk()
            ->assertDownload("calibration-record-{$record->id}.pdf");
    }

    public function test_asset_page_and_download_detect_missing_and_altered_certificates(): void
    {
        $missingRecord = $this->storeRecord();
        Storage::disk('local')->delete($missingRecord->certificate_path);

        $this->actingAs($this->engineer)
            ->get(route('assets.show', $this->asset))
            ->assertOk()
            ->assertSee('Certificate missing');
        $this->actingAs($this->engineer)
            ->get(route('calibration-records.download', [$this->asset, $missingRecord]))
            ->assertStatus(409);

        $alteredRecord = $this->storeRecord();
        Storage::disk('local')->put($alteredRecord->certificate_path, 'altered certificate bytes');

        $this->actingAs($this->engineer)
            ->get(route('assets.show', $this->asset))
            ->assertOk()
            ->assertSee('Certificate altered or hash mismatch');
        $this->actingAs($this->engineer)
            ->get(route('calibration-records.download', [$this->asset, $alteredRecord]))
            ->assertStatus(409);
    }

    public function test_legacy_calibration_record_without_f24_fields_is_supported_and_reported_missing(): void
    {
        $record = CalibrationRecord::create([
            'asset_id' => $this->asset->id,
            'check_type' => 'calibration',
            'checked_at' => now(),
            'result' => 'pass',
        ]);

        $this->assertNull($record->readings);
        $this->assertSame('missing', $record->certificateVerification()['status']);
    }

    public function test_new_calibration_records_require_a_validity_end_date(): void
    {
        $payload = $this->recordPayload();
        unset($payload['valid_until']);

        $this->actingAs($this->engineer)
            ->post(route('calibration-records.store', $this->asset), $payload)
            ->assertSessionHasErrors('valid_until');

        $this->assertSame(0, CalibrationRecord::query()->count());
        $this->assertSame(0, AuditEntry::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_calibration_service_rejects_missing_validity_before_storing_certificate(): void
    {
        $payload = $this->recordPayload();
        $certificate = $payload['certificate'];
        unset($payload['certificate'], $payload['valid_until']);

        try {
            app(CalibrationService::class)->record($this->asset, $this->engineer, $payload, $certificate);
            $this->fail('Expected missing calibration validity to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('valid_until', $exception->errors());
        }

        $this->assertSame(0, CalibrationRecord::query()->count());
        $this->assertSame(0, AuditEntry::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_only_engineers_and_supervisors_can_create_calibration_records(): void
    {
        $departmentUser = $this->user(Role::DEPARTMENT_USER);

        $this->actingAs($departmentUser)
            ->post(route('calibration-records.store', $this->asset), [])
            ->assertForbidden();
    }

    public function test_future_check_dates_are_rejected_without_persisting_or_storing_the_certificate(): void
    {
        $payload = $this->recordPayload();
        $payload['checked_at'] = now()->addDay()->format('Y-m-d\TH:i');
        $payload['valid_until'] = now()->addDays(2)->format('Y-m-d\TH:i');

        $this->actingAs($this->engineer)
            ->post(route('calibration-records.store', $this->asset), $payload)
            ->assertSessionHasErrors('checked_at');

        $this->assertSame(0, CalibrationRecord::query()->count());
        $this->assertSame(0, AuditEntry::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_calibration_service_rejects_future_check_dates_before_storing_the_certificate(): void
    {
        $payload = $this->recordPayload();
        $certificate = $payload['certificate'];
        unset($payload['certificate']);
        $payload['checked_at'] = now()->addDay()->format('Y-m-d\TH:i');
        $payload['valid_until'] = now()->addDays(2)->format('Y-m-d\TH:i');

        try {
            app(CalibrationService::class)->record($this->asset, $this->engineer, $payload, $certificate);
            $this->fail('Expected future-dated calibration data to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('checked_at', $exception->errors());
        }

        $this->assertSame(0, CalibrationRecord::query()->count());
        $this->assertSame(0, AuditEntry::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function storeRecord(): CalibrationRecord
    {
        $this->actingAs($this->engineer)
            ->post(route('calibration-records.store', $this->asset), $this->recordPayload())
            ->assertRedirect(route('assets.show', $this->asset));

        return CalibrationRecord::query()->latest('id')->firstOrFail();
    }

    private function recordPayload(): array
    {
        return [
            'check_type' => 'calibration',
            'checked_at' => now()->format('Y-m-d\TH:i'),
            'valid_until' => now()->addYear()->format('Y-m-d\TH:i'),
            'result' => 'pass',
            'readings' => [
                ['name' => 'Output voltage', 'value' => '12.5', 'unit' => 'V'],
                ['name' => 'Leakage current', 'value' => '0.02', 'unit' => 'mA'],
            ],
            'certificate' => UploadedFile::fake()->create('certificate.pdf', 32, 'application/pdf'),
        ];
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }
}
