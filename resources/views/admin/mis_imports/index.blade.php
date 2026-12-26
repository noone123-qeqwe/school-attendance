@extends('layouts.app')

@section('title', 'MIS imports')

@section('content')
@php($canEdit = auth()->user()->canMutateAsAdmin())
<div class="admin-page-heading">
    <div>
        <h1 data-same-title class="saas-heading saas-heading-lg">MIS imports</h1>
        <p class="saas-text-muted" style="margin:0;">{{ $canEdit ? 'Bring class lists from MIS into the system.' : 'See the class lists brought in from MIS.' }}</p>
    </div>
</div>

@if($canEdit)
<section class="saas-card mis-upload" aria-labelledby="misUploadTitle">
    <form method="POST" action="{{ route('admin.mis-imports.store') }}" enctype="multipart/form-data">
        @csrf
        <h2 id="misUploadTitle">Upload class lists</h2>
        <div class="mis-drop" id="misDrop">
            <i class="bi bi-cloud-arrow-up" aria-hidden="true"></i>
            <label for="misDocuments"><strong>Choose files</strong><span class="mis-drop-hint"> or drop them here</span></label>
            <small id="misDocumentsHelp">Excel or CSV. One Enrollment Master List per file, up to 20 files, 2 MB each.</small>
            <input type="file" id="misDocuments" name="documents[]" accept=".xls,.xlsx,.csv" multiple required aria-describedby="misDocumentsHelp misChosenNote">
        </div>
        <ul class="mis-chosen" id="misChosen" hidden></ul>
        <p class="mis-chosen-note" id="misChosenNote" role="status"></p>
        <button type="submit" class="saas-btn saas-btn-primary" id="misUpload"><i class="bi bi-upload" aria-hidden="true"></i> <span>Upload</span></button>
        @if($errors->any() || session('mis_upload_errors'))
        <div class="mis-errors" role="alert">
            <strong><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Not uploaded</strong>
            <ul>
                @foreach(array_merge($errors->all(), session('mis_upload_errors', [])) as $message)<li>{{ $message }}</li>@endforeach
            </ul>
        </div>
        @endif
    </form>
    <ol class="mis-steps" aria-label="How an import works">
        <li><div><strong>Upload</strong><span>The file is read. No class changes yet.</span></div></li>
        <li><div><strong>Review</strong><span>Check the teacher, the schedule and any student marked for checking.</span></div></li>
        <li><div><strong>Approve</strong><span>The class and its students are added. You can undo this.</span></div></li>
    </ol>
</section>
@endif

