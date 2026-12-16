<!DOCTYPE html>
<html lang="en" class="oc-scroll-page">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="color-scheme" content="dark">
    <meta name="theme-color" content="#0E0709">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <title>{{ isset($status) && $status === 'success' ? 'Excuse Submitted Successfully' : 'Excuse Submission Status' }} - Smart Classroom Attendance</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-9ndCyUaIbzAi2FUVXJi0CjmCapSmO7SnpJef0486qhLnuZ2cdeRhO02iuK6FUUVM" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" integrity="sha384-4LISF5TTJX/fLmGSxO53rV4miRxdg84mZsxmO8Rx5jGtp/LbrixFETvWa5a6sESd" crossorigin="anonymous">
    <link rel="stylesheet" href="{{ asset('css/pwa-ui.css') }}?v={{ filemtime(public_path('css/pwa-ui.css')) }}">
    <script @cspNonce src="{{ asset('js/viewport-lock.js') }}?v={{ filemtime(public_path('js/viewport-lock.js')) }}"></script>
    <style>
        body {
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            background: radial-gradient(640px circle at 15% 0%, rgba(119, 72, 82, 0.28), transparent 60%), #0E0709;
            color: #F3F0EC;
            min-height: 100%;
            min-height: var(--oc-lvh-fallback, 100lvh);
            display: flex;
            align-items: safe center;
            justify-content: center;
            padding: max(24px, var(--oc-sat-static, 0px)) max(16px, var(--oc-sar-static, 0px))
                max(24px, var(--oc-sab-static, 0px)) max(16px, var(--oc-sal-static, 0px));
            margin: 0;
        }

        .result-container {
            max-width: 520px;
            width: 100%;
            margin: 0 auto;
        }

        .result-card {
            background: #180C10;
            border: 1px solid rgba(219, 207, 207, 0.12);
            border-radius: 18px;
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.65);
            padding: 36px 30px 30px;
            text-align: center;
            position: relative;
            overflow: hidden;
        }

        .result-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: {{ isset($status) && $status === 'success' ? 'linear-gradient(90deg, #4E1C28, #45C997, #4E1C28)' : 'linear-gradient(90deg, #4E1C28, #D8BEC4, #4E1C28)' }};
        }

        .icon-circle {
            width: 80px;
            height: 80px;
            margin: 0 auto 20px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2.5rem;
            position: relative;
        }

        .icon-success {
            background: rgba(16, 185, 129, 0.15);
            color: #34d399;
            border: 2px solid rgba(16, 185, 129, 0.3);
            box-shadow: 0 0 25px rgba(16, 185, 129, 0.25);
        }

        .icon-info {
            background: rgba(108, 182, 232, 0.14);
            color: #6CB6E8;
            border: 2px solid rgba(108, 182, 232, 0.30);
            box-shadow: 0 0 25px rgba(108, 182, 232, 0.20);
        }

        .result-title {
            font-size: 1.45rem;
            font-weight: 700;
            color: #F3F0EC;
            letter-spacing: -0.02em;
            margin-bottom: 8px;
        }

        .result-desc {
            font-size: 0.92rem;
            color: #B8AEAE;
            line-height: 1.5;
            margin-bottom: 24px;
        }

        /* Summary Info Box */
        .summary-box {
            background: #211116;
            border: 1px solid rgba(219, 207, 207, 0.11);
            border-radius: 12px;
            padding: 16px 20px;
            margin-bottom: 20px;
            text-align: left;
        }

        .summary-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 8px 0;
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
            font-size: 0.85rem;
        }

        .summary-row:last-child {
            border-bottom: none;
            padding-bottom: 0;
        }

        .summary-row:first-child {
            padding-top: 0;
        }

        .summary-label {
            color: #A39698;
            font-weight: 500;
        }

        .summary-val {
            color: #F3F0EC;
            font-weight: 600;
            text-align: right;
        }
        .summary-val-ref {
            color: #D8BEC4;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
        }
        .summary-val-ok { color: #45C997; }
        .summary-val-warn { color: #EAB354; }
        .summary-val-danger { color: #F07184; }

        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 700;
        }

        .status-pending {
            background: rgba(245, 158, 11, 0.15);
            color: #fbbf24;
            border: 1px solid rgba(245, 158, 11, 0.3);
        }

        .status-approved {
            background: rgba(16, 185, 129, 0.15);
            color: #34d399;
            border: 1px solid rgba(16, 185, 129, 0.3);
        }

        .status-rejected {
            background: rgba(239, 68, 68, 0.15);
            color: #f87171;
            border: 1px solid rgba(239, 68, 68, 0.3);
        }

        /* Timeline Box */
        .timeline-box {
            background: rgba(78, 28, 40, 0.28);
            border: 1px solid rgba(216, 190, 196, 0.28);
            border-radius: 12px;
            padding: 14px 16px;
            margin-bottom: 20px;
            display: flex;
            align-items: flex-start;
            gap: 12px;
            text-align: left;
        }

        .timeline-icon {
            font-size: 1.25rem;
            color: #D8BEC4;
            flex-shrink: 0;
            margin-top: 2px;
        }

        .timeline-text {
            font-size: 0.82rem;
            color: #DBD5D3;
            line-height: 1.45;
        }

        .portal-cta-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            width: 100%;
            min-height: 44px;
            padding: 11px 18px;
            margin-bottom: 18px;
            border-radius: 12px;
            background: #4E1C28;
            border: 1px solid rgba(216, 190, 196, 0.34);
            color: #F3F0EC;
            font-size: 0.9rem;
            font-weight: 600;
            text-decoration: none;
            transition: background-color 150ms ease;
        }
        .portal-cta-btn:hover {
            background: #5F2231;
            color: #FFFFFF;
        }

        .result-footer {
            font-size: 0.75rem;
            color: #A39698;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }
    </style>
</head>
<body>
    <div class="result-container">
        <div class="result-card">
            @if(isset($status) && $status === 'success')
                <div class="icon-circle icon-success">
                    <i class="bi bi-check-lg"></i>
                </div>
                <h1 class="result-title">Excuse Submitted</h1>
                <p class="result-desc">Your official excuse letter has been recorded in the attendance system and forwarded to the assigned class instructor.</p>

                @if(isset($attendance))
                    <div class="summary-box">
                        <div class="summary-row">
                            <span class="summary-label">Reference ID</span>
                            <span class="summary-val summary-val-ref">#EXC-{{ $excuse->id ?? 'SUB' }}-{{ $attendance->id }}</span>
                        </div>
                        <div class="summary-row">
                            <span class="summary-label">Student</span>
                            <span class="summary-val">{{ $attendance->user->name ?? 'N/A' }}</span>
                        </div>
                        <div class="summary-row">
                            <span class="summary-label">Subject</span>
                            <span class="summary-val">{{ $attendance->subject_code }}</span>
                        </div>
                        <div class="summary-row">
                            <span class="summary-label">Class Date</span>
                            <span class="summary-val">{{ $attendance->date ? $attendance->date->format('M d, Y') : 'N/A' }}</span>
                        </div>
                        <div class="summary-row">
                            <span class="summary-label">Review Status</span>
                            <span class="summary-val">
                                <span class="status-badge status-pending">
                                    <i class="bi bi-hourglass-split"></i> Pending Teacher Review
                                </span>
                            </span>
                        </div>
                        @if(isset($excuse) && !empty($excuse->attachments))
                            <div class="summary-row">
                                <span class="summary-label">Attachment</span>
                                <span class="summary-val summary-val-ok">
                                    <i class="bi bi-paperclip me-1" aria-hidden="true"></i> Document Attached
                                </span>
                            </div>
                        @endif
                    </div>
                @endif

                <div class="timeline-box">
                    <i class="bi bi-bell-fill timeline-icon"></i>
                    <div class="timeline-text">
                        The instructor has received an urgent in-app notification. Once they inspect your reason and medical certificate, the attendance status will automatically update.
                    </div>
                </div>
            @else
                <div class="icon-circle icon-info">
                    <i class="bi bi-info-lg"></i>
                </div>
                <h1 class="result-title">Excuse Notice</h1>
                <p class="result-desc">{{ $message ?? 'An excuse letter has already been submitted for this attendance session.' }}</p>

                @if(isset($attendance) && isset($excuse))
                    <div class="summary-box">
                        <div class="summary-row">
                            <span class="summary-label">Student</span>
                            <span class="summary-val">{{ $attendance->user->name ?? 'N/A' }}</span>
                        </div>
                        <div class="summary-row">
                            <span class="summary-label">Subject</span>
                            <span class="summary-val">{{ $attendance->subject_code }}</span>
                        </div>
                        <div class="summary-row">
                            <span class="summary-label">Submission Date</span>
                            <span class="summary-val">{{ $excuse->created_at ? $excuse->created_at->format('M d, Y h:i A') : 'N/A' }}</span>
                        </div>
                        <div class="summary-row">
                            <span class="summary-label">Current Status</span>
                            <span class="summary-val">
                                @if($excuse->status === 'approved')
                                    <span class="status-badge status-approved">
                                        <i class="bi bi-check-circle-fill"></i> Approved
                                    </span>
                                @elseif($excuse->status === 'rejected')
                                    <span class="status-badge status-rejected">
                                        <i class="bi bi-x-circle-fill"></i> Declined
                                    </span>
                                @else
                                    <span class="status-badge status-pending">
                                        <i class="bi bi-hourglass-split"></i> Pending Review
                                    </span>
                                @endif
                            </span>
                        </div>
                        @if($excuse->admin_notes)
                            @php
                                $noteToneClass = $excuse->status === 'approved'
                                    ? 'summary-val-ok'
                                    : ($excuse->status === 'rejected' ? 'summary-val-danger' : 'summary-val-warn');
                            @endphp
                            <div class="summary-row">
                                <span class="summary-label">Teacher Note</span>
                                <span class="summary-val {{ $noteToneClass }}">{{ $excuse->admin_notes }}</span>
                            </div>
                        @endif
                    </div>
                @endif

                <div class="timeline-box">
                    <i class="bi bi-question-circle-fill timeline-icon"></i>
                    <div class="timeline-text">
                        If you need to submit additional medical records or update your justification, please contact the instructor directly or log in to your Parent Dashboard.
                    </div>
                </div>
            @endif

            <a href="{{ route('login') }}" class="portal-cta-btn">
                <i class="bi bi-box-arrow-in-right"></i>
                <span>Sign In to Parent Portal</span>
            </a>

            <div class="result-footer">
                <i class="bi bi-shield-check" style="color:#D8BEC4;"></i>
                <span>Osmeña Colleges Mobo &bull; Smart Classroom Attendance</span>
            </div>
        </div>
    </div>
</body>
</html>
