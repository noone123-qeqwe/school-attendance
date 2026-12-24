<?php

namespace App\Services\MisImport;

use App\Enums\MisImportStatus;
use App\Exceptions\MisFileRejected;
use App\Jobs\ProcessMisImport;
use App\Models\AcademicYear;
use App\Models\MisDocument;
use App\Models\MisImportBatch;
use App\Models\MisImportRow;
use App\Models\MisMappingProfile;
use App\Models\User;
use App\Services\ExcuseAttachmentStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Receives MIS files and stages what they say. It writes only to the mis_* tables. Live classes are
 * changed only by ImportApplier, after an admin approved the plan.
 */
class MisImportService
{
    private const CATEGORY = 'enrollment_master_list';

    public function __construct(
        private readonly SpreadsheetReader $files,
        private readonly MasterListReader $lists,
        private readonly ExcuseAttachmentStorage $privateStorage,
    ) {
    }

    public function upload(UploadedFile $file, User $by): MisImportBatch
    {
        $path = (string) $file->getRealPath();
        $format = $this->files->format($path);
        $hash = (string) hash_file('sha256', $path);

        // Two clicks on Upload must not store the file twice.
        return Cache::lock("mis-upload:{$hash}", 30)->block(10, function () use ($file, $by, $path, $format, $hash): MisImportBatch {
            $earlier = MisImportBatch::where('status', '!=', MisImportStatus::Rejected)
                ->whereHas('document', fn ($query) => $query->where('sha256', $hash))->first();
            if ($earlier !== null) {
                throw new MisFileRejected("This file was already uploaded on {$earlier->created_at?->format('M j, Y')} (import #{$earlier->id})."
                    . (in_array($earlier->status, [MisImportStatus::Applied, MisImportStatus::RolledBack], true) ? ' Open that import and select Import again.' : ' Open that import to continue.'));
            }

            $disk = $this->privateStorage->diskName();
            $stored = $file->storeAs('mis-documents', Str::random(40) . '.' . $format, $disk);
            if (!is_string($stored) || $stored === '') {
                throw new RuntimeException('The MIS file could not be stored.');
            }

            try {
                $batch = DB::transaction(function () use ($file, $by, $path, $format, $hash, $disk, $stored): MisImportBatch {
                    $document = MisDocument::create([
                        'original_name' => $this->safeName($file->getClientOriginalName(), $format),
                        'disk' => $disk,
                        'path' => $stored,
                        'sha256' => $hash,
                        'format' => $format,
                        'size_bytes' => (int) filesize($path),
                        'uploaded_by' => $by->id,
                        'retain_until' => $this->endOfNextTerm(),
                    ]);

                    return $document->batches()->create(['status' => MisImportStatus::Received]);
                });
            } catch (Throwable $e) {
                Storage::disk($disk)->delete($stored);
                throw $e;
            }

            $this->log('MIS file uploaded', $batch, $by);
            ProcessMisImport::dispatch($batch->id);

            return $batch;
        });
    }

    public function process(MisImportBatch $batch): void
    {
        if (!$batch->status->canBecome(MisImportStatus::Processing)) {
            return;
        }
        $batch->update(['status' => MisImportStatus::Processing, 'error' => null]);

        try {
            $sheets = $this->openDocument($batch->document);
        } catch (MisFileRejected $e) {
            $batch->update(['status' => MisImportStatus::Failed, 'error' => $e->getMessage()]);

            return;
        }

        $profiles = MisMappingProfile::where('is_active', true)->latest('id')->get();
        $used = null;
        $results = [];
        foreach ($sheets as $sheet) {
            // A saved format was chosen by an admin for exactly these labels, so it goes first.
            foreach ($profiles as $profile) {
                if ($this->hasAllLabels($sheet, $profile->rules) && $list = $this->lists->read($sheet, $profile->rules)) {
                    $results[$sheet->name] = $list;
                    $used ??= $profile;
                    continue 2;
                }
            }
            $results[$sheet->name] = $this->lists->read($sheet, MasterListReader::BUILT_IN);
        }

        $this->stage($batch, $sheets, $results, $used);
    }

