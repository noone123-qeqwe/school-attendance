<!DOCTYPE html>
<html lang="en" class="oc-scroll-page">
<head>
    @include('partials.alert-banner-assets')
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="color-scheme" content="dark">
    <meta name="theme-color" content="#0E0709">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Submit Excuse Letter - Smart Classroom Attendance</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" integrity="sha384-4LISF5TTJX/fLmGSxO53rV4miRxdg84mZsxmO8Rx5jGtp/LbrixFETvWa5a6sESd" crossorigin="anonymous">
    <link rel="stylesheet" href="{{ asset('css/pwa-ui.css') }}?v={{ filemtime(public_path('css/pwa-ui.css')) }}">
    <script @cspNonce src="{{ asset('js/viewport-lock.js') }}?v={{ filemtime(public_path('js/viewport-lock.js')) }}"></script>
    <style>
        :root {
            --primary-accent: #4E1C28;
            --primary-accent-hover: #5F2231;
            --rose-accent: #D8BEC4;
            --bg-canvas: #0E0709;
            --card-bg: #180C10;
            --card-surface: #211116;
            --card-border: rgba(219, 207, 207, 0.12);
            --text-main: #F3F0EC;
            --text-muted: #B8AEAE;
            --border-radius-lg: 18px;
            --border-radius-md: 12px;
        }

        body {
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            background: radial-gradient(640px circle at 15% 0%, rgba(119, 72, 82, 0.28), transparent 60%), #0E0709;
            color: var(--text-main);
            min-height: var(--oc-lvh-fallback, 100lvh);
            display: flex;
            align-items: safe center;
            justify-content: center;
            padding: max(24px, var(--oc-sat-static, 0px)) max(16px, var(--oc-sar-static, 0px))
                max(24px, var(--oc-sab-static, 0px)) max(16px, var(--oc-sal-static, 0px));
            margin: 0;
        }

        .portal-container {
            max-width: 640px;
            width: 100%;
            margin: 0 auto;
        }

        .portal-card {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            border-radius: var(--border-radius-lg);
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.65);
            overflow: hidden;
        }

        .portal-header {
            padding: 28px 28px 22px;
            background: linear-gradient(180deg, rgba(78, 28, 40, 0.28) 0%, transparent 100%);
            border-bottom: 1px solid var(--card-border);
            text-align: center;
            position: relative;
        }

        .portal-badge-icon {
            width: 58px;
            height: 58px;
            margin: 0 auto 14px;
            border-radius: 16px;
            background: rgba(78, 28, 40, 0.42);
            border: 1px solid rgba(216, 190, 196, 0.30);
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--rose-accent);
            font-size: 1.75rem;
        }

        .portal-title {
            font-size: 1.5rem;
            font-weight: 700;
            letter-spacing: -0.02em;
            margin-bottom: 6px;
            color: #ffffff;
        }

        .portal-subtitle {
            font-size: 0.875rem;
            color: var(--text-muted);
            margin: 0;
        }

        .portal-body {
            padding: 28px 32px 36px;
        }

        /* Student Record Banner */
        .student-banner {
            background: var(--card-surface);
            border: 1px solid var(--card-border);
            border-radius: var(--border-radius-md);
            padding: 16px 18px;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .student-avatar {
            width: 46px;
            height: 46px;
            border-radius: 12px;
            background: linear-gradient(135deg, #5F2231, #340F17);
            border: 1px solid rgba(216, 190, 196, 0.30);
            color: #F3F0EC;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 700;
            font-size: 1.15rem;
            flex-shrink: 0;
        }

        .student-meta {
            flex: 1;
            min-width: 0;
        }

        .student-name {
            font-weight: 700;
            font-size: 1.05rem;
            color: #ffffff;
            margin-bottom: 2px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .student-sub {
            font-size: 0.8rem;
            color: var(--text-muted);
        }

        .status-pill {
            padding: 6px 14px;
            border-radius: 999px;
            font-size: 0.8rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            flex-shrink: 0;
        }

        .status-absent {
            background: rgba(239, 68, 68, 0.16);
            color: #f87171;
            border: 1px solid rgba(239, 68, 68, 0.3);
        }

        .status-late {
            background: rgba(245, 158, 11, 0.16);
            color: #fbbf24;
            border: 1px solid rgba(245, 158, 11, 0.3);
        }

        /* Class Details Grid */
        .info-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
            margin-bottom: 24px;
        }

        .info-chip {
            background: var(--card-surface);
            border: 1px solid var(--card-border);
            border-radius: 10px;
            padding: 10px 14px;
        }

        .info-chip-label {
            font-size: 0.72rem;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: var(--text-muted);
            margin-bottom: 2px;
        }

        .info-chip-val {
            font-size: 0.88rem;
            font-weight: 600;
            color: #f1f5f9;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* Form Controls */
        .form-label {
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--text-main);
            margin-bottom: 8px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
        }
        .form-label-main {
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .req-star {
            color: #F07184;
            font-weight: 700;
        }
        .label-hint {
            font-size: 0.78rem;
            font-weight: 500;
            color: var(--text-muted);
        }

        .form-control, .form-select {
            background-color: var(--card-surface);
            border: 1px solid rgba(219, 207, 207, 0.16);
            border-radius: var(--border-radius-md);
            color: #F3F0EC;
            padding: 11px 14px;
            font-size: 16px;
            transition: border-color 0.2s ease, background-color 0.2s ease;
        }
        .form-select {
            --bs-form-select-bg-img: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%23D8BEC4' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m2 5 6 6 6-6'/%3e%3c/svg%3e");
            padding-right: 36px;
        }

        .form-control:focus, .form-select:focus {
            background-color: #2A161D;
            border-color: var(--rose-accent);
            box-shadow: 0 0 0 3px rgba(216, 190, 196, 0.22);
            color: #F3F0EC;
        }

        .form-control::placeholder {
            color: #A39698;
        }

        .form-select option {
            background: #180C10;
            color: #F3F0EC;
        }

        /* Drag & Drop Upload Zone */
        .dropzone {
            border: 1.5px dashed rgba(219, 207, 207, 0.22);
            border-radius: var(--border-radius-md);
            background: var(--card-surface);
            padding: 22px 18px;
            text-align: center;
            cursor: pointer;
            transition: border-color 0.2s ease, background-color 0.2s ease;
            position: relative;
        }

        .dropzone:hover, .dropzone.dragover {
            border-color: var(--rose-accent);
            background: rgba(78, 28, 40, 0.28);
        }

        .dropzone-icon {
            font-size: 2rem;
            color: var(--rose-accent);
            margin-bottom: 8px;
        }

        .dropzone-text {
            font-weight: 600;
            font-size: 0.9rem;
            color: #f1f5f9;
            margin-bottom: 4px;
        }

        .dropzone-hint {
            font-size: 0.75rem;
            color: var(--text-muted);
            margin: 0;
        }

        /* Attachment Preview Card */
        .attachment-preview {
            display: none;
            background: var(--card-surface);
            border: 1px solid rgba(216, 190, 196, 0.28);
            border-radius: var(--border-radius-md);
            padding: 12px 16px;
            margin-top: 12px;
            align-items: center;
            gap: 14px;
        }

        .attachment-thumb {
            width: 48px;
            height: 48px;
            border-radius: 8px;
            object-fit: cover;
            border: 1px solid rgba(255, 255, 255, 0.1);
        }

        .attachment-doc-icon {
            width: 48px;
            height: 48px;
            border-radius: 8px;
            background: rgba(239, 68, 68, 0.15);
            color: #ef4444;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
            flex-shrink: 0;
        }

        .attachment-details {
            flex: 1;
            min-width: 0;
        }

        .attachment-name {
            font-size: 0.85rem;
            font-weight: 600;
            color: #f8fafc;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .attachment-size {
            font-size: 0.75rem;
            color: var(--text-muted);
        }

        .btn-remove-attachment {
            background: rgba(240, 113, 132, 0.14);
            border: 1px solid rgba(240, 113, 132, 0.30);
            color: #F07184;
            border-radius: 8px;
            padding: 6px 10px;
            font-size: 0.8rem;
            transition: background-color 0.2s ease, color 0.2s ease;
        }

        .btn-remove-attachment:hover {
            background: rgba(239, 68, 68, 0.3);
            color: #ffffff;
        }

        /* Submit Button */
        .btn-submit {
            background: var(--primary-accent);
            color: #F3F0EC;
            border: 1px solid rgba(216, 190, 196, 0.34);
            border-radius: var(--border-radius-md);
            padding: 13px 22px;
            min-height: 46px;
            font-size: 0.96rem;
            font-weight: 600;
            width: 100%;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            transition: background-color 0.2s ease, transform 0.15s ease;
            cursor: pointer;
        }

        .btn-submit:hover:not(:disabled) {
            transform: translateY(-1px);
            background: var(--primary-accent-hover);
        }

        .btn-submit:disabled {
            opacity: 0.65;
            cursor: not-allowed;
        }

        .portal-security-footer {
            margin-top: 24px;
            text-align: center;
            font-size: 0.75rem;
            color: var(--text-muted);
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }

        @media (max-width: 576px) {
            .portal-header {
                padding: 24px 20px 20px;
            }
            .portal-body {
                padding: 20px;
            }
            .info-grid {
                grid-template-columns: 1fr;
            }
            .student-banner {
                flex-direction: column;
                text-align: center;
            }
            .student-avatar {
                margin: 0 auto;
            }
        }
    </style>
</head>
<body>
    <div class="portal-container">
        <div class="portal-card">
            <div class="portal-header">
                <div class="portal-badge-icon">
                    <i class="bi bi-file-earmark-medical"></i>
                </div>
                <h1 class="portal-title">Submit Excuse Letter</h1>
                <p class="portal-subtitle">Smart Classroom Attendance • Verified Parent / Guardian Portal</p>
            </div>

            <div class="portal-body">
                <!-- Student Banner -->
                <div class="student-banner">
                    <div class="student-avatar">
                        {{ strtoupper(substr($attendance->user?->name ?? 'S', 0, 1)) }}
                    </div>
                    <div class="student-meta">
                        <div class="student-name">{{ $attendance->user?->name ?? 'Student' }}</div>
                        <div class="student-sub">
                            Student ID: <strong>{{ $attendance->user?->student_number ?? 'N/A' }}</strong>
                            @if($attendance->user?->course)
                                &bull; {{ $attendance->user?->course }} {{ $attendance->user?->section }}
                            @endif
                        </div>
                    </div>
                    <div>
                        <span class="status-pill {{ strtolower($attendance->status) === 'absent' ? 'status-absent' : 'status-late' }}">
                            {{ $attendance->status }}
                        </span>
                    </div>
                </div>

                <!-- Class & Date Details -->
                <div class="info-grid">
                    <div class="info-chip">
                        <div class="info-chip-label"><i class="bi bi-journal-bookmark me-1"></i> Subject / Course</div>
                        <div class="info-chip-val" title="{{ $attendance->subject?->name ?? $attendance->subject_code }}">
                            {{ $attendance->subject_code }} &bull; {{ $attendance->subject?->name ?? 'Class' }}
                        </div>
                    </div>
                    <div class="info-chip">
                        <div class="info-chip-label"><i class="bi bi-calendar-event me-1"></i> Date of Record</div>
                        <div class="info-chip-val">
                            {{ $attendance->date ? $attendance->date->format('l, F j, Y') : 'N/A' }}
                        </div>
                    </div>
                    <div class="info-chip">
                        <div class="info-chip-label"><i class="bi bi-person-badge me-1"></i> Class Instructor</div>
                        <div class="info-chip-val">
                            {{ $attendance->subject?->instructorUser?->name ?? 'Assigned Instructor' }}
                        </div>
                    </div>
                    <div class="info-chip">
                        <div class="info-chip-label"><i class="bi bi-clock-history me-1"></i> Review Window</div>
                        <div class="info-chip-val" style="color: var(--rose-accent);">
                            @if($attendance->date)
                                Recommended by {{ $attendance->date->copy()->addDays(3)->format('M d, Y') }}
                            @else
                                Submit promptly for review
                            @endif
                        </div>
                    </div>
                </div>

                @if(session('error'))
                    <div class="alert alert-danger" role="alert" style="background: rgba(240, 113, 132, 0.14); border-color: rgba(240, 113, 132, 0.32); color: #F5B4BE; border-radius: var(--border-radius-md);">
                        <i class="bi bi-exclamation-circle me-2"></i> {{ session('error') }}
                    </div>
                @endif

                @if($errors->any())
                    <div class="alert alert-danger" role="alert" style="background: rgba(240, 113, 132, 0.14); border-color: rgba(240, 113, 132, 0.32); color: #F5B4BE; border-radius: var(--border-radius-md);">
                        <div class="fw-semibold mb-1"><i class="bi bi-exclamation-circle me-2"></i>Please review the form:</div>
                        <ul class="mb-0 ps-3 small">
                            @foreach($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div id="clientErrorAlert" class="alert alert-danger d-none" role="alert" style="background: rgba(240, 113, 132, 0.14); border-color: rgba(240, 113, 132, 0.32); color: #F5B4BE; border-radius: var(--border-radius-md);">
                    <i class="bi bi-exclamation-circle me-2"></i> <span id="clientErrorMsg"></span>
                </div>

                <form id="guestExcuseForm" action="{{ \Illuminate\Support\Facades\URL::temporarySignedRoute('guest.excuse.store', now()->addHours(2), ['attendance' => $attendance->id]) }}" method="POST" enctype="multipart/form-data">
                    @csrf

                    <!-- Reason Category -->
                    <div class="mb-3">
                        <label class="form-label" for="reasonCategory">
                            <span class="form-label-main">Primary Reason Category <span class="req-star" aria-hidden="true">*</span></span>
                        </label>
                        <select name="reason_category" id="reasonCategory" class="form-select" required>
                            <option value="" disabled @selected(!old('reason_category'))>Select the primary reason...</option>
                            <option value="Medical Illness" @selected(old('reason_category') === 'Medical Illness')>Illness / Medical Health Issue</option>
                            <option value="Family Emergency" @selected(old('reason_category') === 'Family Emergency')>Urgent Family Emergency</option>
                            <option value="Official School Activity" @selected(old('reason_category') === 'Official School Activity')>Official School / Extracurricular Activity</option>
                            <option value="Severe Weather" @selected(old('reason_category') === 'Severe Weather')>Severe Weather / Transport Interruption</option>
                            <option value="Personal / Other" @selected(old('reason_category') === 'Personal / Other')>Other Urgent Personal Matter</option>
                        </select>
                    </div>

                    <!-- Reason Description -->
                    <div class="mb-3">
                        <label class="form-label" for="reasonText">
                            <span class="form-label-main">Explanation &amp; Details <span class="req-star" aria-hidden="true">*</span></span>
                            <span class="label-hint" id="charCount">0 / 1000</span>
                        </label>
                        <textarea name="reason" id="reasonText" class="form-control" rows="4" maxlength="1000" required placeholder="Please provide specific details explaining why the student was absent or late, including symptoms, recovery dates, or emergency circumstances...">{{ old('reason') }}</textarea>
                    </div>

                    <!-- Parent / Guardian Contact Details -->
                    <div class="row g-3 mb-3">
                        <div class="col-sm-6">
                            <label class="form-label" for="parentName">
                                <span>Parent / Guardian Name</span>
                                <span class="label-hint">Optional</span>
                            </label>
                            <div class="input-group">
                                <span class="input-group-text" style="background: #2A161D; border-color: rgba(219, 207, 207, 0.16); color: var(--text-muted);">
                                    <i class="bi bi-person" aria-hidden="true"></i>
                                </span>
                                <input type="text" name="parent_name" id="parentName" class="form-control" value="{{ old('parent_name') }}" autocomplete="name" placeholder="e.g. Maria Santos">
                            </div>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="parentPhone">
                                <span>Contact Phone Number</span>
                                <span class="label-hint">Optional</span>
                            </label>
                            <div class="input-group">
                                <span class="input-group-text" style="background: #2A161D; border-color: rgba(219, 207, 207, 0.16); color: var(--text-muted);">
                                    <i class="bi bi-telephone" aria-hidden="true"></i>
                                </span>
                                <input type="tel" name="parent_phone" id="parentPhone" class="form-control" value="{{ old('parent_phone') }}" autocomplete="tel" inputmode="tel" placeholder="e.g. 0917-123-4567">
                            </div>
                        </div>
                    </div>

                    <!-- Attachment Upload Zone -->
                    <div class="mb-4">
                        <label class="form-label" for="attachmentInput">
                            <span>Supporting Document / Medical Certificate</span>
                            <span class="label-hint">Optional (Max 5MB)</span>
                        </label>

                        <div id="dropzone" class="dropzone">
                            <input type="file" id="attachmentInput" name="attachment" accept=".jpg,.jpeg,.png,.webp,.pdf" class="d-none">
                            <div class="dropzone-icon">
                                <i class="bi bi-cloud-arrow-up"></i>
                            </div>
                            <div class="dropzone-text">Click or drag file here to attach document</div>
                            <p class="dropzone-hint">Accepted formats: JPG, PNG, WEBP, or PDF (Medical note, doctor's excuse, parent letter)</p>
                        </div>

                        <!-- Preview Card -->
                        <div id="attachmentPreview" class="attachment-preview">
                            <img id="previewImg" class="attachment-thumb d-none" alt="Document Preview">
                            <div id="previewDocIcon" class="attachment-doc-icon d-none">
                                <i class="bi bi-file-earmark-pdf"></i>
                            </div>
                            <div class="attachment-details">
                                <div id="previewName" class="attachment-name">document.pdf</div>
                                <div id="previewSize" class="attachment-size">0 KB</div>
                            </div>
                            <button type="button" id="removeAttachmentBtn" class="btn-remove-attachment">
                                <i class="bi bi-trash3 me-1"></i> Remove
                            </button>
                        </div>
                    </div>

                    <!-- Submit Action -->
                    <button type="submit" id="submitBtn" class="btn-submit">
                        <i class="bi bi-send-check"></i>
                        <span id="submitBtnText">Submit Excuse Letter for Review</span>
                        <div id="submitSpinner" class="spinner-border spinner-border-sm d-none" role="status"></div>
                    </button>
                </form>

                <div class="portal-security-footer">
                    <i class="bi bi-shield-lock-fill" style="color: var(--rose-accent);" aria-hidden="true"></i>
                    <span>Secure single-use verified portal. Submissions are delivered directly to the instructor.</span>
                </div>
            </div>
        </div>
    </div>

    <script nonce="{{ csp_nonce() }}">
        document.addEventListener('DOMContentLoaded', function() {
            const dropzone = document.getElementById('dropzone');
            const fileInput = document.getElementById('attachmentInput');
            const preview = document.getElementById('attachmentPreview');
            const previewImg = document.getElementById('previewImg');
            const previewDocIcon = document.getElementById('previewDocIcon');
            const previewName = document.getElementById('previewName');
            const previewSize = document.getElementById('previewSize');
            const removeBtn = document.getElementById('removeAttachmentBtn');
            const charCount = document.getElementById('charCount');
            const reasonText = document.getElementById('reasonText');
            const form = document.getElementById('guestExcuseForm');
            const submitBtn = document.getElementById('submitBtn');
            const submitBtnText = document.getElementById('submitBtnText');
            const submitSpinner = document.getElementById('submitSpinner');
            const clientErrorAlert = document.getElementById('clientErrorAlert');
            const clientErrorMsg = document.getElementById('clientErrorMsg');

            function showError(msg) {
                clientErrorMsg.textContent = msg;
                clientErrorAlert.classList.remove('d-none');
                clientErrorAlert.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }

            function clearError() {
                clientErrorAlert.classList.add('d-none');
                clientErrorMsg.textContent = '';
            }

            // Character Counter
            reasonText.addEventListener('input', function() {
                const len = this.value.length;
                charCount.textContent = `${len} / 1000`;
                if (len >= 950) {
                    charCount.classList.add('text-warning');
                } else {
                    charCount.classList.remove('text-warning');
                }
            });

            // Dropzone click triggers input
            dropzone.addEventListener('click', function() {
                fileInput.click();
            });

            // Drag and drop events
            ['dragenter', 'dragover'].forEach(eventName => {
                dropzone.addEventListener(eventName, function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    dropzone.classList.add('dragover');
                });
            });

            ['dragleave', 'drop'].forEach(eventName => {
                dropzone.addEventListener(eventName, function(e) {
                    e.preventDefault();
                    e.stopPropagation();
                    dropzone.classList.remove('dragover');
                });
            });

            dropzone.addEventListener('drop', function(e) {
                const files = e.dataTransfer?.files;
                if (files && files.length > 0) {
                    const dropped = files[0];
                    if (typeof DataTransfer !== 'undefined') {
                        const dt = new DataTransfer();
                        dt.items.add(dropped);
                        fileInput.files = dt.files;
                    } else {
                        try { fileInput.files = files; } catch (_) {}
                    }
                    handleSelectedFile(dropped);
                }
            });

            fileInput.addEventListener('change', function() {
                if (this.files && this.files.length > 0) {
                    handleSelectedFile(this.files[0]);
                }
            });

            function formatBytes(bytes, decimals = 1) {
                if (bytes === 0) return '0 Bytes';
                const k = 1024;
                const dm = decimals < 0 ? 0 : decimals;
                const sizes = ['Bytes', 'KB', 'MB', 'GB'];
                const i = Math.floor(Math.log(bytes) / Math.log(k));
                return parseFloat((bytes / Math.pow(k, i)).toFixed(dm)) + ' ' + sizes[i];
            }

            function handleSelectedFile(file) {
                clearError();
                const maxBytes = 5 * 1024 * 1024; // 5MB

                if (file.size > maxBytes) {
                    showError('Selected file exceeds the 5MB size limit. Please upload a smaller file or compressed image.');
                    fileInput.value = '';
                    preview.style.display = 'none';
                    return;
                }

                const validMimes = ['image/jpeg', 'image/png', 'image/jpg', 'image/webp', 'application/pdf'];
                const validExts = /\.(jpg|jpeg|png|webp|pdf)$/i;

                if (!validMimes.includes(file.type) && !validExts.test(file.name)) {
                    showError('Invalid file type. Only JPG, PNG, WEBP, and PDF documents are supported.');
                    fileInput.value = '';
                    preview.style.display = 'none';
                    return;
                }

                previewName.textContent = file.name;
                previewSize.textContent = formatBytes(file.size);

                if (file.type.startsWith('image/')) {
                    const reader = new FileReader();
                    reader.onload = function(e) {
                        previewImg.src = e.target.result;
                        previewImg.classList.remove('d-none');
                        previewDocIcon.classList.add('d-none');
                    };
                    reader.readAsDataURL(file);
                } else {
                    previewImg.classList.add('d-none');
                    previewDocIcon.classList.remove('d-none');
                }

                preview.style.display = 'flex';
            }

            removeBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                fileInput.value = '';
                preview.style.display = 'none';
                previewImg.src = '';
                clearError();
            });

            // Initialize counter for preserved old() value
            reasonText.dispatchEvent(new Event('input'));

            // Prevent double submission
            form.addEventListener('submit', function(e) {
                clearError();
                const text = reasonText.value.trim();
                if (text.length < 5) {
                    e.preventDefault();
                    showError('Please provide a meaningful explanation (at least 5 characters).');
                    reasonText.focus();
                    return;
                }

                submitBtn.disabled = true;
                submitBtnText.textContent = 'Submitting Excuse...';
                submitSpinner.classList.remove('d-none');
            });
        });
    </script>
</body>
</html>
