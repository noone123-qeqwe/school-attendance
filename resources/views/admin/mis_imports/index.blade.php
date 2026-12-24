@extends('layouts.app')

@section('title', 'MIS imports')

@section('content')
@php($canEdit = auth()->user()->canMutateAsAdmin())
<div class="admin-page-heading">
    <div>
        <h1 class="saas-heading saas-heading-lg" style="margin-bottom:4px;">MIS imports</h1>
        <p class="saas-text-muted" style="margin:0;">Upload class lists from MIS and check them. Classes change only after an administrator approves the import.</p>
    </div>
</div>

@if($canEdit)
<div class="saas-card" style="margin-bottom:24px;">
    <div class="saas-card-body" style="padding:20px;">
        <form method="POST" action="{{ route('admin.mis-imports.store') }}" enctype="multipart/form-data">
            @csrf
            <div class="saas-form-group">
                <label class="saas-label" for="misDocuments">Excel or CSV files</label>
                <input type="file" id="misDocuments" name="documents[]" class="saas-input" accept=".xls,.xlsx,.csv" multiple required aria-describedby="misDocumentsHelp"
                    onchange="this.setCustomValidity(this.files.length > 20 ? 'Upload up to 20 files at a time.' : '')">
                <p class="saas-text-muted" id="misDocumentsHelp" style="font-size:0.8rem; margin:6px 0 0;">One Enrollment Master List per file. Up to 20 files at a time, 2 MB each.</p>
            </div>
            <button type="submit" class="saas-btn saas-btn-primary"><i class="bi bi-upload" aria-hidden="true"></i> Upload</button>
        </form>
        @if($errors->any() || session('mis_upload_errors'))
        <div role="alert" style="margin-top:16px;">
            <strong style="color:var(--saas-danger);"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Not uploaded</strong>
            <ul style="margin:6px 0 0; padding-left:20px;">
                @foreach(array_merge($errors->all(), session('mis_upload_errors', [])) as $message)<li style="overflow-wrap:anywhere;">{{ $message }}</li>@endforeach
            </ul>
        </div>
        @endif
    </div>
</div>
@endif

<div class="saas-card" style="margin-bottom:24px;">
    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table">
            <thead><tr><th>File</th><th>Uploaded</th><th>Students</th><th>To check</th><th>Status</th><th style="text-align:right;">Actions</th></tr></thead>
            <tbody>
                @forelse($batches as $batch)
                <tr>
                    <td style="overflow-wrap:anywhere;"><span class="saas-text-muted">#{{ $batch->id }}</span> {{ $batch->document->original_name }}</td>
                    <td>{{ $batch->created_at->format('M j, Y g:i A') }}<div class="saas-text-muted" style="font-size:0.8rem;">{{ $batch->document->uploader->name ?? 'Deleted account' }}</div></td>
                    <td>{{ $batch->student_count }}</td>
                    <td>{{ $batch->issue_count }}</td>
                    <td><span class="saas-badge saas-badge-{{ $batch->status->badge() }}">{{ $batch->status->label() }}</span></td>
                    <td style="text-align:right;"><a class="saas-btn saas-btn-secondary" href="{{ route('admin.mis-imports.show', $batch) }}" aria-label="Open import {{ $batch->id }}">Open</a></td>
                </tr>
                @empty
                <tr><td colspan="6" style="text-align:center; padding:48px 20px;">
                    <i class="bi bi-file-earmark-spreadsheet saas-text-muted" style="font-size:3rem; margin-bottom:16px; display:block; opacity:0.5;" aria-hidden="true"></i>
                    <div class="saas-heading" style="font-size:1.1rem;">No files yet</div>
                </td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($batches->hasPages())<div class="saas-card-body" style="padding:16px 20px; border-top:1px solid var(--saas-border);">{{ $batches->links() }}</div>@endif
</div>

@if($links->isNotEmpty())
<div class="saas-card" style="margin-bottom:24px;">
    <div class="saas-card-header"><h2 class="saas-heading" style="font-size:1rem; margin:0;">Linked teacher names</h2></div>
    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table">
            <thead><tr><th>Name in MIS files</th><th>Teacher account</th><th style="text-align:right;">Actions</th></tr></thead>
            <tbody>
                @foreach($links as $link)
                <tr>
                    <td style="overflow-wrap:anywhere;">{{ $link->printed }}</td>
                    <td>{{ $link->user->name ?? 'Deleted account' }}</td>
                    <td style="text-align:right;">
                        @if($canEdit)
                        <form method="POST" action="{{ route('admin.mis-imports.links.remove', $link) }}" style="margin:0; display:inline-block;" data-af-confirm="The next import with this name will ask for the teacher again. Classes already imported do not change." data-af-confirm-title="Remove link" data-af-confirm-label="Remove">
                            @csrf<button type="submit" class="saas-btn saas-btn-secondary">Remove link</button>
                        </form>
                        @else<span class="saas-text-muted">Read only</span>@endif
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

@if($profiles->isNotEmpty())
<div class="saas-card">
    <div class="saas-card-header"><h2 class="saas-heading" style="font-size:1rem; margin:0;">Saved file formats</h2></div>
    <div class="saas-table-container" style="border:none; border-radius:0;">
        <table class="saas-table">
            <thead><tr><th>Name</th><th>Version</th><th>Saved by</th><th style="text-align:right;">Actions</th></tr></thead>
            <tbody>
                @foreach($profiles as $profile)
                <tr>
                    <td>{{ $profile->name }}</td>
                    <td>{{ $profile->version }}</td>
                    <td>{{ $profile->creator->name ?? 'Deleted account' }}<div class="saas-text-muted" style="font-size:0.8rem;">{{ $profile->created_at->format('M j, Y') }}</div></td>
                    <td style="text-align:right;">
                        @if($canEdit)
                        <form method="POST" action="{{ route('admin.mis-imports.profiles.disable', $profile) }}" style="margin:0; display:inline-block;" data-af-confirm="Stop using {{ $profile->name }} for new files?" data-af-confirm-title="Stop using format" data-af-confirm-label="Stop using">
                            @csrf<button type="submit" class="saas-btn saas-btn-secondary">Stop using</button>
                        </form>
                        @else<span class="saas-text-muted">Read only</span>@endif
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

@if($batches->contains(fn ($batch) => $batch->status->isBusy()))
<script nonce="{{ csp_nonce() }}">setTimeout(() => { if (!document.getElementById('misDocuments')?.files.length) location.reload(); }, 5000);</script>
@endif
@endsection