<section class="saas-card" style="margin-bottom:24px;" aria-labelledby="misListTitle">
    <div class="saas-card-header mis-head">
        <h2 id="misListTitle">Imported files</h2>
        <nav class="mis-filter" aria-label="Files shown">
            <a href="{{ route('admin.mis-imports.index', array_filter(['q' => $search])) }}" @if($show === 'all') aria-current="page" @endif>All</a>
            <a href="{{ route('admin.mis-imports.index', array_filter(['show' => 'review', 'q' => $search])) }}" @if($show === 'review') aria-current="page" @endif>To do <b>{{ $openCount }}</b></a>
        </nav>
    </div>
    <div class="mis-find">
        <form class="ac-filters" data-compact-filters method="GET" action="{{ route('admin.mis-imports.index') }}" role="search">
            @if($show !== 'all')<input type="hidden" name="show" value="{{ $show }}">@endif
            <div class="is-search"><label class="visually-hidden" for="misSearch">Search files</label><input type="search" id="misSearch" name="q" class="saas-input" placeholder="Subject, section, teacher or file name" maxlength="100" value="{{ $search }}"></div>
            <button type="submit" class="saas-btn saas-btn-secondary"><i class="bi bi-search" aria-hidden="true"></i> Search</button>
            @if($search !== '')<a href="{{ route('admin.mis-imports.index', $show === 'all' ? [] : ['show' => $show]) }}" class="saas-btn saas-btn-secondary">Clear</a>@endif
        </form>
        <span class="ac-count">{{ $batches->total() }} {{ $batches->total() === 1 ? 'file' : 'files' }}</span>
    </div>
    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table ac-table">
            <thead><tr><th>Class</th><th>Teacher in the file</th><th>Students</th><th>Uploaded</th><th>Status</th><th class="is-actions">Actions</th></tr></thead>
            <tbody>
                @forelse($batches as $batch)
                @php($toReview = $canEdit && $batch->status === \App\Enums\MisImportStatus::NeedsReview)
                @php($names = $batch->classRows->map(fn ($row) => trim($row->display('subject_code') . ' ' . $row->display('section')))->filter()->values())
                <tr @class(['mis-closed' => in_array($batch->status, [\App\Enums\MisImportStatus::Rejected, \App\Enums\MisImportStatus::RolledBack], true)])>
                    <td class="ac-lead">
                        <div class="ac-person">
                            <span class="mis-file-icon" aria-hidden="true"><i class="bi bi-file-earmark-spreadsheet"></i></span>
                            <div><div class="ac-title">{{ $names->isNotEmpty() ? $names->take(3)->implode(', ') . ($names->count() > 3 ? ' and ' . ($names->count() - 3) . ' more' : '') : 'Not read yet' }}</div><div class="ac-sub mis-file-name">#{{ $batch->id }} · {{ $batch->document->original_name }}</div></div>
                        </div>
                    </td>
                    <td data-label="Teacher in the file">{{ $batch->classRows->map(fn ($row) => $row->display('teacher'))->filter()->unique()->take(2)->implode(', ') ?: '–' }}</td>
                    <td data-label="Students">{{ $batch->student_count }}</td>
                    <td data-label="Uploaded"><div>{{ $batch->created_at->format('M j, Y') }}<div class="ac-sub">{{ $batch->created_at->format('g:i A') }} · {{ $batch->document->uploader->name ?? 'Deleted account' }}</div></div></td>
                    <td data-label="Status"><span class="saas-badge saas-badge-{{ $batch->status->badge() }}">{{ $batch->status->label() }}</span></td>
                    <td class="ac-last"><div class="ac-actions">
                        <a @class(['ac-act', 'is-main' => $toReview]) href="{{ route('admin.mis-imports.show', $batch) }}" aria-label="{{ $toReview ? 'Review' : 'Open' }} import {{ $batch->id }}">{{ $toReview ? 'Review' : 'Open' }}</a>
                        @if($canEdit && $batch->isStuck())<form method="POST" action="{{ route('admin.mis-imports.retry', $batch) }}">@csrf<button type="submit" class="ac-act is-main" aria-label="Read import {{ $batch->id }} now">Read now</button></form>@endif
                        @if($canEdit && $batch->canBeDeleted())
                        <form method="POST" action="{{ route('admin.mis-imports.delete', $batch) }}" data-af-confirm="Import #{{ $batch->id }}, what was read from it and its saved file are removed. No class changes. This cannot be undone." data-af-confirm-title="Delete import" data-af-confirm-label="Delete" data-af-confirm-tone="danger">
                            @csrf<button type="submit" class="ac-act is-danger" title="Delete" aria-label="Delete import {{ $batch->id }}"><i class="bi bi-trash" aria-hidden="true"></i></button>
                        </form>
                        @endif
                    </div></td>
                </tr>
                @empty
                <tr><td colspan="6">
                    @if($search !== '' || $show !== 'all')
                    <div class="ac-empty"><strong>{{ $search !== '' ? 'No files found' : 'Nothing to do' }}</strong><p>{{ $search !== '' ? 'Try another word, or clear the search.' : 'Every uploaded file was reviewed.' }}</p></div>
                    @else
                    <div class="ac-empty">
                        <i class="bi bi-file-earmark-spreadsheet" aria-hidden="true"></i>
                        <strong>No files yet</strong>
                        <p>{{ $canEdit ? 'Upload a class list above to start.' : 'Uploaded class lists appear here.' }}</p>
                    </div>
                    @endif
                </td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($batches->hasPages())
    <div class="ac-foot"><span>Showing {{ $batches->firstItem() ?? 0 }} to {{ $batches->lastItem() ?? 0 }} of {{ $batches->total() }} files</span>{{ $batches->links('pagination::bootstrap-5') }}</div>
    @endif
</section>

