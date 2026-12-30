@php
    $currentAssistants = $studentAssistants->filter(fn ($item) => $item->active_slot !== null);
    $pastAssistants = $studentAssistants->filter(fn ($item) => $item->active_slot === null);
@endphp
<x-more class="classroom-header" as="h2" label="Student Assistants" :hint="$currentAssistants->isEmpty() ? 'None assigned' : $currentAssistants->count() . ' assigned'" :open="$currentAssistants->isNotEmpty() || $errors->any()">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
        <div>
            <p style="color:var(--tf-text-secondary);margin:0;">Assign up to two enrolled students. While you are away they can start and end this class and show the QR. If permitted, they can also submit attendance for your review.</p>
        </div>
        @if($availableAssistantSlots > 0 && $eligibleAssistantStudents->isNotEmpty())
            <button type="button" class="btn-action" data-bs-toggle="modal" data-bs-target="#assignAssistantModal">
                <i class="bi bi-person-plus"></i> Assign Student Assistant
            </button>
        @endif
    </div>

    @if($errors->any())
        <div class="alert alert-danger mt-3" role="alert">{{ $errors->first() }}</div>
    @endif

    @if($currentAssistants->isNotEmpty())
        <div class="row g-3 mt-1">
            @foreach($currentAssistants as $assistant)
                <div class="col-12 col-md-6">
                    <div class="info-card h-100">
                        <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap">
                            <div>
                                <div class="info-label">Assistant {{ $assistant->active_slot }} · {{ $assistant->status }}</div>
                                <div class="info-value">{{ $assistant->student?->name ?? 'Unavailable student' }}</div>
                                <small style="color:var(--tf-text-secondary);">Through {{ $assistant->expires_at->format('M d, Y') }}</small>
                                <div><small>{{ $assistant->can_submit_attendance ? 'Start, end, QR and attendance submissions' : 'Start, end and QR' }}</small></div>
                            </div>
                            @if($assistant->revoked_at === null && $assistant->expires_at >= now())
                                <div class="d-flex gap-2 flex-wrap">
                                    @if($eligibleAssistantStudents->isNotEmpty())
                                        <button type="button" class="btn-secondary btn-action" data-bs-toggle="modal" data-bs-target="#replaceAssistantModal{{ $assistant->id }}">Change</button>
                                    @endif
                                    <form method="POST" action="{{ route('teacher.classroom.assistants.destroy', [$subject->code, $assistant->id]) }}" data-remove-assistant-form data-assistant-name="{{ $assistant->student?->name ?? 'this student assistant' }}">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn-secondary btn-action">Remove</button>
                                    </form>
                                </div>
                            @endif
                        </div>
                        @if($assistant->revoked_at === null && $assistant->expires_at >= now())
                            @if($assistant->isActive())
                                @php $mayLeave = $assistant->mayLeaveToday(); @endphp
                                <form action="{{ route('teacher.classroom.assistants.leave-early', [$subject->code, $assistant->id]) }}" method="POST" class="mt-3">
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="allowed" value="{{ $mayLeave ? '0' : '1' }}">
                                    <small class="d-block mb-2">{{ $mayLeave ? 'May leave early today. This turns off by itself tomorrow.' : 'Must ask you before leaving early.' }}</small>
                                    <button type="submit" class="btn-secondary btn-action">{{ $mayLeave ? 'Take back permission' : 'Allow to leave early today' }}</button>
                                </form>
                            @endif
                            <details class="mt-3">
                                <summary>Change permissions</summary>
                                <form action="{{ route('teacher.classroom.assistants.permissions', [$subject->code, $assistant->id]) }}" method="POST">
                                    @csrf @method('PATCH')
                                    @include('partials.student-assistant-permission', [
                                        'permissionId' => 'assistantEditSubmission' . $assistant->id,
                                        'allowSubmission' => $assistant->can_submit_attendance,
                                    ])
                                    <button type="submit" class="btn-secondary btn-action mt-2">Save permissions</button>
                                </form>
                            </details>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    @endif
    @if($pastAssistants->isNotEmpty())
        <details class="mt-3" style="color:var(--tf-text-secondary);">
            <summary>Previous assignments ({{ $pastAssistants->count() }})</summary>
            <ul class="mt-2 mb-0">
                @foreach($pastAssistants as $assistant)
                    <li>{{ $assistant->student?->name ?? 'Unavailable student' }} — {{ $assistant->status }}</li>
                @endforeach
            </ul>
        </details>
    @endif
</x-more>

@if($availableAssistantSlots > 0 && $eligibleAssistantStudents->isNotEmpty())
<div class="modal fade" id="assignAssistantModal" tabindex="-1" aria-labelledby="assignAssistantTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="{{ route('teacher.classroom.assistants.store', $subject->code) }}" class="modal-content">
            @csrf
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="assignAssistantTitle">Assign Student Assistant</h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                @include('partials.student-assistant-assignment-fields', ['assistant' => null])
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-secondary btn-action" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn-action">Assign</button>
            </div>
        </form>
    </div>
</div>
@endif

@foreach($currentAssistants->filter(fn ($item) => $item->revoked_at === null && $item->expires_at >= now()) as $assistant)
    @if($eligibleAssistantStudents->isNotEmpty())
        <div class="modal fade" id="replaceAssistantModal{{ $assistant->id }}" tabindex="-1" aria-labelledby="replaceAssistantTitle{{ $assistant->id }}" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form method="POST" action="{{ route('teacher.classroom.assistants.replace', [$subject->code, $assistant->id]) }}" class="modal-content">
                    @csrf @method('PUT')
                    <div class="modal-header">
                        <h2 class="modal-title fs-5" id="replaceAssistantTitle{{ $assistant->id }}">Change {{ $assistant->student?->name }}'s Assignment</h2>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        @include('partials.student-assistant-assignment-fields')
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn-secondary btn-action" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn-action">Change</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
@endforeach

<script @cspNonce>
(function () {
    document.querySelectorAll('[data-remove-assistant-form]').forEach((form) => {
        form.addEventListener('submit', async (e) => {
            if (form.dataset.confirmed === 'true') return;
            e.preventDefault();
            const name = form.getAttribute('data-assistant-name') || 'this Student Assistant';
            if (typeof window.tfConfirm === 'function') {
                const res = await window.tfConfirm({
                    title: 'Remove Student Assistant',
                    message: `Revoke student assistant permissions for ${name}?`,
                    confirmText: 'Remove Assistant',
                    tone: 'danger',
                });
                if (!res.confirmed) return;
            }
            form.dataset.confirmed = 'true';
            form.requestSubmit();
        });
    });
})();
</script>
