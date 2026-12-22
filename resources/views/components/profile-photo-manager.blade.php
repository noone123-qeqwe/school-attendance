@props([
    'user' => Auth::user(),
    'size' => 120,
    'align' => 'left',
    'showMeta' => false,
    'avatarId' => 'mainProfileAvatar',
    'showOverlayTrigger' => true,
])

@php
    $user = $user ?: Auth::user();
    $fallbackAvatarUrl = $user
        ? $user->initials_avatar_data_uri
        : 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128"><rect width="128" height="128" fill="#4E1C28"/><text x="64" y="64" fill="#F3F0EC" font-family="sans-serif" font-size="48" font-weight="700" text-anchor="middle" dominant-baseline="central">US</text></svg>');
    $avatarUrl = $user ? $user->profile_photo_url_with_version : $fallbackAvatarUrl;
    $hasCustom = $user ? $user->has_custom_profile_image : false;
    $faceEnrollmentEnabled = $user && $user->role === 'student'
        && app(\App\Services\FeatureFlagService::class)->enabled('feature.face_verification');
@endphp

<div class="ppm-container d-flex flex-column {{ $align === 'center' ? 'align-items-center text-center' : 'align-items-start' }}" data-user-id="{{ $user->id ?? '' }}">
    <!-- Avatar Display Area -->
    <div class="ppm-avatar-dropzone position-relative"
         id="ppmDropzone"
         style="width: {{ $size }}px; height: {{ $size }}px;">
        
        <div class="ppm-avatar-ring">
            <img id="{{ $avatarId }}"
                 src="{{ $avatarUrl }}"
                 data-fallback-src="{{ $fallbackAvatarUrl }}"
                 alt="{{ $user->name ?? 'User' }}"
                 class="ppm-avatar-img user-avatar-img"
                 onerror="this.onerror=null; this.src=this.dataset.fallbackSrc; var ab=document.getElementById('ppmActionButtons'); if(ab) ab.style.setProperty('display','none','important');">
            
            @if($showOverlayTrigger)
            <!-- Desktop Hover Overlay (visual cue; click delegates via dropzone) -->
            <div class="ppm-avatar-hover-overlay" id="ppmHoverOverlay" aria-hidden="true">
                <i class="bi bi-camera-fill fs-3" aria-hidden="true" style="pointer-events: none;"></i>
                <span class="ppm-hover-text" style="pointer-events: none;">Change</span>
            </div>
            @endif

            <!-- Live Upload / Status Overlay -->
            <div class="ppm-status-overlay d-none" id="ppmStatusOverlay" aria-live="polite">
                <div class="ppm-status-spinner ppm-inline-spinner" role="status" id="ppmStatusSpinner">
                    <span class="visually-hidden">Loading...</span>
                </div>
                <i class="bi bi-check-circle-fill ppm-status-success-icon fs-2 d-none" id="ppmStatusSuccess" aria-hidden="true"></i>
                <i class="bi bi-exclamation-circle-fill ppm-status-error-icon fs-2 d-none" id="ppmStatusError" aria-hidden="true"></i>
                <span class="ppm-status-text mt-1" id="ppmStatusText">Updating...</span>
            </div>
        </div>

        @if($showOverlayTrigger)
        <!-- Functional Camera Action Badge (Native label trigger for file input: guaranteed to open picker on mobile/desktop without CSP or JS blockage) -->
        <label for="ppmFileInput" 
               class="ppm-badge-btn" 
               id="ppmCameraBadge" 
               aria-label="Change profile picture" 
               title="Change profile picture">
            <i class="bi bi-camera-fill" aria-hidden="true" style="pointer-events: none;"></i>
        </label>
        @endif
    </div>

    <!-- Hidden Native File Input (Accessible, zero-size, non-display-none for maximum browser compatibility) -->
    <input type="file" 
           id="ppmFileInput" 
           name="profile_image"
           style="position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); border: 0; opacity: 0;" 
           accept="image/jpeg,image/png,image/jpg,image/webp,image/gif">

    <!-- Optional Remove Action (Strictly displayed when a custom photo exists, no empty gap when absent) -->
    <div class="ppm-action-buttons {{ $align === 'center' ? 'text-center' : '' }}" 
         id="ppmActionButtons" 
         style="{{ $hasCustom ? 'margin-top: 8px;' : 'display: none !important;' }}">
        <button type="button" 
                class="btn ppm-btn-remove" 
                id="ppmRemoveBtn" 
                title="Remove photo and restore default initials avatar">
            <i class="bi bi-trash3 me-1" aria-hidden="true"></i> Remove Photo
        </button>
    </div>

    @if($showMeta && $user)
        <div class="ppm-meta mt-2">
            <div class="ppm-name fw-bold">{{ $user->name }}</div>
            <div class="ppm-sub small">{{ $user->student_number ?? $user->email }}</div>
        </div>
    @endif
</div>

