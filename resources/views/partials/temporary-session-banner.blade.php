@if(Auth::check() && session('device_usage.mode') === 'temporary' && !request()->routeIs('device.auth.*', 'mobile.scan', 'password.change.form', 'student.pending-approval'))
<div class="temp-session-banner" id="temporarySessionBanner" role="status" aria-live="polite"
     style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px 14px;padding:10px 14px;margin:0 0 14px;border-radius:12px;background:rgba(245,158,11,0.11);border:1px solid rgba(245,158,11,0.32);color:#fef3c7;font-size:12.5px;line-height:1.45;">
    <div style="display:flex;align-items:flex-start;gap:9px;min-width:0;flex:1 1 240px;">
        <i class="bi bi-shield-exclamation" aria-hidden="true" style="color:#fbbf24;font-size:15px;margin-top:1px;flex:none;"></i>
        <div>
            <strong style="color:#fde68a;font-weight:700;">Temporary Session Active</strong>
            <span style="margin-left:6px;color:#fef3c7;">This device is not registered under your account. Your access will end when you log out or your temporary session expires.</span>
        </div>
    </div>
    <div style="display:flex;align-items:center;gap:8px;flex:none;">
        <form action="{{ route('logout') }}" method="POST" style="margin:0;">
            @csrf
            <button type="submit"
                    style="min-height:40px;padding:5px 12px;border-radius:8px;border:1px solid rgba(251,191,36,0.38);background:rgba(251,191,36,0.14);color:#fde68a;font-size:12px;font-weight:700;cursor:pointer;">
                Log Out
            </button>
        </form>
    </div>
</div>
@endif
