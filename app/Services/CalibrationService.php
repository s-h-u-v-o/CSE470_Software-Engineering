<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\CalibrationRecord;
use App\Models\User;
use App\Support\Role;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CalibrationService
{
    public function __construct(private AuditChainService $audit)
    {
    }

    public function record(Asset $asset, User $actor, array $data, UploadedFile $certificate): CalibrationRecord
    {
        Role::require($actor, 'record calibration or safety checks', Role::ENGINEER, Role::SUPERVISOR);
        if (Carbon::parse($data['checked_at'])->isFuture()) {
            throw ValidationException::withMessages([
                'checked_at' => 'The check date cannot be in the future.',
            ]);
        }
        if (!isset($data['valid_until']) || trim((string) $data['valid_until']) === '') {
            throw ValidationException::withMessages([
                'valid_until' => 'A validity end date is required.',
            ]);
        }
        if (Carbon::parse($data['valid_until'])->lt(Carbon::parse($data['checked_at']))) {
            throw ValidationException::withMessages([
                'valid_until' => 'The validity end date cannot be before the check date.',
            ]);
        }

        $extension = $certificate->guessExtension();
        if (!$extension) {
            throw new RuntimeException('Unable to determine the uploaded certificate file type.');
        }

        $disk = Storage::disk('local');
        $assetId = (int) $asset->getKey();
        $actorId = (int) $actor->getKey();
        $directory = "calibration-certificates/{$assetId}";
        $filename = Str::uuid().'.'.$extension;
        $path = $certificate->storeAs($directory, $filename, 'local');
        if (!$path) {
            throw new RuntimeException('Unable to store the calibration certificate.');
        }

        $persisted = false;
        try {
            $sha256 = hash_file('sha256', $disk->path($path));
            if ($sha256 === false) {
                throw new RuntimeException('Unable to calculate the stored certificate SHA-256 hash.');
            }

            $record = DB::transaction(function () use ($assetId, $actorId, $actor, $data, $path, $sha256) {
                /** @var CalibrationRecord $record */
                $record = CalibrationRecord::create([
                    'asset_id' => $assetId,
                    'check_type' => $data['check_type'],
                    'checked_at' => $data['checked_at'],
                    'valid_until' => $data['valid_until'] ?? null,
                    'result' => $data['result'],
                    'notes' => $data['notes'] ?? null,
                    'readings' => $data['readings'],
                    'certificate_path' => $path,
                    'certificate_sha256' => $sha256,
                    'created_by' => $actorId,
                ]);

                $this->audit->append('calibration.recorded', [
                    'asset_id' => $assetId,
                    'calibration_record_id' => (int) $record->getKey(),
                    'check_type' => $record->check_type,
                    'result' => $record->result,
                    'certificate_sha256' => $sha256,
                ], $actor, $record);

                return $record;
            });

            $persisted = true;

            return $record;
        } finally {
            if (!$persisted && $disk->exists($path) && !$disk->delete($path)) {
                throw new RuntimeException('Unable to remove an uncommitted calibration certificate.');
            }
        }
    }
}
