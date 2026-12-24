<?php

namespace App\Http\Controllers\Admin;

use App\Enums\MisImportStatus;
use App\Exceptions\MisFileRejected;
use App\Http\Controllers\Controller;
use App\Models\MisImportBatch;
use App\Models\MisImportRow;
use App\Models\MisMappingProfile;
use App\Models\User;
use App\Services\MisImport\MasterListReader;
use App\Services\MisImport\MisImportService;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class MisImportController extends Controller
{
    public function __construct(private readonly MisImportService $imports)
    {
    }

    public function index(): View
    {
        return view('admin.mis_imports.index', [
            'batches' => MisImportBatch::with('document.uploader')->latest('id')->paginate(20),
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

        $saved = 0;
        $errors = [];
        foreach ($request->file('documents') as $file) {
            try {
                $this->imports->upload($file, $this->admin($request));
                $saved++;
            } catch (MisFileRejected $e) {
                $errors[] = $file->getClientOriginalName() . ': ' . $e->getMessage();
            } catch (Throwable $e) {
                report($e);
                $errors[] = $file->getClientOriginalName() . ': The file could not be saved. Try again.';
            }
        }

        $back = redirect()->route('admin.mis-imports.index')->with('mis_upload_errors', $errors);

        return $saved > 0
            ? $back->with('success', $saved . ($saved === 1 ? ' file' : ' files') . ' uploaded.')
            : $back->with('error', 'No file was uploaded.');
    }

    public function show(Request $request, MisImportBatch $batch): View
    {
        $batch->load('document.uploader', 'mappingProfile');
        $onlyIssues = $request->query('show') === 'issues';
        $rows = $batch->rows()->orderBy('group_no')->orderBy('row_no')->get();

        return view('admin.mis_imports.show', [
            'batch' => $batch,
            'onlyIssues' => $onlyIssues,
            'classes' => $rows->where('kind', MisImportRow::KIND_CLASS)->values(),
            'students' => $rows->where('kind', MisImportRow::KIND_STUDENT)
                ->filter(fn (MisImportRow $row): bool => !$onlyIssues || $row->issues !== [])
                ->groupBy('group_no'),
        ]);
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
        return $this->attempt($batch, 'The file is being read again.', fn () => $this->imports->retry($batch, $this->admin($request)));
    }

    public function discard(Request $request, MisImportBatch $batch): RedirectResponse
    {
        return $this->attempt($batch, 'The import was discarded.', fn () => $this->imports->discard($batch, $this->admin($request)));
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

    private function attempt(MisImportBatch $batch, string $success, Closure $action): RedirectResponse
    {
        $back = redirect()->route('admin.mis-imports.show', $batch);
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
