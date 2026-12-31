@extends('layouts.app')

@section('title', 'Announcements')

@section('content')
@php
    $canMutate = auth()->user()->canMutateAsAdmin();
    $audience = (string) request('audience');
    $tabs = ['' => ['All', 'total'], 'all' => ['Everyone', 'all'], 'student' => ['Students', 'student'], 'teacher' => ['Teachers', 'teacher'], 'parent' => ['Parents', 'parent'], 'class' => ['Class notices', 'class']];
    $audiences = ['all' => ['Everyone', 'bi-globe', ''], 'student' => ['Students', 'bi-mortarboard', 'saas-badge-info'], 'teacher' => ['Teachers', 'bi-person-workspace', 'saas-badge-warning'], 'parent' => ['Parents', 'bi-people', 'saas-badge-success']];
    $choices = ['all' => 'Everyone', 'student' => 'Students only', 'teacher' => 'Teachers only', 'parent' => 'Parents only'];
    // After a rejected form, the same dialog opens again with what was typed.
    $failed = $errors->any() && old('dialog') === 'addAnnouncementModal';
@endphp
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3 directory-page-header">
    <div>
        <h1 data-same-title class="saas-heading saas-heading-lg mb-1">Announcements</h1>
        <p class="saas-text-muted m-0">{{ $canMutate ? 'Send notices to students, teachers and parents.' : 'Notices sent to students, teachers and parents. You can read them only.' }}</p>
    </div>
    @if($canMutate)
    <div class="d-flex gap-2 flex-wrap directory-page-actions">
        <button type="button" class="btn btn-primary" data-open-dialog="addAnnouncementModal"><i class="bi bi-plus-lg" aria-hidden="true"></i> New announcement</button>
    </div>
    @endif
</div>

@if($errors->any() && !$failed)
<div class="af-flash-banner is-error mb-4" role="alert">
    <ul class="mb-0 ps-3">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
</div>
@endif

<nav class="admin-view-tabs directory-status-tabs" aria-label="Who the announcement is for">
    @foreach($tabs as $key => [$label, $stat])
        @continue($key === 'class' && !$stats[$stat] && $audience !== 'class')
        <a href="{{ route('admin.announcements.index', array_filter(['audience' => $key, 'search' => request('search')])) }}" @if($audience === (string) $key) aria-current="page" @endif>
            {{ $label }} <span class="ac-pill">{{ number_format($stats[$stat]) }}</span>
        </a>
    @endforeach
</nav>

<div class="saas-card">
    <div class="saas-card-header">
        <form method="GET" action="{{ route('admin.announcements.index') }}" class="ac-filters" data-compact-filters role="search">
            @if($audience !== '')<input type="hidden" name="audience" value="{{ $audience }}">@endif
            <div class="is-search">
                <label class="saas-label" for="announcementSearch">Search</label>
                <input type="search" id="announcementSearch" name="search" class="saas-input" maxlength="100" placeholder="Title or message" value="{{ request('search') }}">
            </div>
            <button type="submit" class="saas-btn saas-btn-secondary"><i class="bi bi-search" aria-hidden="true"></i> Search</button>
            @if(request()->filled('search'))<a href="{{ route('admin.announcements.index', array_filter(['audience' => $audience])) }}" class="saas-btn saas-btn-secondary">Clear</a>@endif
        </form>
    </div>

    @if($announcements->isEmpty())
        <div class="ac-empty">
            <i class="bi bi-megaphone" aria-hidden="true"></i>
            @if(request()->hasAny(['search', 'audience']))
                <strong>No announcements found</strong>
                <p>Try another word or another tab.</p>
                <a href="{{ route('admin.announcements.index') }}" class="saas-btn saas-btn-secondary">Show all</a>
            @else
                <strong>No announcements yet</strong>
                <p>Notices you send appear here and in the inbox of the people you choose.</p>
                @if($canMutate)<button type="button" class="saas-btn saas-btn-primary" data-open-dialog="addAnnouncementModal"><i class="bi bi-plus-lg" aria-hidden="true"></i> New announcement</button>@endif
            @endif
        </div>
    @else
    <div class="saas-table-container ac-flush">
        <table class="saas-table ac-table">
            <thead><tr><th>Announcement</th><th>For</th><th>Posted</th>@if($canMutate)<th class="is-actions">Actions</th>@endif</tr></thead>
            <tbody>
                @foreach($announcements as $announcement)
                @php
                    $aud = strtolower($announcement->target_audience ?? 'all');
                    [$audLabel, $audIcon, $audTone] = $audiences[$aud] ?? [ucfirst($aud), 'bi-tag', ''];
                    $text = trim(strip_tags($announcement->content));
                    $posted = $announcement->scheduled_for ?? $announcement->created_at;
                @endphp
                <tr>
                    <td class="ac-lead pg-notice">
                        <div class="ac-title">{{ $announcement->title }}</div>
                        @if(mb_strlen($text) > 150)
                            <details class="pg-more">
                                <summary><span class="pg-more-start">{{ \Illuminate\Support\Str::limit($text, 150) }}</span> <b><span>Read all</span><span>Show less</span></b></summary>
                                <div class="pg-more-text">{{ $text }}</div>
                            </details>
                        @else
                            <div class="ac-sub">{{ $text }}</div>
                        @endif
                    </td>
                    <td data-label="For"><span class="saas-badge {{ $audTone ?: 'saas-badge-default' }}"><i class="bi {{ $audIcon }}" aria-hidden="true"></i> {{ $audLabel }}</span></td>
                    <td data-label="Posted" class="pg-nowrap"><div>
                        @if($announcement->scheduled_for?->isFuture())<span class="saas-badge saas-badge-warning">Scheduled</span>@endif
                        <div>{{ $posted->format('M j, Y') }}</div>
                        <div class="ac-sub">{{ $posted->format('g:i A') }}</div>
                        <div class="ac-sub">{{ $announcement->author?->name ?? 'System' }}</div>
                    </div></td>
                    @if($canMutate)
                    <td class="ac-last"><div class="ac-actions">
                        <x-action-menu label="Actions for {{ $announcement->title }}">
                        <button type="button" class="ac-act" title="Edit" data-edit-announcement
                                data-url="{{ route('admin.announcements.update', $announcement) }}" data-title="{{ $announcement->title }}"
                                data-audience="{{ $aud }}" data-audience-label="{{ $aud === 'subject' ? 'Class' : $announcement->target_audience }}" data-content="{{ $announcement->content }}">
                            <i class="bi bi-pencil" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Edit</span><span class="visually-hidden">Edit {{ $announcement->title }}</span>
                        </button>
                        <form action="{{ route('admin.announcements.destroy', $announcement) }}" method="POST" data-af-confirm="Delete the announcement “{{ $announcement->title }}”? People will no longer see it." data-af-confirm-title="Delete announcement" data-af-confirm-label="Delete" data-af-confirm-tone="danger">
                            @csrf @method('DELETE')
                            <button type="submit" class="ac-act is-danger" title="Delete"><i class="bi bi-trash3" aria-hidden="true"></i><span class="ac-word" aria-hidden="true">Delete</span><span class="visually-hidden">Delete {{ $announcement->title }}</span></button>
                        </form>
                        </x-action-menu>
                    </div></td>
                    @endif
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if($announcements->hasPages())
        <div class="ac-foot"><span>Showing {{ $announcements->firstItem() }}–{{ $announcements->lastItem() }} of {{ number_format($announcements->total()) }}</span>{{ $announcements->links() }}</div>
    @endif
    @endif