<!-- ========================================== -->
<!-- PREVIEW & CONFIRMATION MODAL               -->
<!-- ========================================== -->
<div class="modal fade ppm-modal" id="ppmPreviewModal" tabindex="-1" aria-labelledby="ppmPreviewModalTitle" aria-hidden="true" role="dialog">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content ppm-modal-card">
            <div class="ppm-modal-head">
                <div class="ppm-modal-head-left">
                    <span class="ppm-modal-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M4 8V6a2 2 0 0 1 2-2h2"></path>
                            <path d="M16 4h2a2 2 0 0 1 2 2v2"></path>
                            <path d="M20 16v2a2 2 0 0 1-2 2h-2"></path>
                            <path d="M8 20H6a2 2 0 0 1-2-2v-2"></path>
                            <circle cx="12" cy="10" r="3"></circle>
                            <path d="M7.5 17.5a5 5 0 0 1 9 0"></path>
                        </svg>
                    </span>
                    <div class="ppm-modal-title-wrap">
                        <h5 class="ppm-modal-title" id="ppmPreviewModalTitle">Preview Profile Picture</h5>
                        <p class="ppm-modal-subtitle">Drag to reposition &bull; Pinch or slide to zoom</p>
                    </div>
                </div>
                <button type="button" class="ppm-modal-close" id="ppmClosePreviewBtn" data-bs-dismiss="modal" aria-label="Close">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>

            <div class="ppm-modal-body">
                <!-- Recessed Studio Stage -->
                <div class="ppm-crop-stage">
                    <div class="ppm-crop-container" id="ppmCropContainer">
                        <div class="ppm-crop-viewport" id="ppmCropViewport" tabindex="0" title="Drag to position photo" role="region" aria-label="Profile picture crop area">
                            <img id="ppmPreviewImg" src="{{ $avatarUrl }}" alt="Selected Photo Preview" class="ppm-crop-img" draggable="false">
                            <div class="ppm-crop-overlay-ring"></div>
                            <div class="ppm-crop-guideline ppm-crop-guide-h"></div>
                            <div class="ppm-crop-guideline ppm-crop-guide-v"></div>
                        </div>
                    </div>

                    <div class="ppm-stage-meta">
                        <span class="ppm-preview-file-info" id="ppmPreviewDetails">photo.jpg &bull; 1.2 MB</span>
                        <span class="ppm-zoom-readout" id="ppmZoomValue" aria-live="off">1.0&times;</span>
                    </div>
                </div>

                <!-- Unified Zoom & Reset Toolbar -->
                <div class="ppm-zoom-toolbar" role="group" aria-label="Zoom and crop controls">
                    <button type="button" class="ppm-zoom-btn" id="ppmZoomOutBtn" title="Zoom out" aria-label="Zoom out">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true">
                            <line x1="5" y1="12" x2="19" y2="12"></line>
                        </svg>
                    </button>
                    <div class="ppm-zoom-track-wrap">
                        <input type="range" class="ppm-zoom-range" id="ppmZoomSlider" min="1" max="4" step="0.01" value="1" aria-label="Zoom level">
                    </div>
                    <button type="button" class="ppm-zoom-btn" id="ppmZoomInBtn" title="Zoom in" aria-label="Zoom in">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true">
                            <line x1="12" y1="5" x2="12" y2="19"></line>
                            <line x1="5" y1="12" x2="19" y2="12"></line>
                        </svg>
                    </button>
                    <span class="ppm-zoom-divider" aria-hidden="true"></span>
                    <button type="button" class="ppm-zoom-btn ppm-reset-btn" id="ppmResetCropBtn" title="Reset position and zoom" aria-label="Reset crop">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M3 12a9 9 0 1 0 3-6.7L3 8"></path>
                            <path d="M3 3v5h5"></path>
                        </svg>
                        <span>Reset</span>
                    </button>
                </div>

                @if($faceEnrollmentEnabled)
                    <div class="ppm-notice" role="note">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="12" cy="12" r="10"></circle>
                            <line x1="12" y1="16" x2="12" y2="12"></line>
                            <line x1="12" y1="8" x2="12.01" y2="8"></line>
                        </svg>
                        <div><strong>Display avatar only:</strong> Classroom attendance face verification uses your separate encrypted scan in <strong>Settings &rarr; Biometrics</strong>.</div>
                    </div>
                @endif

                <div class="ppm-error-banner d-none" id="ppmPreviewError" role="alert"></div>
            </div>

            <div class="ppm-modal-foot">
                <button type="button" class="ppm-btn-secondary" data-bs-dismiss="modal" id="ppmCancelPreviewBtn">
                    Cancel
                </button>
                <button type="button" class="ppm-btn-confirm-save" id="ppmConfirmSaveBtn">
                    <span class="ppm-save-btn-content">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                            <polyline points="22 4 12 14.01 9 11.01"></polyline>
                        </svg>
                        <span>Confirm &amp; Save</span>
                    </span>
                    <span class="ppm-save-spinner ppm-inline-spinner d-none" role="status" aria-label="Saving"></span>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ========================================== -->
<!-- REMOVE CONFIRMATION MODAL                  -->
<!-- ========================================== -->
<div class="modal fade ppm-modal" id="ppmRemoveConfirmModal" tabindex="-1" aria-labelledby="ppmRemoveModalTitle" aria-hidden="true" role="dialog">
    <div class="modal-dialog modal-dialog-centered modal-sm ppm-modal-dialog-sm">
        <div class="modal-content ppm-modal-card ppm-modal-card--compact">
            <div class="ppm-remove-body">
                <div class="ppm-delete-icon-circle" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="3 6 5 6 21 6"></polyline>
                        <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path>
                        <path d="M10 11v6"></path>
                        <path d="M14 11v6"></path>
                        <path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path>
                    </svg>
                </div>
                <h5 class="ppm-remove-title" id="ppmRemoveModalTitle">Remove Profile Picture?</h5>
                <p class="ppm-remove-desc">Your photo will be removed and your default initials medallion will be restored.</p>
            </div>
            <div class="ppm-modal-foot ppm-modal-foot--equal">
                <button type="button" class="ppm-btn-secondary" data-bs-dismiss="modal" id="ppmCancelRemoveBtn">
                    Cancel
                </button>
                <button type="button" class="ppm-btn-danger-confirm" id="ppmConfirmRemoveBtn">
                    <span class="ppm-remove-btn-text">Remove</span>
                    <span class="ppm-remove-spinner ppm-inline-spinner d-none" role="status" aria-label="Removing"></span>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Floating Toast Notification -->
