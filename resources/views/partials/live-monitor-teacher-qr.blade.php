<div class="lam-qr-dock-card">
    <div class="lam-qr-dock-head">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <h2 class="lam-qr-dock-title">
                <i class="bi bi-qr-code-scan" style="color: var(--tf-rose, #D8BEC4);" aria-hidden="true"></i>
                <span>Live Attendance QR</span>
            </h2>
        </div>
        <button type="button" class="lam-qr-dock-close" data-lam-qr-close aria-label="Hide QR panel" title="Hide QR panel">
            <i class="bi bi-x-lg" aria-hidden="true"></i>
        </button>
    </div>

    <div class="lam-qr-modal-body">
        <div class="lam-qr-modal-frame">
            <div id="activeQrCanvas" style="display: flex; align-items: center; justify-content: center; min-width: 196px; min-height: 196px;"></div>
        </div>

        <p class="mb-0" style="color: var(--tf-text-secondary, #C6BABC); font-size: 0.75rem; line-height: 1.4;">
            Students scan this rotating QR to check in live
        </p>

        {{-- 6-Digit Attendance Code Box --}}
        <div id="attendanceCodeSection" class="lam-qr-modal-pin" style="display: none;">
            <div class="lam-qr-modal-pin-label">
                <i class="bi bi-key-fill me-1" aria-hidden="true"></i> Class Attendance Code
            </div>
            <div class="lam-qr-modal-pin-row">
                <div id="displaySessionCode" class="lam-qr-modal-pin-code lam-mono">------</div>
                <button type="button" id="copyCodeBtn" class="lam-btn" style="min-height: 30px; padding: 4px 10px; font-size: 0.75rem;" title="Copy 6-digit attendance code">
                    <i class="bi bi-copy" aria-hidden="true"></i>
                    <span>Copy</span>
                </button>
            </div>
        </div>

        {{-- 15s Rotating Refresh Countdown --}}
        <div id="qrRefreshCountdown" class="lam-qr-modal-countdown" style="display: none;">
            <div class="d-flex align-items-center justify-content-between w-100" style="font-size: 0.75rem; color: var(--tf-text-muted, #A89A9C);">
                <span>Next QR rotation</span>
                <strong class="lam-qr-modal-countdown-val lam-mono" id="refreshCountdownText">15s</strong>
            </div>
            <div class="lam-qr-modal-bar-track">
                <div id="qrProgressIndicator" class="lam-qr-modal-bar-fill"></div>
            </div>
        </div>

        {{-- Compact QR Controls --}}
        <div class="lam-qr-modal-actions">
            <button type="button" id="copyLinkBtn" class="lam-btn">
                <i class="bi bi-link-45deg" aria-hidden="true"></i> Copy Link
            </button>
            <button type="button" id="refreshBtn" class="lam-btn">
                <i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Refresh
            </button>
            <button type="button" id="emergencyQrBtn" class="lam-btn">
                <i class="bi bi-shield-check" aria-hidden="true"></i> Emergency
            </button>
            <button type="button" id="openProjectorFromQrBtn" class="lam-btn">
                <i class="bi bi-display" aria-hidden="true"></i> Projector
            </button>
        </div>
    </div>
</div>