</div>

@if($canMutate)
@foreach(['add' => 'New announcement', 'edit' => 'Edit announcement'] as $mode => $heading)
@php $isAdd = $mode === 'add'; @endphp
<dialog class="pg-dialog" id="{{ $mode }}AnnouncementModal" aria-labelledby="{{ $mode }}AnnouncementTitle" @if($isAdd && $failed) data-open-on-load @endif>
    <form data-guard-unsaved method="POST" action="{{ $isAdd ? route('admin.announcements.store') : '' }}" id="{{ $mode }}AnnouncementForm">
        @csrf
        @unless($isAdd) @method('PUT') @endunless
        <input type="hidden" name="dialog" value="{{ $mode }}AnnouncementModal">
        <header><h2 id="{{ $mode }}AnnouncementTitle">{{ $heading }}</h2><button type="button" class="ac-act" data-close-dialog aria-label="Close"><i class="bi bi-x-lg" aria-hidden="true"></i></button></header>
        <div class="pg-dialog-body">
            @if($isAdd && $failed)
                <div class="pg-dialog-error" role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>
            @endif
            <div>
                <label class="saas-label" for="{{ $mode }}_target_role">Who should see it?</label>
                <select name="target_role" id="{{ $mode }}_target_role" class="saas-input saas-select" required>
                    @foreach($choices as $value => $label)<option value="{{ $value }}" @selected($isAdd && $failed && old('target_role') === $value)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <div>
                <label class="saas-label" for="{{ $mode }}_title">Title</label>
                <input type="text" name="title" id="{{ $mode }}_title" class="saas-input" maxlength="255" placeholder="Example: Midterm exam schedule" value="{{ $isAdd && $failed ? old('title') : '' }}" required>
            </div>
            <div>
                <label class="saas-label" for="{{ $mode }}_content">Message</label>
                <textarea name="content" id="{{ $mode }}_content" class="saas-input" rows="7" maxlength="5000" required>{{ $isAdd && $failed ? old('content') : '' }}</textarea>
            </div>
        </div>
        <footer>
            <button type="button" class="saas-btn saas-btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" class="saas-btn saas-btn-primary">{{ $isAdd ? 'Send announcement' : 'Save changes' }}</button>
        </footer>
    </form>
</dialog>
@endforeach
@endif
@endsection

@push('scripts')
@if($canMutate)
@include('partials.admin-dialogs')
<script @cspNonce>
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-edit-announcement]');
        if (!button) return;
        const { url, title, audience, audienceLabel, content } = button.dataset;
        const select = document.getElementById('edit_target_role');
        document.getElementById('editAnnouncementForm').action = url;
        document.getElementById('edit_title').value = title;
        document.getElementById('edit_content').value = content;
        select.querySelector('option[value="keep_scoped"]')?.remove();
        // A class notice keeps its own audience unless another one is chosen.
        if (![...select.options].some((option) => option.value === audience)) select.prepend(new Option('Same as now (' + audienceLabel + ')', 'keep_scoped'));
        select.value = [...select.options].some((option) => option.value === audience) ? audience : 'keep_scoped';
        document.getElementById('editAnnouncementModal').showModal();
    });
</script>
@endif
@endpush
