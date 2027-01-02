@extends('layouts.app')

@section('portal-title', 'Policy Management')
@section('page-title', 'Privacy & Terms')
@section('page-sub', 'Manage, version, and publish Privacy Notice and Terms & Conditions')

@section('content')
<style>
    .policy-admin-card {
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(212, 175, 55, 0.22);
        border-radius: 16px;
        overflow: hidden;
        margin-bottom: 30px;
    }
    .policy-admin-header {
        padding: 16px 24px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 16px;
    }
    .policy-admin-tabs {
        display: flex;
        gap: 8px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        padding: 0 24px;
        background: rgba(0, 0, 0, 0.15);
    }
    .policy-tab-btn {
        background: transparent;
        border: none;
        color: rgba(255, 255, 255, 0.65);
        padding: 16px 20px;
        font-size: 0.92rem;
        font-weight: 600;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        position: relative;
        transition: 0.2s;
        transition-property: color, background-color, border-color, box-shadow, opacity, transform, scale;
    }
    .policy-tab-btn:hover {
        color: #fff;
    }
    .policy-tab-btn.active {
        color: var(--admin-gold, #D4AF37);
        font-weight: 700;
    }
    .policy-tab-btn.active::after {
        content: '';
        position: absolute;
        bottom: 0;
        left: 0;
        right: 0;
        height: 3px;
        background: var(--admin-gold, #D4AF37);
        border-radius: 3px 3px 0 0;
    }
    .policy-admin-body {
        padding: 24px;
    }
    .field-label {
        font-size: 0.75rem;
        font-weight: 600;
        color: rgba(248, 231, 211, 0.8);
        margin-bottom: 6px;
        display: block;
    }
    .policy-editor-textarea {
        width: 100%;
        min-height: 480px;
        padding: 18px;
        border-radius: 14px;
        border: 1px solid rgba(255, 255, 255, 0.14);
        background: rgba(15, 8, 10, 0.85);
        color: #f8e7d3;
        font-family: 'Consolas', 'Monaco', 'Courier New', monospace;
        font-size: 0.88rem;
        line-height: 1.6;
        outline: none;
        resize: vertical;
        box-sizing: border-box;
        transition: border-color 0.2s;
    }
    .policy-editor-bar { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 10px; }
    .policy-editor-bar[hidden], .policy-editor-textarea[hidden] { display: none; }
    .policy-editor-bar .btn { min-height: 40px; }
    .policy-editor-bar [data-policy-code] { margin-left: auto; }
    .policy-editor-textarea[contenteditable] { max-height: 70vh; overflow-y: auto; font-family: inherit; font-size: 0.9375rem; overflow-wrap: anywhere; }
    .policy-editor-textarea :is(h2, h3, h4, h5) { margin: 1.25em 0 0.4em; font-size: 1.0625rem; font-weight: 700; color: inherit; }
    .policy-editor-textarea :is(h4, h5) { font-size: 0.9375rem; }
    .policy-editor-textarea p { margin: 0 0 0.75em; }
    .policy-editor-textarea :is(ul, ol) { margin: 0 0 0.75em; padding-left: 1.4em; }
    .policy-editor-textarea > :first-child :first-child { margin-top: 0; }
    .policy-editor-textarea:focus {
        border-color: var(--admin-gold, #D4AF37);
        box-shadow: 0 0 0 3px rgba(212, 175, 55, 0.15);
    }
    .btn-gold {
        background: linear-gradient(135deg, #d8b35c, #b8974d);
        color: #1a080a;
        font-weight: 700;
        border: none;
        border-radius: 12px;
        padding: 10px 22px;
        transition: 0.2s;
        transition-property: color, background-color, border-color, box-shadow, opacity, transform, scale;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        text-decoration: none;
    }
    .btn-gold:hover {
        background: linear-gradient(135deg, #c9a551, #a7843f);
        color: #000;
        transform: translateY(-1px);
    }
    .btn-outline-custom {
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.16);
        color: #f8e7d3;
        border-radius: 12px;
        padding: 10px 18px;
        font-weight: 600;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        text-decoration: none;
        transition: 0.2s;
        transition-property: color, background-color, border-color, box-shadow, opacity, transform, scale;
    }
    .btn-outline-custom:hover {
        background: rgba(255, 255, 255, 0.12);
        color: #fff;
    }
    .badge-status {
        padding: 4px 10px;
        border-radius: 99px;
        font-size: 0.75rem;
        font-weight: 600;
    }
    .badge-custom {
        background: rgba(59, 130, 246, 0.2);
        color: #93c5fd;
        border: 1px solid rgba(59, 130, 246, 0.4);
    }
    .badge-default {
        background: rgba(34, 197, 94, 0.2);
        color: #86efac;
        border: 1px solid rgba(34, 197, 94, 0.4);
    }
    @media (max-width: 991.98px) {
        .policy-page { padding: 0 !important; }
        .policy-admin-header { padding: 18px 16px; }
        .policy-admin-body { padding: 18px 16px; }
        .policy-admin-tabs { padding: 0 8px; }
        .policy-tab-btn { flex: 1 1 0; flex-wrap: wrap; justify-content: center; min-height: 48px; padding: 12px 6px; }
        .policy-tab-btn .badge-status { margin: 0 !important; }
        .policy-tab-btn > .bi { display: none; }
        .policy-editor-textarea { min-height: 360px; padding: 14px; }
    }
</style>

<div class="container-fluid px-4 py-3 policy-page">
    @if($errors->any())
        <x-alert-banner class="alert alert-danger" style="background:var(--af-danger-bg); border-color:var(--af-danger-border); color:var(--af-danger); border-radius:14px;" role="alert" data-alert-transient>
            <i class="bi bi-exclamation-triangle-fill me-2"></i> {{ $errors->first() }}
        </x-alert-banner>
    @endif

    <div class="policy-admin-card">
        <div class="policy-admin-header">
            <div>
                <h1 data-same-title>Privacy &amp; Terms</h1>
                <p class="mb-0 text-muted" style="font-size:0.88rem;">
                    Edit what people read before they sign up.
                </p>
            </div>

            <div class="d-flex align-items-center gap-2">
                <a href="{{ route('privacy') }}" target="_blank" rel="noopener noreferrer" class="btn-outline-custom">
                    <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Privacy page
                </a>
                <a href="{{ route('terms') }}" target="_blank" rel="noopener noreferrer" class="btn-outline-custom">
                    <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i> Terms page
                </a>
            </div>
        </div>

        @php
            $activeTab = request('tab', 'privacy');
        @endphp

        <!-- Navigation Tabs -->
        <div class="policy-admin-tabs">
            <button type="button" class="policy-tab-btn {{ $activeTab === 'privacy' ? 'active' : '' }}" onclick="switchPolicyTab('privacy')">
                <i class="bi bi-shield-check"></i> Privacy Notice
                @if($privacy['is_custom'])
                    <span class="badge-status badge-custom ms-1">Customized</span>
                @else
                    <span class="badge-status badge-default ms-1">Standard text</span>
                @endif
            </button>
            <button type="button" class="policy-tab-btn {{ $activeTab === 'terms' ? 'active' : '' }}" onclick="switchPolicyTab('terms')">
                <i class="bi bi-file-earmark-text"></i> Terms & Conditions
                @if($terms['is_custom'])
                    <span class="badge-status badge-custom ms-1">Customized</span>
                @else
                    <span class="badge-status badge-default ms-1">Standard text</span>
                @endif
            </button>
        </div>

        <div class="policy-admin-body">
            <!-- TAB 1: Privacy Policy Form -->
            <div id="tab-privacy" style="display: {{ $activeTab === 'privacy' ? 'block' : 'none' }};">
                <form data-guard-unsaved action="{{ route('admin.policies.update') }}" method="POST" id="formPrivacy">
                    @csrf
                    <input type="hidden" name="policy_type" value="privacy">

                    <div class="row g-3 mb-4">
                        <div class="col-md-4">
                            <label class="field-label" for="privacy_version">Policy Version</label>
                            <input type="text" name="privacy_version" id="privacy_version" class="form-control" style="background:rgba(255,255,255,0.06); border-color:rgba(255,255,255,0.15); color:#fff; border-radius:10px;" value="{{ old('privacy_version', $privacy['version']) }}" required>
                            <small class="text-muted">e.g., 1.0, 1.1, 2.0</small>
                        </div>
                        <div class="col-md-4">
                            <label class="field-label" for="privacy_effective_date">Effective Date</label>
                            <input type="date" name="privacy_effective_date" id="privacy_effective_date" class="form-control" style="background:rgba(255,255,255,0.06); border-color:rgba(255,255,255,0.15); color:#fff; border-radius:10px;" value="{{ old('privacy_effective_date', $privacy['raw_effective']) }}" required>
                            <small class="text-muted">Date the policy became active</small>
                        </div>
                        <div class="col-md-4">
                            <label class="field-label">Last Updated</label>
                            <input type="text" class="form-control" style="background:rgba(255,255,255,0.03); border-color:rgba(255,255,255,0.1); color:#aaa; border-radius:10px;" value="{{ $privacy['updated_at'] }}" readonly>
                            <small class="text-muted">Automatically updated on save</small>
                        </div>
                    </div>

                    @include('admin.policies._editor', ['name' => 'privacy_content', 'text' => old('privacy_content', $privacy['content'])])

                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 pt-3 border-top border-secondary border-opacity-25">
                        <div class="d-flex align-items-center gap-2">
                            <button type="submit" class="btn-gold">
                                <i class="bi bi-check2-circle"></i> Save & Publish Privacy Notice
                            </button>
                        </div>

                        @if($privacy['is_custom'])
                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="confirmResetPolicy('privacy')">
                            <i class="bi bi-arrow-counterclockwise me-1"></i> Reset to Default
                        </button>
                        @endif
                    </div>
                </form>
            </div>

            <!-- TAB 2: Terms & Conditions Form -->
            <div id="tab-terms" style="display: {{ $activeTab === 'terms' ? 'block' : 'none' }};">
                <form data-guard-unsaved action="{{ route('admin.policies.update') }}" method="POST" id="formTerms">
                    @csrf
                    <input type="hidden" name="policy_type" value="terms">

                    <div class="row g-3 mb-4">
                        <div class="col-md-4">
                            <label class="field-label" for="terms_version">Terms Version</label>
                            <input type="text" name="terms_version" id="terms_version" class="form-control" style="background:rgba(255,255,255,0.06); border-color:rgba(255,255,255,0.15); color:#fff; border-radius:10px;" value="{{ old('terms_version', $terms['version']) }}" required>
                            <small class="text-muted">e.g., 1.0, 1.1, 2.0</small>
                        </div>
                        <div class="col-md-4">
                            <label class="field-label" for="terms_effective_date">Effective Date</label>
                            <input type="date" name="terms_effective_date" id="terms_effective_date" class="form-control" style="background:rgba(255,255,255,0.06); border-color:rgba(255,255,255,0.15); color:#fff; border-radius:10px;" value="{{ old('terms_effective_date', $terms['raw_effective']) }}" required>
                            <small class="text-muted">Date terms became effective</small>
                        </div>
                        <div class="col-md-4">
                            <label class="field-label">Last Updated</label>
                            <input type="text" class="form-control" style="background:rgba(255,255,255,0.03); border-color:rgba(255,255,255,0.1); color:#aaa; border-radius:10px;" value="{{ $terms['updated_at'] }}" readonly>
                            <small class="text-muted">Automatically updated on save</small>
                        </div>
                    </div>

                    @include('admin.policies._editor', ['name' => 'terms_content', 'text' => old('terms_content', $terms['content'])])

                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 pt-3 border-top border-secondary border-opacity-25">
                        <div class="d-flex align-items-center gap-2">
                            <button type="submit" class="btn-gold">
                                <i class="bi bi-check2-circle"></i> Save & Publish Terms & Conditions
                            </button>
                        </div>

                        @if($terms['is_custom'])
                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="confirmResetPolicy('terms')">
                            <i class="bi bi-arrow-counterclockwise me-1"></i> Reset to Default
                        </button>
                        @endif
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Reset Form (Hidden) -->
<form id="resetPolicyForm" action="{{ route('admin.policies.reset') }}" method="POST" style="display:none;">
    @csrf
    <input type="hidden" name="type" id="resetType" value="privacy">
</form>

<script @cspNonce>
function switchPolicyTab(tab) {
    document.querySelectorAll('.policy-tab-btn').forEach(btn => btn.classList.remove('active'));
    document.getElementById('tab-privacy').style.display = 'none';
    document.getElementById('tab-terms').style.display = 'none';

    if (tab === 'privacy') {
        document.querySelectorAll('.policy-tab-btn')[0].classList.add('active');
        document.getElementById('tab-privacy').style.display = 'block';
    } else {
        document.querySelectorAll('.policy-tab-btn')[1].classList.add('active');
        document.getElementById('tab-terms').style.display = 'block';
    }
}

async function confirmResetPolicy(type) {
    const name = type === 'privacy' ? 'Privacy Notice' : 'Terms & Conditions';
    const ok = await (window.afConfirm
        ? window.afConfirm(`Reset ${name} back to the system default content? Any custom modifications will be removed.`, {
            title: 'Reset policy to default',
            confirmLabel: 'Reset policy',
            tone: 'danger',
        })
        : Promise.resolve(true));
    if (ok) {
        document.getElementById('resetType').value = type;
        document.getElementById('resetPolicyForm').submit();
    }
}
</script>
<script @cspNonce src="{{ asset('js/policy-editor.js') }}?v={{ filemtime(public_path('js/policy-editor.js')) }}"></script>
@endsection
