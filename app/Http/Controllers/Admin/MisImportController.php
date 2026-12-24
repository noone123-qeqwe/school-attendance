<?php

namespace App\Http\Controllers\Admin;

use App\Enums\MisImportStatus;
use App\Exceptions\MisFileRejected;
use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\MisAlias;
use App\Models\MisImportBatch;
use App\Models\MisImportChange;
use App\Models\MisImportRow;
use App\Models\MisMappingProfile;
use App\Models\User;
use App\Services\MisImport\ImportApplier;
use App\Services\MisImport\ImportChoices;
use App\Services\MisImport\ImportPlanner;
use App\Services\MisImport\MasterListReader;
use App\Services\MisImport\MisImportService;
use App\Services\MisImport\StudentMatcher;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class MisImportController extends Controller
{
    /** Imports that wait for an admin or are being read. */
    private const OPEN = [MisImportStatus::Received, MisImportStatus::Processing, MisImportStatus::NeedsMapping, MisImportStatus::NeedsReview, MisImportStatus::Failed];

    public function __construct(
        private readonly MisImportService $imports,
        private readonly ImportPlanner $planner,
    ) {
    }

    public function index(Request $request): View
    {
        $show = $request->query('show') === 'review' ? 'review' : 'all';
        $search = is_string($request->query('q')) ? mb_substr(trim($request->query('q')), 0, 100) : '';
        $batches = MisImportBatch::with('document.uploader', 'classRows')
            ->when($show === 'review', fn ($query) => $query->whereIn('status', self::OPEN))
            ->latest('id');
        foreach (preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $this->search($batches, $word);
        }

        return view('admin.mis_imports.index', [
            'batches' => $batches->paginate(20)->withQueryString(),
            'show' => $show,
            'search' => $search,
            'openCount' => MisImportBatch::whereIn('status', self::OPEN)->count(),
            'links' => MisAlias::with(['user' => fn ($query) => $query->withTrashed()])->where('type', MisAlias::TEACHER)->orderBy('printed')->get(),
            'profiles' => MisMappingProfile::with('creator')->where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'documents' => 'required|array|min:1|max:20',
            'documents.*' => 'required|file|max:2048',
        ], [
            'documents.required' => 'Choose at least one file.',
            'documents.max' => 'Upload up to 20 files at a time.',
            'documents.*.max' => 'Each file can be up to 2 MB.',
        ]);

        $saved = [];
        $errors = [];
        foreach ($request->file('documents') as $file) {
            try {
                $saved[] = $this->imports->upload($file, $this->admin($request));
            } catch (MisFileRejected $e) {
                $errors[] = $file->getClientOriginalName() . ': ' . $e->getMessage();
            } catch (Throwable $e) {
                report($e);
                $errors[] = $file->getClientOriginalName() . ': The file could not be saved. Try again.';
            }
        }

        if (count($saved) === 1 && $errors === []) {
            return redirect()->route('admin.mis-imports.show', $saved[0])->with('success', 'File uploaded.');
        }
        $back = redirect()->route('admin.mis-imports.index')->with('mis_upload_errors', $errors);

        return $saved !== []
            ? $back->with('success', count($saved) . (count($saved) === 1 ? ' file' : ' files') . ' uploaded.')
            : $back->with('error', 'No file was uploaded.');
    }

    public function show(Request $request, MisImportBatch $batch): View
    {
        $batch->load('document.uploader', 'mappingProfile', 'applier', 'undoer');
        $plan = $batch->status === MisImportStatus::NeedsReview ? $this->planner->plan($batch) : null;
        $onlyIssues = $request->query('show') === 'issues';
        $rows = $batch->rows()->orderBy('group_no')->orderBy('row_no')->get();
        $students = $rows->where('kind', MisImportRow::KIND_STUDENT);
        $state = fn (MisImportRow $row): string => $plan === null ? '' : $plan['classes'][$row->group_no]['students'][$row->id]['state'];
        // Those that need the admin come first. Without a plan the order of the file stays.
        $order = array_flip([StudentMatcher::UNRESOLVED, StudentMatcher::SIMILAR, StudentMatcher::BY_DIGITS, StudentMatcher::SKIPPED, StudentMatcher::CHOSEN, StudentMatcher::MATCHED]);
        $toCheck = $students->filter(fn (MisImportRow $row): bool => $row->issues !== [] || !in_array($state($row), ['', StudentMatcher::MATCHED], true));

        return view('admin.mis_imports.show', [
            'batch' => $batch,
            'next' => MisImportBatch::where('status', MisImportStatus::NeedsReview)->whereKeyNot($batch->id)->oldest('id')->first(),
            'onlyIssues' => $onlyIssues,
            'plan' => $plan,
            'teachers' => $plan !== null ? ImportPlanner::activeTeachers() : collect(),
            ...$this->result($batch),
            'classes' => $rows->where('kind', MisImportRow::KIND_CLASS)->values(),
            'toCheck' => $toCheck->count(),
            'leftOut' => $batch->status === MisImportStatus::Applied ? $this->leftOut($students->values()->all()) : [],
            'students' => ($onlyIssues ? $toCheck : $students)->sortBy(fn (MisImportRow $row): array => [$order[$state($row)] ?? 0, $row->row_no])->groupBy('group_no'),
        ]);
    }

    public function choices(Request $request, MisImportBatch $batch, ImportChoices $choices): RedirectResponse
    {
        $data = $request->validate([
            'classes' => 'sometimes|array',
            'classes.*' => 'array',
            'students' => 'sometimes|array',
            'students.*' => 'array',
        ]);

        $filter = $request->query('show') === 'issues' ? ['show' => 'issues'] : [];

        return $this->attempt($batch, 'Your choices were saved.', function () use ($batch, $choices, $data, $request): void {
            $choices->save($batch, $data['classes'] ?? [], $data['students'] ?? [], $this->admin($request));
            $this->imports->log('MIS import choices saved', $batch, $this->admin($request));
        }, $filter);
    }

    public function apply(Request $request, MisImportBatch $batch, ImportApplier $applier): RedirectResponse
    {
        $data = $request->validate(['plan' => 'required|string|size:64']);

        return $this->attempt($batch, 'The import was applied.', function () use ($applier, $batch, $data, $request): void {
            $applier->apply($batch, $data['plan'], $this->admin($request));
            $this->imports->log('MIS import approved and applied', $batch, $this->admin($request));
        });
    }

    public function undo(Request $request, MisImportBatch $batch, ImportApplier $applier): RedirectResponse
    {
        return $this->attempt($batch, 'The import was undone.', function () use ($applier, $batch, $request): void {
            $applier->undo($batch, $this->admin($request));
            $this->imports->log('MIS import undone', $batch, $this->admin($request));
        });
    }

    public function again(Request $request, MisImportBatch $batch): RedirectResponse
    {
        try {
            $new = $this->imports->again($batch, $this->admin($request));
        } catch (MisFileRejected $e) {
            return redirect()->route('admin.mis-imports.show', $batch)->with('error', $e->getMessage());
        }

        return redirect()->route('admin.mis-imports.show', $new)->with('success', 'The file is read again as a new import.');
    }

    public function removeLink(Request $request, MisAlias $link): RedirectResponse
    {
        $link->delete();
        activity('academic')->performedOn($link)->causedBy($this->admin($request))->log('MIS name link removed');

        return redirect()->route('admin.mis-imports.index')->with('success', 'The link was removed. The next import will ask again.');
    }

    public function mapping(MisImportBatch $batch): View|RedirectResponse
    {
        if (!$batch->status->canBecome(MisImportStatus::NeedsReview) || $batch->status->isBusy()) {
            return redirect()->route('admin.mis-imports.show', $batch)->with('error', 'This import cannot be mapped now.');
        }

        return view('admin.mis_imports.mapping', [
            'batch' => $batch->load('document', 'mappingProfile'),
            'fields' => MasterListReader::FIELD_NAMES,
            'required' => MasterListReader::REQUIRED,
            'rules' => $batch->mappingProfile->rules ?? MasterListReader::BUILT_IN,
        ]);
    }

    public function map(Request $request, MisImportBatch $batch): RedirectResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'labels' => 'required|array',
            'labels.*' => 'nullable|string|max:60',
        ]);

        return $this->attempt($batch, 'The format was saved and the file was read.',
            fn () => $this->imports->map($batch, $data['labels'], trim($data['name']), $this->admin($request)));
    }

    public function retry(Request $request, MisImportBatch $batch): RedirectResponse
    {
        $now = $batch->isStuck();

        return $this->attempt($batch, $now ? 'The file was read.' : 'The file is being read again.', fn () => $this->imports->retry($batch, $this->admin($request)));
    }

    public function discard(Request $request, MisImportBatch $batch): RedirectResponse
    {
        return $this->attempt($batch, 'The import was discarded.', fn () => $this->imports->discard($batch, $this->admin($request)));
    }

    public function delete(Request $request, MisImportBatch $batch): RedirectResponse
    {
        try {
            $this->imports->delete($batch, $this->admin($request));
        } catch (MisFileRejected $e) {
            return redirect()->route('admin.mis-imports.show', $batch)->with('error', $e->getMessage());
        }

        return redirect()->route('admin.mis-imports.index')->with('success', "Import #{$batch->id} was deleted.");
    }

    public function original(Request $request, MisImportBatch $batch): StreamedResponse
    {
        $document = $batch->document;
        $disk = Storage::disk($document->disk);
        abort_unless($disk->exists($document->path), 404, 'The original file is no longer stored.');
        $this->imports->log('MIS file downloaded', $batch, $this->admin($request));

        return $disk->download($document->path, $document->original_name, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function disableProfile(Request $request, MisMappingProfile $profile): RedirectResponse
    {
        $profile->update(['is_active' => false]);
        activity('academic')->performedOn($profile)->causedBy($this->admin($request))->log('MIS file format switched off');

        return redirect()->route('admin.mis-imports.index')->with('success', 'The format is no longer used for new files.');
    }

    /**
     * One word of a search: in the file name, or in the subject code, title, section or teacher.
     *
     * @param Builder<MisImportBatch> $batches
     */
    private function search(Builder $batches, string $word): void
    {
        $like = '%' . addcslashes(mb_strtolower($word), '%_\\') . '%';
        $batches->where(fn (Builder $any) => $any
            ->whereHas('document', fn (Builder $file) => $file->whereRaw('LOWER(original_name) LIKE ?', [$like]))
            ->orWhereHas('classRows', fn (Builder $class) => $class->where(function (Builder $fields) use ($like): void {
                foreach (['subject_code', 'title', 'section', 'teacher'] as $field) {
                    $fields->orWhereRaw('LOWER(' . $fields->getGrammar()->wrap("fields->{$field}->value") . ') LIKE ?', [$like]);
                }
            })));
    }

    /**
     * Students of an applied file who still have no usable account, as it is now.
     *
     * @param list<MisImportRow> $rows
     * @return list<array{row: MisImportRow, state: string, user: User|null, candidates: list<User>, message: string}>
     */
    private function leftOut(array $rows): array
    {
        $matcher = new StudentMatcher();
        $left = [];
        foreach (collect($rows)->groupBy('group_no') as $group) {
            array_push($left, ...array_filter($matcher->match($group), fn (array $match): bool => $match['user'] === null));
        }

        return $left;
    }

    /**
     * What an applied import changed, and the attendance saved in those classes while it was in use.
     *
     * @return array{changes: \Illuminate\Support\Collection<int|string, \Illuminate\Database\Eloquent\Collection<int, MisImportChange>>, attendance: \Illuminate\Database\Eloquent\Collection<int, Attendance>, attendanceCount: int}
     */
    private function result(MisImportBatch $batch): array
    {
        $changes = $batch->changes()->with('subject', 'user')->orderBy('id')->get()->groupBy('subject_id');
        $attendance = Attendance::with(['user' => fn ($query) => $query->withTrashed()])
            ->whereIn('subject_code', $changes->map(fn ($list) => $list->first()?->subject->code)->filter()->values())
            ->where('created_at', '>=', $batch->applied_at ?? now())
            ->when($batch->undone_at, fn ($query, $until) => $query->where('created_at', '<=', $until));

        return [
            'changes' => $changes,
            'attendanceCount' => $changes->isEmpty() ? 0 : (clone $attendance)->count(),
            'attendance' => $attendance->latest('id')->limit(100)->get(),
        ];
    }

    /** @param array<string, string> $filter Kept in the address, so the page opens as it was */
    private function attempt(MisImportBatch $batch, string $success, Closure $action, array $filter = []): RedirectResponse
    {
        $back = redirect()->route('admin.mis-imports.show', [$batch, ...$filter]);
        try {
            $action();
        } catch (MisFileRejected $e) {
            return $back->with('error', $e->getMessage());
        }

        return $back->with('success', $success);
    }

    private function admin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