@if($links->isNotEmpty() || $profiles->isNotEmpty())
<div class="mis-saved">
    @if($links->isNotEmpty())
    <section class="saas-card" aria-labelledby="misLinksTitle">
        <div class="saas-card-header mis-head">
            <div><h2 id="misLinksTitle">Linked teacher names</h2><p>Names from MIS that the system already knows.</p></div>
        </div>
        <ul class="mis-list">
            @foreach($links as $link)
            <li>
                <div class="mis-list-text">
                    <span class="ac-sub">In MIS files</span><strong>{{ $link->printed }}</strong>
                </div>
                <i class="bi bi-arrow-right" aria-hidden="true"></i>
                <div class="mis-list-text">
                    <span class="ac-sub">Teacher account</span><strong>{{ $link->user->name ?? 'Deleted account' }}</strong>
                </div>
                @if($canEdit)
                <form method="POST" action="{{ route('admin.mis-imports.links.remove', $link) }}" data-af-confirm="The next import with this name will ask for the teacher again. Classes already imported do not change." data-af-confirm-title="Remove link" data-af-confirm-label="Remove">
                    @csrf<button type="submit" class="ac-act" aria-label="Remove the link of {{ $link->printed }}">Remove</button>
                </form>
                @endif
            </li>
            @endforeach
        </ul>
    </section>
    @endif

    @if($profiles->isNotEmpty())
    <section class="saas-card" aria-labelledby="misFormatsTitle">
        <div class="saas-card-header mis-head">
            <div><h2 id="misFormatsTitle">Saved file formats</h2><p>Layouts used to read new files.</p></div>
        </div>
        <ul class="mis-list">
            @foreach($profiles as $profile)
            <li>
                <div class="mis-list-text">
                    <strong>{{ $profile->name }}</strong>
                    <span class="ac-sub">Version {{ $profile->version }} · {{ $profile->creator->name ?? 'Deleted account' }}, {{ $profile->created_at->format('M j, Y') }}</span>
                </div>
                @if($canEdit)
                <form method="POST" action="{{ route('admin.mis-imports.profiles.disable', $profile) }}" data-af-confirm="Stop using {{ $profile->name }} for new files?" data-af-confirm-title="Stop using format" data-af-confirm-label="Stop using">
                    @csrf<button type="submit" class="ac-act" aria-label="Stop using {{ $profile->name }}">Stop using</button>
                </form>
                @endif
            </li>
            @endforeach
        </ul>
    </section>
    @endif
</div>
@endif

@if($canEdit)
<script nonce="{{ csp_nonce() }}">
(() => {
    const input = document.getElementById('misDocuments'), drop = document.getElementById('misDrop');
    const list = document.getElementById('misChosen'), note = document.getElementById('misChosenNote'), button = document.getElementById('misUpload');
    const problem = file => !/\.(xls|xlsx|csv)$/i.test(file.name) ? 'Not an Excel or CSV file' : file.size > 2 * 1024 * 1024 ? 'Larger than 2 MB' : '';
    const size = bytes => bytes < 1024 * 1024 ? `${Math.max(1, Math.round(bytes / 1024))} KB` : `${(bytes / 1024 / 1024).toFixed(1)} MB`;
    const show = () => {
        const files = [...input.files];
        list.replaceChildren(...files.map(file => {
            const item = document.createElement('li'), name = document.createElement('span'), detail = document.createElement('small');
            name.textContent = file.name;
            detail.textContent = problem(file) || size(file.size);
            item.classList.toggle('is-bad', problem(file) !== '');
            item.append(name, detail);
            return item;
        }));
        list.hidden = files.length === 0;
        const wrong = files.length > 20 ? 'Upload up to 20 files at a time.' : files.some(problem) ? 'Choose the files again without the ones marked in red.' : '';
        input.setCustomValidity(wrong);
        note.textContent = wrong;
        button.querySelector('span').textContent = files.length > 1 ? `Upload ${files.length} files` : 'Upload';
    };
    input.addEventListener('change', show);
    ['dragenter', 'dragover'].forEach(name => input.addEventListener(name, () => drop.classList.add('is-over')));
    ['dragleave', 'drop'].forEach(name => input.addEventListener(name, () => drop.classList.remove('is-over')));
    show();
})();
</script>
@endif
@if($batches->contains(fn ($batch) => $batch->status->isBusy()))
<script nonce="{{ csp_nonce() }}">setInterval(() => { if (!document.getElementById('misDocuments')?.files.length && !document.querySelector('dialog[open], .af-modal-backdrop.open')) location.reload(); }, 5000);</script>
@endif
@endsection