    /**
     * Saves which label is which and reads the file with it.
     *
     * @param array<string, string|null> $labels Label text by field
     */
    public function map(MisImportBatch $batch, array $labels, string $name, User $by): void
    {
        $this->mustBecome($batch, MisImportStatus::NeedsReview);
        $rules = $this->rulesFrom($batch, $labels);

        try {
            $sheets = $this->openDocument($batch->document);
        } catch (MisFileRejected $e) {
            throw ValidationException::withMessages(['labels' => $e->getMessage()]);
        }
        $results = [];
        foreach ($sheets as $sheet) {
            $results[$sheet->name] = $this->lists->read($sheet, $rules);
        }
        if (array_filter($results) === []) {
            throw ValidationException::withMessages([
                'labels' => 'No class list was found with these labels. Check that the student number and student name headings are next to each other in the file.',
            ]);
        }

        DB::transaction(function () use ($batch, $sheets, $results, $rules, $name, $by): void {
            $versions = MisMappingProfile::where('name', $name)->lockForUpdate()->get();
            MisMappingProfile::where('name', $name)->update(['is_active' => false]);
            $profile = MisMappingProfile::create([
                'name' => $name,
                'version' => (int) $versions->max('version') + 1,
                'rules' => $rules,
                'is_active' => true,
                'created_by' => $by->id,
            ]);
            $this->stage($batch, $sheets, $results, $profile);
        });
        $this->log('MIS file format saved', $batch, $by);
    }

    public function retry(MisImportBatch $batch, User $by): void
    {
        if ($batch->isStuck()) {
            $this->readNow($batch, $by);

            return;
        }
        $this->mustBecome($batch, MisImportStatus::Received);
        $batch->update(['status' => MisImportStatus::Received, 'error' => null]);
        $this->log('MIS file read again', $batch, $by);
        ProcessMisImport::dispatch($batch->id);
    }

    /** Reads a file that nothing on the queue picked up. A job that comes later finds it done and stops. */
    private function readNow(MisImportBatch $batch, User $by): void
    {
        $this->log('MIS file read again', $batch, $by);
        try {
            $this->process($batch);
        } catch (Throwable $e) {
            report($e);
            $batch->update(['status' => MisImportStatus::Failed, 'error' => 'The saved file could not be opened. Try again.']);
        }
    }

    /** Reads a stored file again as a new import, for example after missing students registered. */
    public function again(MisImportBatch $batch, User $by): MisImportBatch
    {
        if (!in_array($batch->status, [MisImportStatus::Applied, MisImportStatus::RolledBack], true)) {
            throw new MisFileRejected("This is not possible while the import is \"{$batch->status->label()}\".");
        }

        $new = DB::transaction(function () use ($batch): MisImportBatch {
            MisDocument::whereKey($batch->document_id)->lockForUpdate()->firstOrFail();
            $open = MisImportBatch::where('document_id', $batch->document_id)
                ->whereNotIn('status', [MisImportStatus::Applied, MisImportStatus::RolledBack, MisImportStatus::Rejected])->value('id');
            if ($open !== null) {
                throw new MisFileRejected("This file is already open in import #{$open}.");
            }

            return MisImportBatch::create(['document_id' => $batch->document_id, 'status' => MisImportStatus::Received]);
        });
        $this->log('MIS file imported again', $new, $by);
        ProcessMisImport::dispatch($new->id);

        return $new;
    }

    public function discard(MisImportBatch $batch, User $by): void
    {
        $this->mustBecome($batch, MisImportStatus::Rejected);
        $batch->update(['status' => MisImportStatus::Rejected]);
        $this->log('MIS import discarded', $batch, $by);
    }

    /** Removes an import that never changed a class, and its file when no other import uses it. */
    public function delete(MisImportBatch $batch, User $by): void
    {
        $file = DB::transaction(function () use ($batch, $by): ?MisDocument {
            // The document first, as in again(), so a new import cannot start from a file that is going.
            $document = MisDocument::whereKey($batch->document_id)->lockForUpdate()->firstOrFail();
            $locked = MisImportBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if (!$locked->canBeDeleted()) {
                throw new MisFileRejected("An import that is \"{$locked->status->label()}\" cannot be deleted.");
            }

            $this->log('MIS import deleted', $locked, $by);
            $locked->delete();
            if ($document->batches()->exists()) {
                return null;
            }
            $document->delete();

            return $document;
        });

        if ($file !== null && !Storage::disk($file->disk)->delete($file->path)) {
            Log::warning('The file of a deleted MIS import could not be removed.', ['disk' => $file->disk, 'path' => $file->path]);
        }
    }

    /** Records who did what. No names, student numbers or file contents. */
    public function log(string $event, MisImportBatch $batch, User $by): void
    {
        activity('academic')->performedOn($batch)->causedBy($by)
            ->withProperties(['import' => $batch->id, 'students' => (int) $batch->student_count])->log($event);
    }

    /** @return list<MisSheet> */
    private function openDocument(MisDocument $document): array
    {
        $source = Storage::disk($document->disk)->readStream($document->path);
        $path = tempnam(sys_get_temp_dir(), 'mis');
        if (!is_resource($source) || $path === false) {
            throw new RuntimeException('The stored MIS file could not be opened.');
        }

        try {
            file_put_contents($path, $source);
            if (!hash_equals($document->sha256, (string) hash_file('sha256', $path))) {
                throw new RuntimeException('The stored MIS file has changed.');
            }

            return $this->files->read($path);
        } finally {
            fclose($source);
            @unlink($path);
        }
    }