<div id="ppmToast" class="ppm-toast d-none" role="status" aria-live="polite">
    <i class="bi bi-check-circle-fill ppm-toast-icon me-2" aria-hidden="true"></i>
    <span id="ppmToastMessage">Profile picture updated</span>
</div>

@include('partials.biometric-reauth')
<script @cspNonce>
/**
 * Profile Photo Manager
 * Camera badge triggers device image picker, opens circular preview modal, allows confirm/cancel, and uploads with instant cache-busting
 */
(function() {
    const state = {
        isUploading: false,
        pendingFile: null,
        pendingDataUrl: null,
        originalSrc: null,
    };

    const routes = {
        upload: "{{ route('profile.image.update') }}",
        delete: "{{ route('profile.image.delete') }}",
        csrf: "{{ csrf_token() }}",
    };

    const targetAvatarId = "{{ $avatarId }}";

    // Cropper State & Geometry
    const cropper = {
        VIEWPORT_SIZE: 220,
        naturalWidth: 0,
        naturalHeight: 0,
        baseScale: 1,
        zoom: 1.0,
        minZoom: 1.0,
        maxZoom: 4.0,
        posX: 0,
        posY: 0,
        activePointers: new Map(),
        initialPinchDistance: null,
        initialPinchZoom: 1.0,
    };

    function getCsrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || routes.csrf;
    }

    function updateZoomReadout() {
        const readout = document.getElementById('ppmZoomValue');
        if (readout) {
            readout.textContent = cropper.zoom.toFixed(1) + '\u00d7';
        }
        const resetBtn = document.getElementById('ppmResetCropBtn');
        if (resetBtn) {
            const isModified = Math.abs(cropper.zoom - 1) > 0.01
                || Math.abs(cropper.posX) > 1
                || Math.abs(cropper.posY) > 1;
            resetBtn.classList.toggle('is-modified', isModified);
        }
    }

    function cropperSetZoom(newZoom) {
        const clampedZoom = Math.max(cropper.minZoom, Math.min(cropper.maxZoom, newZoom));
        cropper.zoom = clampedZoom;

        const slider = document.getElementById('ppmZoomSlider');
        if (slider && Math.abs(parseFloat(slider.value) - clampedZoom) > 0.005) {
            slider.value = clampedZoom.toFixed(2);
        }

        clampAndApplyTransform();
        updateZoomReadout();
    }

    function cropperReset() {
        cropper.zoom = 1.0;
        cropper.posX = 0;
        cropper.posY = 0;

        const slider = document.getElementById('ppmZoomSlider');
        if (slider) slider.value = '1';

        clampAndApplyTransform();
        updateZoomReadout();
    }

    function clampAndApplyTransform() {
        const previewImg = document.getElementById('ppmPreviewImg');
        if (!previewImg || !cropper.naturalWidth || !cropper.naturalHeight) return;

        const curW = cropper.naturalWidth * cropper.baseScale * cropper.zoom;
        const curH = cropper.naturalHeight * cropper.baseScale * cropper.zoom;

        // Ensure image fully covers the viewport without transparent edges:
        // leftEdge <= 0 => (V - curW)/2 + posX <= 0 => posX <= (curW - V)/2
        // rightEdge >= V => (V + curW)/2 + posX >= V => posX >= -(curW - V)/2
        const maxOffsetX = Math.max(0, (curW - cropper.VIEWPORT_SIZE) / 2);
        const maxOffsetY = Math.max(0, (curH - cropper.VIEWPORT_SIZE) / 2);

        cropper.posX = Math.max(-maxOffsetX, Math.min(maxOffsetX, cropper.posX));
        cropper.posY = Math.max(-maxOffsetY, Math.min(maxOffsetY, cropper.posY));

        previewImg.style.width = Math.round(curW) + 'px';
        previewImg.style.height = Math.round(curH) + 'px';
        previewImg.style.transform = 'translate(-50%, -50%) translate(' + Math.round(cropper.posX) + 'px, ' + Math.round(cropper.posY) + 'px)';
        updateZoomReadout();
    }

    function initCropper(dataUrl, callback) {
        const img = new Image();
        img.onload = function() {
            cropper.naturalWidth = img.naturalWidth || img.width;
            cropper.naturalHeight = img.naturalHeight || img.height;

            if (cropper.naturalWidth < 20 || cropper.naturalHeight < 20) {
                ppmShowToast('Selected image is too small.', 'error');
                return;
            }

            cropper.baseScale = Math.max(
                cropper.VIEWPORT_SIZE / cropper.naturalWidth,
                cropper.VIEWPORT_SIZE / cropper.naturalHeight
            );
            cropper.zoom = 1.0;
            cropper.posX = 0;
            cropper.posY = 0;
            cropper.activePointers.clear();
            cropper.initialPinchDistance = null;

            const slider = document.getElementById('ppmZoomSlider');
            if (slider) slider.value = '1';

            const previewImg = document.getElementById('ppmPreviewImg');
            if (previewImg) {
                previewImg.src = dataUrl;
            }

            clampAndApplyTransform();
            updateZoomReadout();

            if (typeof callback === 'function') callback();
        };
        img.onerror = function() {
            ppmShowToast('Unable to load photo preview. Please choose another image.', 'error');
        };
        img.src = dataUrl;
    }

    // Teleport modals to <body> to avoid clipping or stacking context traps
    function teleportModals() {
        ['ppmPreviewModal', 'ppmRemoveConfirmModal'].forEach(id => {
            const el = document.getElementById(id);
            if (el && el.parentElement !== document.body) {
                document.body.appendChild(el);
            }
        });
    }

    // Modal Display Helpers
    function showModal(id) {
        teleportModals();
        const el = document.getElementById(id);
        if (!el) return;
        el.style.display = 'flex';
        el.classList.add('show');
        el.removeAttribute('aria-hidden');
        el.setAttribute('aria-modal', 'true');
        document.body.classList.add('modal-open');
    }

    function hideModal(id) {
        const el = document.getElementById(id);
        if (!el) return;
        el.style.display = 'none';
        el.classList.remove('show');
        el.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('modal-open');
    }

    function formatBytes(bytes) {
        if (!bytes || bytes === 0) return '0 B';
        const k = 1024;
        const sizes = ['B', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
    }

    // Trigger device picker synchronously from camera badge or avatar
    window.ppmTriggerPicker = function(e) {
        if (state.isUploading) return;
        const input = document.getElementById('ppmFileInput');
        if (!input) return;

        // If triggered directly by label click, browser natively opens file picker; just reset value
        if (e && e.target && (e.target.id === 'ppmCameraBadge' || e.target.closest('#ppmCameraBadge') || e.target.id === 'ppmHoverOverlay' || e.target.closest('#ppmHoverOverlay'))) {
            input.value = '';
            return;
        }

        if (e) {
            e.preventDefault();
            e.stopPropagation();
        }
        input.value = '';
        input.click();
    };

    // Clicking avatar ring forwards to camera picker
    window.ppmDropzoneClick = function(e) {
        if (e.target.closest('#ppmCameraBadge') || e.target.closest('#ppmHoverOverlay')) {
            return;
        }
        window.ppmTriggerPicker(e);
    };

    // Handle file selection from camera or file dialog
    window.ppmHandleFileSelect = function(input) {
        if (!input || !input.files || !input.files[0]) {
            return;
        }
        const file = input.files[0];

        // 1. Validate File Type (flexible for mobile camera captures)
        const supportedImageType = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'].includes((file.type || '').toLowerCase());
        const supportedImageName = /\.(jpe?g|png|webp|gif)$/i.test(file.name || '');
        const isImage = supportedImageType || supportedImageName;
        if (!isImage) {
            ppmShowToast('Please select a JPG, PNG, WEBP, or GIF image.', 'error');
            return;
        }

        // 2. Validate Raw File Size (max 15MB before client-side optimization)
        if (file.size > 15 * 1024 * 1024) {
            ppmShowToast('Image is too large. Please select a photo under 15 MB.', 'error');
            return;
        }

        state.pendingFile = file;

        // 3. Read image, initialize cropper geometry, and show PREVIEW & CONFIRMATION MODAL
        const reader = new FileReader();
        reader.onload = function(e) {
            state.pendingDataUrl = e.target.result;

            initCropper(state.pendingDataUrl, function() {
                const detailsEl = document.getElementById('ppmPreviewDetails');
                if (detailsEl) {
                    detailsEl.textContent = (file.name || 'Photo') + ' • ' + formatBytes(file.size);
                }

                const errEl = document.getElementById('ppmPreviewError');
                if (errEl) errEl.classList.add('d-none');

                // Reset confirm button state
                const saveBtn = document.getElementById('ppmConfirmSaveBtn');
                const cancelBtn = document.getElementById('ppmCancelPreviewBtn');
                if (saveBtn) {
                    saveBtn.removeAttribute('disabled');
                    saveBtn.querySelector('.ppm-save-btn-content')?.classList.remove('d-none');
                    saveBtn.querySelector('.ppm-save-spinner')?.classList.add('d-none');
                }
                if (cancelBtn) cancelBtn.removeAttribute('disabled');

                // Display preview modal
                showModal('ppmPreviewModal');
            });
        };
        reader.onerror = function() {
            ppmShowToast('Unable to read the selected photo. Please try another.', 'error');
        };
        reader.readAsDataURL(file);
    };

    // Cancel preview and discard selection
    window.ppmCancelPreview = function() {
        hideModal('ppmPreviewModal');
        state.pendingFile = null;
        state.pendingDataUrl = null;
        cropper.activePointers.clear();
        cropper.initialPinchDistance = null;
        const fi = document.getElementById('ppmFileInput');
        if (fi) fi.value = '';
    };

    // User confirmed photo in preview modal: execute optimization & upload
    window.ppmExecuteSave = function() {
        if (!state.pendingFile || !state.pendingDataUrl || state.isUploading) return;

        const saveBtn = document.getElementById('ppmConfirmSaveBtn');
        const cancelBtn = document.getElementById('ppmCancelPreviewBtn');
        if (saveBtn) {
            saveBtn.setAttribute('disabled', 'true');
            saveBtn.querySelector('.ppm-save-btn-content')?.classList.add('d-none');
            saveBtn.querySelector('.ppm-save-spinner')?.classList.remove('d-none');
        }
        if (cancelBtn) cancelBtn.setAttribute('disabled', 'true');

        setLoadingState(true, 'Saving photo...');

        // Optimize into 1:1 square JPEG canvas matching user's selected position & zoom
        prepareSquareBlob(state.pendingDataUrl, state.pendingFile, function(uploadBlob) {
            executeUpload(uploadBlob);
        });
    };

    // Precise canvas extraction matching the user's interactive position and zoom
    function prepareSquareBlob(dataUrl, originalFile, callback) {
        const img = new Image();
        img.onload = function() {
            try {
                const natW = img.naturalWidth || img.width;
                const natH = img.naturalHeight || img.height;

                if (natW < 20 || natH < 20) {
                    throw new Error('Image dimensions too small.');
                }

                const baseScale = Math.max(cropper.VIEWPORT_SIZE / natW, cropper.VIEWPORT_SIZE / natH);
                const curW = natW * baseScale * cropper.zoom;
                const curH = natH * baseScale * cropper.zoom;

                const dispImgLeft = (cropper.VIEWPORT_SIZE - curW) / 2 + cropper.posX;
                const dispImgTop = (cropper.VIEWPORT_SIZE - curH) / 2 + cropper.posY;

                const scaleOnScreen = curW / natW;

                let srcCropX = (0 - dispImgLeft) / scaleOnScreen;
                let srcCropY = (0 - dispImgTop) / scaleOnScreen;
                let srcCropW = cropper.VIEWPORT_SIZE / scaleOnScreen;
                let srcCropH = cropper.VIEWPORT_SIZE / scaleOnScreen;

                // Clamp to natural image bounds
                srcCropX = Math.max(0, Math.min(natW - srcCropW, srcCropX));
                srcCropY = Math.max(0, Math.min(natH - srcCropH, srcCropY));
                srcCropW = Math.min(natW, srcCropW);
                srcCropH = Math.min(natH, srcCropH);

                const maxDim = 800;
                const targetDim = Math.max(100, Math.min(Math.round(srcCropW), maxDim));

                const canvas = document.createElement('canvas');
                canvas.width = targetDim;
                canvas.height = targetDim;
                const ctx = canvas.getContext('2d');
                ctx.imageSmoothingEnabled = true;
                ctx.imageSmoothingQuality = 'high';
                ctx.drawImage(img, srcCropX, srcCropY, srcCropW, srcCropH, 0, 0, targetDim, targetDim);

                canvas.toBlob(function(blob) {
                    if (blob && blob.size > 0) {
                        callback(blob);
                    } else {
                        callback(originalFile);
                    }
                }, 'image/jpeg', 0.92);
            } catch (err) {
                console.warn('Square optimization fallback:', err);
                callback(originalFile);
            }
        };
        img.onerror = function() {
            callback(originalFile);
        };
        img.src = dataUrl;
    }

    // Execute AJAX upload
    function executeUpload(blob) {
        const csrfToken = getCsrfToken();
        const formData = new FormData();
        formData.append('profile_image', blob, 'profile.jpg');
        formData.append('_token', csrfToken);

        fetch(routes.upload, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: formData
        })
        .then(async response => {
            const data = await response.json().catch(() => null);
            if (response.ok && data && data.success) {
                handleUploadSuccess(data);
            } else {
                const msg = (data && (data.message || (data.errors ? Object.values(data.errors).flat().join(' ') : null))) || 'Unable to update profile photo.';
                handleUploadError(msg);
            }
        })
        .catch(err => {
            handleUploadError('Network error while saving profile photo. Please try again.');
        });
    }

    // Upload Success State
    function handleUploadSuccess(data) {
        setLoadingState(false);
        hideModal('ppmPreviewModal');

        const saveBtn = document.getElementById('ppmConfirmSaveBtn');
        const cancelBtn = document.getElementById('ppmCancelPreviewBtn');
        if (saveBtn) {
            saveBtn.removeAttribute('disabled');
            saveBtn.querySelector('.ppm-save-btn-content')?.classList.remove('d-none');
            saveBtn.querySelector('.ppm-save-spinner')?.classList.add('d-none');
        }
        if (cancelBtn) cancelBtn.removeAttribute('disabled');

        state.pendingFile = null;
        state.pendingDataUrl = null;

        const fi = document.getElementById('ppmFileInput');
        if (fi) fi.value = '';

        showSuccessState(data.message || 'Profile picture updated successfully!');

        const freshUrl = data.versioned_url || data.image_url;
        ppmApplyNewAvatar(freshUrl, true);
    }

    // Upload Error State
    function handleUploadError(errMsg) {
        setLoadingState(false);

        const saveBtn = document.getElementById('ppmConfirmSaveBtn');
        const cancelBtn = document.getElementById('ppmCancelPreviewBtn');
        if (saveBtn) {
            saveBtn.removeAttribute('disabled');
            saveBtn.querySelector('.ppm-save-btn-content')?.classList.remove('d-none');
            saveBtn.querySelector('.ppm-save-spinner')?.classList.add('d-none');
        }
        if (cancelBtn) cancelBtn.removeAttribute('disabled');

        const errEl = document.getElementById('ppmPreviewError');
        if (errEl) {
            errEl.textContent = errMsg;
            errEl.classList.remove('d-none');
        }

        showErrorState(errMsg);
    }

    // Loading overlay toggle
    function setLoadingState(isLoading, text) {
        state.isUploading = isLoading;
        const overlay = document.getElementById('ppmStatusOverlay');
        const spinner = document.getElementById('ppmStatusSpinner');
        const successIcon = document.getElementById('ppmStatusSuccess');
        const errorIcon = document.getElementById('ppmStatusError');
        const statusText = document.getElementById('ppmStatusText');
        const badge = document.getElementById('ppmCameraBadge');

        if (badge) {
            badge.style.pointerEvents = isLoading ? 'none' : 'auto';
            badge.style.opacity = isLoading ? '0.5' : '';
        }

        if (!overlay) return;

        if (isLoading) {
            overlay.classList.remove('d-none');
            if (spinner) spinner.classList.remove('d-none');
            if (successIcon) successIcon.classList.add('d-none');
            if (errorIcon) errorIcon.classList.add('d-none');
            if (statusText) statusText.textContent = text || 'Updating...';
        } else {
            if (spinner) spinner.classList.add('d-none');
        }
    }

    function showSuccessState(msg) {
        const overlay = document.getElementById('ppmStatusOverlay');
        const spinner = document.getElementById('ppmStatusSpinner');
        const successIcon = document.getElementById('ppmStatusSuccess');
        const statusText = document.getElementById('ppmStatusText');

        if (overlay) {
            overlay.classList.remove('d-none');
            if (spinner) spinner.classList.add('d-none');
            if (successIcon) successIcon.classList.remove('d-none');
            if (statusText) statusText.textContent = 'Saved!';
        }

        ppmShowToast(msg, 'success');

        setTimeout(() => {
            if (overlay) overlay.classList.add('d-none');
            if (successIcon) successIcon.classList.add('d-none');
        }, 1200);
    }

    function showErrorState(msg) {
        const overlay = document.getElementById('ppmStatusOverlay');
        const spinner = document.getElementById('ppmStatusSpinner');
        const errorIcon = document.getElementById('ppmStatusError');
        const statusText = document.getElementById('ppmStatusText');

        if (overlay) {
            overlay.classList.remove('d-none');
            if (spinner) spinner.classList.add('d-none');
            if (errorIcon) errorIcon.classList.remove('d-none');
            if (statusText) statusText.textContent = 'Failed';
        }

        ppmShowToast(msg, 'error');

        setTimeout(() => {
            if (overlay) overlay.classList.add('d-none');
            if (errorIcon) errorIcon.classList.add('d-none');
        }, 2200);
    }

    // Remove Profile Picture Flow
    window.ppmPromptRemove = function() {
        showModal('ppmRemoveConfirmModal');
    };

    window.ppmCloseRemoveModal = function() {
        hideModal('ppmRemoveConfirmModal');
    };

    window.ppmExecuteRemove = async function() {
        const authorization = await window.requestBiometricAuthorization('remove your profile picture and any face enrollment', 'profile.image.delete');
        if (!authorization) return;
        const csrfToken = getCsrfToken();
        const btn = document.getElementById('ppmConfirmRemoveBtn');
        const cancelBtn = document.getElementById('ppmCancelRemoveBtn');
        if (btn) {
            btn.disabled = true;
            btn.querySelector('.ppm-remove-btn-text')?.classList.add('d-none');
            btn.querySelector('.ppm-remove-spinner')?.classList.remove('d-none');
        }
        if (cancelBtn) cancelBtn.disabled = true;

        fetch(routes.delete, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken,
                'X-Biometric-Authorization': authorization,
                'X-HTTP-Method-Override': 'DELETE',
            },
            body: JSON.stringify({ _token: csrfToken, _method: 'DELETE' })
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                ppmApplyNewAvatar(data.versioned_url || data.image_url, false);
                ppmShowToast('Profile picture removed successfully.', 'success');
                ppmCloseRemoveModal();
                window.revokeBiometricAuthorization?.('profile.image.delete');
            } else {
                if (['REAUTHENTICATION_REQUIRED', 'REAUTHORIZATION_EXPIRED', 'REAUTHORIZATION_REVOKED'].includes(data.code)) {
                    window.invalidateBiometricAuthorization?.('profile.image.delete', authorization);
                }
                ppmShowToast(data.message || 'Unable to remove profile picture.', 'error');
            }
        })
        .catch(() => {
            ppmShowToast('Unable to remove profile picture. Please try again.', 'error');
        })
        .finally(() => {
            if (btn) {
                btn.disabled = false;
                btn.querySelector('.ppm-remove-btn-text')?.classList.remove('d-none');
                btn.querySelector('.ppm-remove-spinner')?.classList.add('d-none');
            }
            if (cancelBtn) cancelBtn.disabled = false;
        });
    };

    // Update all avatar images across the application UI immediately
    function ppmApplyNewAvatar(url, hasCustom) {
        if (!url) return;
        const isDataUri = String(url).startsWith('data:');
        const finalUrl = isDataUri ? url : (url + (url.includes('?') ? '&' : '?') + 't=' + Date.now());

        const selectors = [
            '.ppm-avatar-img',
            '.user-avatar-img',
            '.header-profile-img',
            '.header-user-avatar',
            '.top-nav-avatar',
            '.mobile-user-avatar',
            '#studentAvatarDisplay',
            '#teacherAvatarDisplay',
            '#adminAvatarDisplay',
            '#settingsAvatarDisplay',
            '#profilePreview',
            '#' + targetAvatarId
        ];

        document.querySelectorAll(selectors.join(', ')).forEach(img => {
            if (!img.closest('[data-avatar-slot]')) {
                img.src = finalUrl;
            }
        });

        // Sync topbar, mobile account modal, and sidebar avatar slots cleanly without broken <img> tags.
        document.querySelectorAll('[data-avatar-slot]').forEach(slot => {
            if (hasCustom && !isDataUri) {
                let img = slot.querySelector('img');
                if (!img) {
                    slot.textContent = '';
                    img = document.createElement('img');
                    img.className = 'user-avatar-img';
                    img.alt = slot.getAttribute('data-initials') || 'User';
                    slot.appendChild(img);
                }
                img.src = finalUrl;
            } else {
                slot.textContent = slot.getAttribute('data-initials') || 'US';
            }
        });

        // Toggle Remove button visibility
        const actionWrap = document.getElementById('ppmActionButtons');
        const removeBtn = document.getElementById('ppmRemoveBtn');
        if (actionWrap) {
            if (hasCustom) {
                actionWrap.removeAttribute('style');
                actionWrap.style.marginTop = '8px';
            } else {
                actionWrap.style.setProperty('display', 'none', 'important');
            }
        }
        if (removeBtn) {
            if (hasCustom) {
                removeBtn.removeAttribute('style');
                removeBtn.style.display = 'inline-flex';
            } else {
                removeBtn.style.setProperty('display', 'none', 'important');
            }
        }
    }

    // Toast Notification helper
    let toastTimeout;
    window.ppmShowToast = function(message, type) {
        const toast = document.getElementById('ppmToast');
        const text = document.getElementById('ppmToastMessage');
        const icon = toast ? toast.querySelector('.ppm-toast-icon') : null;
        if (!toast || !text) return;

        const isError = type === 'error';
        text.textContent = message;
        toast.classList.toggle('is-error', isError);
        toast.classList.toggle('is-success', !isError);
        if (icon) {
            icon.className = 'ppm-toast-icon me-2 ' + (isError ? 'bi bi-exclamation-circle-fill' : 'bi bi-check-circle-fill');
        }

        toast.classList.remove('d-none');
        clearTimeout(toastTimeout);
        toastTimeout = setTimeout(() => {
            toast.classList.add('d-none');
        }, 3500);
    };

    // Bind explicit event listeners once (avoids double-firing with inline handlers)
    function bindEventListeners() {
        const container = document.querySelector('.ppm-container');
        if (container?.dataset.ppmBound === 'true') return;
        if (container) container.dataset.ppmBound = 'true';

        const fileInput = document.getElementById('ppmFileInput');
        if (fileInput) {
            fileInput.addEventListener('change', function() {
                ppmHandleFileSelect(this);
            });
        }

        const cameraBadge = document.getElementById('ppmCameraBadge');
        if (cameraBadge) {
            cameraBadge.addEventListener('click', function() {
                if (fileInput) fileInput.value = '';
            });
            cameraBadge.addEventListener('keydown', function(e) {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    if (fileInput) {
                        fileInput.value = '';
                        fileInput.click();
                    }
                }
            });
        }

        const dropzone = document.getElementById('ppmDropzone');
        if (dropzone) {
            dropzone.addEventListener('click', function(e) {
                if (e.target.closest('#ppmCameraBadge')) {
                    return;
                }
                if (fileInput) {
                    fileInput.value = '';
                    fileInput.click();
                }
            });
            dropzone.addEventListener('keydown', function(e) {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    if (fileInput) {
                        fileInput.value = '';
                        fileInput.click();
                    }
                }
            });
        }

        const confirmSaveBtn = document.getElementById('ppmConfirmSaveBtn');
        if (confirmSaveBtn) {
            confirmSaveBtn.addEventListener('click', ppmExecuteSave);
        }

        const cancelPreviewBtn = document.getElementById('ppmCancelPreviewBtn');
        if (cancelPreviewBtn) {
            cancelPreviewBtn.addEventListener('click', ppmCancelPreview);
        }

        document.querySelectorAll('#ppmClosePreviewBtn, #ppmPreviewModal .ppm-modal-close, #ppmPreviewModal .btn-close').forEach(btn => {
            btn.addEventListener('click', ppmCancelPreview);
        });

        const removeBtn = document.getElementById('ppmRemoveBtn');
        if (removeBtn) {
            removeBtn.addEventListener('click', ppmPromptRemove);
        }

        const confirmRemoveBtn = document.getElementById('ppmConfirmRemoveBtn');
        if (confirmRemoveBtn) {
            confirmRemoveBtn.addEventListener('click', ppmExecuteRemove);
        }

        const cancelRemoveBtn = document.getElementById('ppmCancelRemoveBtn');
        if (cancelRemoveBtn) {
            cancelRemoveBtn.addEventListener('click', ppmCloseRemoveModal);
        }

        // Safe backdrop dismissal: only close if both pointerdown and click landed directly on the backdrop.
        [
            ['ppmPreviewModal', () => !state.isUploading && ppmCancelPreview()],
            ['ppmRemoveConfirmModal', () => ppmCloseRemoveModal()],
        ].forEach(([modalId, onClose]) => {
            const modalEl = document.getElementById(modalId);
            if (!modalEl) return;
            let pointerDownOnBackdrop = false;
            modalEl.addEventListener('pointerdown', (e) => {
                pointerDownOnBackdrop = (e.target === modalEl);
            });
            modalEl.addEventListener('click', (e) => {
                if (pointerDownOnBackdrop && e.target === modalEl) {
                    onClose();
                }
                pointerDownOnBackdrop = false;
            });
        });
    }

    // Attach all interactive cropper handlers (drag, pinch, wheel, keyboard, buttons, slider)
    function attachCropperEventListeners() {
        const viewport = document.getElementById('ppmCropViewport');
        if (!viewport) return;

        function onPointerDown(e) {
            e.preventDefault();
            try {
                viewport.setPointerCapture(e.pointerId);
            } catch (err) {}

            cropper.activePointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
            viewport.classList.add('is-dragging');

            if (cropper.activePointers.size === 2) {
                const pts = Array.from(cropper.activePointers.values());
                cropper.initialPinchDistance = Math.hypot(pts[0].x - pts[1].x, pts[0].y - pts[1].y);
                cropper.initialPinchZoom = cropper.zoom;
            }
        }

        function onPointerMove(e) {
            if (!cropper.activePointers.has(e.pointerId)) return;
            e.preventDefault();

            if (cropper.activePointers.size === 1) {
                const prev = cropper.activePointers.get(e.pointerId);
                const dx = e.clientX - prev.x;
                const dy = e.clientY - prev.y;
                cropper.activePointers.set(e.pointerId, { x: e.clientX, y: e.clientY });

                cropper.posX += dx;
                cropper.posY += dy;
                clampAndApplyTransform();
            } else if (cropper.activePointers.size === 2) {
                cropper.activePointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
                const pts = Array.from(cropper.activePointers.values());
                const curDist = Math.hypot(pts[0].x - pts[1].x, pts[0].y - pts[1].y);

                if (cropper.initialPinchDistance && cropper.initialPinchDistance > 0) {
                    const ratio = curDist / cropper.initialPinchDistance;
                    cropperSetZoom(cropper.initialPinchZoom * ratio);
                }
            }
        }

        function onPointerUp(e) {
            try {
                if (viewport.hasPointerCapture(e.pointerId)) {
                    viewport.releasePointerCapture(e.pointerId);
                }
            } catch (err) {}

            cropper.activePointers.delete(e.pointerId);

            if (cropper.activePointers.size < 2) {
                cropper.initialPinchDistance = null;
            }
            if (cropper.activePointers.size === 0) {
                viewport.classList.remove('is-dragging');
            }
        }

        viewport.addEventListener('pointerdown', onPointerDown);
        viewport.addEventListener('pointermove', onPointerMove);
        viewport.addEventListener('pointerup', onPointerUp);
        viewport.addEventListener('pointercancel', onPointerUp);

        // Native touch event cancellation to prevent page scrolling/gestures
        viewport.addEventListener('touchstart', function(e) { e.preventDefault(); }, { passive: false });
        viewport.addEventListener('touchmove', function(e) { e.preventDefault(); }, { passive: false });

        // Wheel zoom (mouse wheel and touchpad pinch/scroll)
        viewport.addEventListener('wheel', function(e) {
            e.preventDefault();
            const delta = -Math.sign(e.deltaY) * 0.15;
            cropperSetZoom(cropper.zoom + delta);
        }, { passive: false });

        // Keyboard arrow nudging and +/- zooming for accessibility
        viewport.addEventListener('keydown', function(e) {
            let handled = true;
            const step = 10;
            if (e.key === 'ArrowLeft') {
                cropper.posX += step;
            } else if (e.key === 'ArrowRight') {
                cropper.posX -= step;
            } else if (e.key === 'ArrowUp') {
                cropper.posY += step;
            } else if (e.key === 'ArrowDown') {
                cropper.posY -= step;
            } else if (e.key === '+' || e.key === '=') {
                cropperSetZoom(cropper.zoom + 0.15);
            } else if (e.key === '-' || e.key === '_') {
                cropperSetZoom(cropper.zoom - 0.15);
            } else {
                handled = false;
            }
            if (handled) {
                e.preventDefault();
                clampAndApplyTransform();
            }
        });

        // Zoom range slider
        const slider = document.getElementById('ppmZoomSlider');
        if (slider) {
            slider.addEventListener('input', function() {
                cropperSetZoom(parseFloat(this.value));
            });
        }

        // Zoom Out Button
        const zoomOutBtn = document.getElementById('ppmZoomOutBtn');
        if (zoomOutBtn) {
            zoomOutBtn.addEventListener('click', function(e) {
                e.preventDefault();
                cropperSetZoom(cropper.zoom - 0.25);
            });
        }

        // Zoom In Button
        const zoomInBtn = document.getElementById('ppmZoomInBtn');
        if (zoomInBtn) {
            zoomInBtn.addEventListener('click', function(e) {
                e.preventDefault();
                cropperSetZoom(cropper.zoom + 0.25);
            });
        }

        // Reset Crop Button
        const resetBtn = document.getElementById('ppmResetCropBtn');
        if (resetBtn) {
            resetBtn.addEventListener('click', function(e) {
                e.preventDefault();
                cropperReset();
            });
        }
    }

    function initDragAndDrop() {
        const dropzone = document.getElementById('ppmDropzone');
        if (!dropzone) return;

        ['dragenter', 'dragover'].forEach(evt => {
            dropzone.addEventListener(evt, (e) => {
                e.preventDefault();
                e.stopPropagation();
                if (!state.isUploading) dropzone.classList.add('ppm-dragover');
            });
        });

        ['dragleave', 'drop'].forEach(evt => {
            dropzone.addEventListener(evt, (e) => {
                e.preventDefault();
                e.stopPropagation();
                dropzone.classList.remove('ppm-dragover');
            });
        });

        dropzone.addEventListener('drop', (e) => {
            if (state.isUploading) return;
            if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0]) {
                const fakeInput = { files: e.dataTransfer.files };
                ppmHandleFileSelect(fakeInput);
            }
        });
    }

    function initModalKeyboardTrap() {
        document.addEventListener('keydown', function(e) {
            const openModal = document.querySelector('#ppmPreviewModal.show, #ppmRemoveConfirmModal.show');
            if (!openModal) return;

            if (e.key === 'Escape') {
                e.preventDefault();
                if (openModal.id === 'ppmPreviewModal' && typeof window.ppmCancelPreview === 'function') {
                    window.ppmCancelPreview();
                } else if (openModal.id === 'ppmRemoveConfirmModal' && typeof window.ppmCloseRemoveModal === 'function') {
                    window.ppmCloseRemoveModal();
                }
                return;
            }

            if (e.key === 'Tab') {
                const focusables = Array.from(
                    openModal.querySelectorAll('button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])')
                ).filter(el => el.offsetParent !== null);
                if (!focusables.length) return;
                const first = focusables[0];
                const last = focusables[focusables.length - 1];
                if (e.shiftKey && document.activeElement === first) {
                    e.preventDefault();
                    last.focus();
                } else if (!e.shiftKey && document.activeElement === last) {
                    e.preventDefault();
                    first.focus();
                }
            }
        });
    }

    function init() {
        teleportModals();
        bindEventListeners();
        attachCropperEventListeners();
        initDragAndDrop();
        initModalKeyboardTrap();
    }

    // Initialize on DOM ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
</script>
