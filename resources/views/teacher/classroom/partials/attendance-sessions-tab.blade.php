<div class="tc-sessions-stack">
    <section class="tc-panel" aria-labelledby="tcSessionsHeading">
        <div class="tc-panel-head">
            <div>
                <h2 id="tcSessionsHeading" class="tc-panel-title">Attendance Sessions</h2>
                <p class="tc-panel-sub">Review QR sessions launched for {{ $subject->code }} or open session-filtered logs.</p>
            </div>
            <div class="tc-actions-bar">
                <a {{ app(\App\Services\AttendanceWindow::class)->link($subject->code, route('teacher.qr', $subject->code)) }} class="ent-btn ent-btn-primary">
                    <i class="bi bi-qr-code-scan" aria-hidden="true"></i> {{ $hasLiveSession ? 'Resume Live QR' : 'Take Attendance' }}
                </a>
                <a href="{{ route('teacher.classroom.assistant-attendance.index', $subject->code) }}" class="ent-btn ent-btn-secondary">
                    <i class="bi bi-clipboard-check" aria-hidden="true"></i> Assistant Submissions
                </a>
            </div>
        </div>

        <div class="tc-panel-body">
            @if($attendanceSessions->isEmpty())
                <div class="empty-state tc-empty-state">
                    <i class="bi bi-qr-code" aria-hidden="true"></i>
                    <h3>No QR sessions started yet</h3>
                    <p>Start a live QR session for {{ $subject->code }} or use the roll call below.</p>
                </div>
            @else
                <div class="tc-session-list">
                    @foreach($attendanceSessions as $session)
                        @php
                            $sessionActive = method_exists($session, 'isSessionActive')
                                ? $session->isSessionActive()
                                : (bool) $session->active;
                        @endphp
                        <div class="tc-session-row">
                            <div class="tc-session-main">
                                <div class="d-flex align-items-center gap-2 flex-wrap">
                                    <span class="tc-code-pill portal-mono">{{ $session->session_code ?: 'Session #' . $session->id }}</span>
                                    <span class="portal-status-pill {{ $sessionActive ? 'is-present' : 'is-muted' }}">
                                        {{ $sessionActive ? 'Active' : 'Ended' }}
                                    </span>
                                    <strong style="color: #faf8f5; font-size: 0.9rem;">
                                        {{ $session->created_at?->format('M d, Y \· g:i A') ?? 'Scheduled session' }}
                                    </strong>
                                </div>
                                <div class="tc-session-meta portal-tabular">
                                    <span><i class="bi bi-people" aria-hidden="true"></i> {{ (int) ($session->attendances_count ?? 0) }} check-ins</span>
                                    <span><i class="bi bi-person" aria-hidden="true"></i> Host: {{ $session->creator?->name ?? 'Teacher' }}</span>
                                    @if($session->session_ends_at)
                                        <span><i class="bi bi-clock" aria-hidden="true"></i> Ended {{ $session->session_ends_at->format('g:i A') }}</span>
                                    @endif
                                </div>
                            </div>
                            <div class="tc-session-actions">
                                <a href="{{ route('teacher.classroom.show', ['subjectCode' => $subject->code, 'tab' => 'records', 'session_id' => $session->id]) }}" class="ent-btn ent-btn-secondary btn-sm">
                                    View Records <i class="bi bi-arrow-right" aria-hidden="true"></i>
                                </a>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    <section class="tc-panel" aria-labelledby="tcManualRollCallHeading">
        <div class="tc-panel-head">
            <div>
                <h2 id="tcManualRollCallHeading" class="tc-panel-title">Roll call</h2>
                <p class="tc-panel-sub">Mark attendance yourself, with or without internet. Only the students you mark are saved.</p>
            </div>
        </div>

        <div class="tc-panel-body">
            <div id="oaOfflineBannerSlot"></div>
            @php
                $rollCallPeriod = app(\App\Services\AttendanceWindow::class)->forSubject($subject);
                $rollCallOpen = app(\App\Services\AttendanceWindow::class)->canRecordFor($subject, now()->toDateString());
            @endphp
            <form data-guard-unsaved data-roll-call-open="{{ $rollCallOpen ? 1 : 0 }}" data-opens-in="{{ $rollCallPeriod->status === 'not_yet' ? $rollCallPeriod->changesIn() : '' }}" method="POST" action="{{ route('teacher.classroom.attendance.store', $subject->code) }}" id="manualAttendanceForm">
                @csrf
                <div class="d-flex justify-content-between align-items-end flex-wrap gap-3 mb-3">
                    <div class="ds-form-group mb-0" style="min-width: 210px;">
                        <label class="ds-label" for="manualAttendanceDate">Class date</label>
                        <input type="date" id="manualAttendanceDate" name="date" class="ds-input" value="{{ now()->format('Y-m-d') }}" max="{{ now()->format('Y-m-d') }}" required>
                    </div>
                    <div class="d-flex gap-2 flex-wrap">
                        <button type="button" id="markAllPresentBtn" class="ent-btn ent-btn-secondary">
                            <i class="bi bi-check-all" aria-hidden="true"></i> Mark All Present
                        </button>
                    </div>
                </div>

                <p class="aw-reason mb-3" id="rollCallReason" role="status" @if($rollCallOpen) hidden @endif>Roll call for today can be saved once the class begins. {{ $rollCallPeriod->fullMessage() }} You can still choose an earlier date.</p>

                @if($students->isEmpty())
                    <div class="empty-state tc-empty-state">
                        <i class="bi bi-people" aria-hidden="true"></i>
                        <h3>No enrolled students</h3>
                        <p>No students are currently assigned to {{ $subject->code }}.</p>
                    </div>
                @else
                    <ul class="tc-roll-list" aria-label="Students in {{ $subject->code }}">
                        @foreach($students as $student)
                            <li class="tc-roll-row" data-student-id="{{ $student->id }}" data-student-name="{{ $student->name }}" data-student-number="{{ $student->student_number }}">
                                <span class="tc-roll-name">{{ $student->name }}<small class="portal-mono">{{ $student->student_number ?: '—' }}</small></span>
                                <span class="tc-roll-choices" role="radiogroup" aria-label="Attendance for {{ $student->name }}">
                                    @foreach(['Present', 'Late', 'Absent'] as $choice)
                                        <label class="attendance-radio-label">
                                            <input type="radio" name="attendance[{{ $student->id }}]" value="{{ $choice }}">
                                            <span class="attendance-radio-pill {{ strtolower($choice) }}">{{ $choice }}</span>
                                        </label>
                                    @endforeach
                                </span>
                            </li>
                        @endforeach
                    </ul>
                    <div class="tc-roll-save">
                        <span id="rollCallCount" role="status">0 of {{ $students->count() }} marked</span>
                        <button type="submit" id="saveRollCallBtn" class="ent-btn ent-btn-primary" aria-describedby="rollCallReason" @disabled(!$rollCallOpen)>Save attendance</button>
                    </div>
                @endif
            </form>
        </div>
    </section>
</div>