    /**
     * @param list<MisSheet> $sheets
     * @param array<string, array{class: array<string, mixed>, students: list<array<string, mixed>>}|null> $results By sheet name
     */
    private function stage(MisImportBatch $batch, array $sheets, array $results, ?MisMappingProfile $profile): void
    {
        $labels = array_values(array_unique(array_merge(...array_map(static fn (MisSheet $sheet): array => $sheet->labels(), $sheets))));
        $found = array_filter($results);
        $rows = [];
        $issues = [];
        $students = 0;
        $group = 0;

        foreach ($found === [] ? [] : $results as $sheet => $list) {
            if ($list === null) {
                $issues[] = ['type' => 'uncertain', 'severity' => 'warning', 'field' => 'sheet',
                    'message' => "No class list was found in the sheet \"{$sheet}\", so it was not read.", 'cell' => null];
                continue;
            }
            $group++;
            $rows[] = [MisImportRow::KIND_CLASS, (string) $sheet, $group, $list['class']];
            foreach ($list['students'] as $student) {
                $rows[] = [MisImportRow::KIND_STUDENT, (string) $sheet, $group, $student];
                $students++;
            }
        }

        DB::transaction(function () use ($batch, $rows, $issues, $labels, $found, $students, $profile): void {
            $locked = MisImportBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            $next = $found === [] ? MisImportStatus::NeedsMapping : MisImportStatus::NeedsReview;
            // Another job or admin finished first.
            if (!$locked->status->canBecome($next)) {
                return;
            }

            $locked->rows()->delete();
            $issueCount = count($issues);
            foreach (array_chunk($rows, 200) as $chunk) {
                MisImportRow::insert(array_map(static function (array $row) use ($locked, &$issueCount): array {
                    [$kind, $sheet, $group, $data] = $row;
                    $issueCount += count($data['issues']);

                    return [
                        'batch_id' => $locked->id,
                        'group_no' => $group,
                        'kind' => $kind,
                        'sheet' => $sheet,
                        'row_no' => $data['row'],
                        'fields' => json_encode($data['values'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'issues' => json_encode($data['issues'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }, $chunk));
            }

            $locked->update([
                'status' => $next,
                'category' => $found === [] ? null : self::CATEGORY,
                'mapping_profile_id' => $profile?->id,
                'student_count' => $students,
                'issue_count' => $issueCount,
                'labels' => $labels,
                'issues' => $issues,
                'error' => null,
            ]);
        });
        $batch->refresh();
    }

    /**
     * @param array<string, string|null> $labels
     * @return array<string, string>
     */
    private function rulesFrom(MisImportBatch $batch, array $labels): array
    {
        $rules = [];
        $errors = [];
        foreach (MasterListReader::FIELD_NAMES as $field => $name) {
            $label = trim((string) ($labels[$field] ?? ''));
            if ($label === '') {
                if (in_array($field, MasterListReader::REQUIRED, true)) {
                    $errors["labels.{$field}"] = "Choose the label for: {$name}.";
                }
                continue;
            }
            $key = MisValues::key($label);
            if (!in_array($label, $batch->labels ?? [], true)) {
                $errors["labels.{$field}"] = "{$name}: this label is not in the file.";
            } elseif (in_array($key, $rules, true)) {
                $errors["labels.{$field}"] = "{$name}: this label is already used for another field.";
            }
            $rules[$field] = $key;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $rules;
    }

    /** @param array<string, string> $rules */
    private function hasAllLabels(MisSheet $sheet, array $rules): bool
    {
        $keys = [];
        foreach ($sheet->rows as $cells) {
            foreach ($cells as $text) {
                $keys[MisValues::key($text)] = true;
            }
        }

        return array_diff_key(array_flip($rules), $keys) === [];
    }

    private function mustBecome(MisImportBatch $batch, MisImportStatus $next): void
    {
        if (!$batch->status->canBecome($next)) {
            throw new MisFileRejected("This is not possible while the import is \"{$batch->status->label()}\".");
        }
    }

    /** The suggested keep date (decision D9): the end of the term after the current one, when it is known. */
    private function endOfNextTerm(): ?string
    {
        return AcademicYear::whereDate('end_date', '>=', today())->orderBy('start_date')->skip(1)->first()?->end_date?->toDateString();
    }

    private function safeName(string $name, string $format): string
    {
        $name = trim((string) preg_replace('/[\p{C}\/\\\\]+/u', '', mb_scrub($name, 'UTF-8')));

        return $name === '' ? "mis-file.{$format}" : mb_substr($name, -200);
    }
}
