(function () {
    'use strict';

    const STAGE_ORDER = [
        'init_camera',
        'detect_face',
        'check_quality',
        'capture_live',
        'verify_liveness',
        'compare_face',
        'save_enrollment',
    ];

    async function blobToDataUrl(blob) {
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(String(reader.result || ''));
            reader.onerror = () => reject(new Error('Could not read the captured face sample.'));
            reader.readAsDataURL(blob);
        });
    }

    async function sha256Blob(blob) {
        if (!window.crypto?.subtle) return null;
        const buf = await blob.arrayBuffer();
        const digest = await window.crypto.subtle.digest('SHA-256', buf);
        return Array.from(new Uint8Array(digest)).map(b => b.toString(16).padStart(2, '0')).join('');
    }

    function initialize() {
        const root = document.getElementById('cameraFaceEnrollment');
        const start = document.getElementById('cameraFaceStartBtn');
        if (!root || !start) return;
        const startMarkup = start.innerHTML;

        const video = document.getElementById('cameraFaceVideo');
        const canvas = document.getElementById('cameraFaceCanvas');
        const wrap = document.getElementById('cameraFacePreviewWrap');
        const livenessHost = document.getElementById('cameraFaceLivenessHost');
        const stage = document.getElementById('cameraFaceStage');
        const save = document.getElementById('cameraFaceSaveBtn');
        const retake = document.getElementById('cameraFaceRetakeBtn');
        const retryLiveness = document.getElementById('cameraFaceRetryLivenessBtn');
        const startOver = document.getElementById('cameraFaceStartOverBtn');
        const cancel = document.getElementById('cameraFaceCancelBtn');
        const captureCanvas = document.createElement('canvas');
        const status = document.getElementById('cameraFaceStatus');
        const instruction = document.getElementById('cameraFacePoseInstruction');
        const guide = document.getElementById('cameraFaceGuide');
        const guideLabel = guide?.querySelector('span');
        const done = document.getElementById('cameraFaceDone');
        const password = document.getElementById('cameraFacePassword');
        const passwordGroup = document.getElementById('cameraFacePasswordGroup');
        const consentCheckbox = document.getElementById('cameraFaceConsentCheckbox');
        const cameraState = document.getElementById('cameraState');
        const heading = document.getElementById('faceHeading');
        const originalHeading = heading.textContent;
        const stagesEl = document.getElementById('cameraFaceStages');
        const errorBox = document.getElementById('cameraFaceErrorBox');
        const errorTitle = document.getElementById('cameraFaceErrorTitle');
        const errorText = document.getElementById('cameraFaceErrorText');
        const errorCodeEl = document.getElementById('cameraFaceErrorCode');
        const slowBanner = document.getElementById('cameraFaceSlowBanner');

        const statusBadge = document.getElementById('faceEnrollmentStatusBadge');
        const dateLabel = document.getElementById('faceEnrollmentDateLabel');
        const dateValue = document.getElementById('faceEnrollmentDateValue');
        const photoFrame = document.querySelector('[data-face-photo-frame]');

        const lighting = window.CameraLighting?.mount(document.getElementById('cameraFaceLight'));
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const baseHeaders = {
            'Accept': 'application/json',
            'X-CSRF-TOKEN': csrfToken,
        };

        let managedCamera = null;
        let attempt = null;
        let activeSession = null;
        let timer = null;
        let slowTimer = null;
        let verificationTimedOut = false;
        let faceAuthorization = null;
        let reviewedSamples = [];
        let sampleHashes = [];
        let guidancePair = null;

        function setStageState(stageKey, state) {
            if (!stagesEl) return;
            const item = stagesEl.querySelector(`[data-stage="${stageKey}"]`);
            if (item) item.dataset.state = state;
        }

        // Strict sequential checklist transition: guarantees at most ONE stage is active at any time.
        function activateStage(targetKey) {
            if (!stagesEl) return;
            const targetIdx = STAGE_ORDER.indexOf(targetKey);
            if (targetIdx === -1) return;
            STAGE_ORDER.forEach((key, idx) => {
                if (idx < targetIdx) setStageState(key, 'done');
                else if (idx === targetIdx) setStageState(key, 'active');
                else setStageState(key, 'pending');
            });
        }

        function failStage(targetKey) {
            if (!stagesEl) return;
            const targetIdx = STAGE_ORDER.indexOf(targetKey);
            if (targetIdx === -1) return;
            STAGE_ORDER.forEach((key, idx) => {
                if (idx < targetIdx) setStageState(key, 'done');
                else if (idx === targetIdx) setStageState(key, 'failed');
                else setStageState(key, 'pending');
            });
        }

        function completeAllStages() {
            if (!stagesEl) return;
            STAGE_ORDER.forEach(key => setStageState(key, 'done'));
        }

        function resetStages(visible = false) {
            if (!stagesEl) return;
            stagesEl.hidden = !visible;
            STAGE_ORDER.forEach(key => setStageState(key, 'pending'));
        }

        function resetGuideVisual(labelText = 'Position your face') {
            if (guideLabel) guideLabel.textContent = labelText;
            if (guide) {
                guide.dataset.state = 'invalid';
                guide.style.setProperty('--face-stability-progress', '0');
                guide.style.setProperty('--face-countdown-progress', '0');
            }
        }

        async function renderReviewPreview(blob = null, signal = null) {
            const source = blob || reviewedSamples[0];
            if (!source || !canvas) return;
            if (!blob && canvas.width > 0 && canvas.height > 0) return;
            if (typeof URL?.createObjectURL !== 'function' || typeof Image === 'undefined') return;
            const previewUrl = URL.createObjectURL(source);
            try {
                const preview = new Image();
                preview.src = previewUrl;
                if (typeof preview.decode === 'function') {
                    await preview.decode();
                } else {
                    await new Promise((resolve, reject) => {
                        preview.onload = resolve;
                        preview.onerror = reject;
                    });
                }
                signal?.throwIfAborted?.();
                const w = preview.naturalWidth || 240;
                const h = preview.naturalHeight || 240;
                canvas.width = w;
                canvas.height = h;
                canvas.getContext?.('2d')?.drawImage?.(preview, 0, 0);
            } finally {
                URL.revokeObjectURL(previewUrl);
            }
        }

        function clearError() {
            if (!errorBox) return;
            errorBox.hidden = true;
            if (errorText) errorText.textContent = '';
            if (errorCodeEl) {
                errorCodeEl.hidden = true;
                errorCodeEl.textContent = '';
            }
        }

        function showError(code, message, title = 'Face verification incomplete') {
            if (!errorBox) {
                status.textContent = message;
                return;
            }
            if (errorTitle) errorTitle.textContent = title;
            if (errorText) errorText.textContent = message;
            if (errorCodeEl) {
                if (code) {
                    errorCodeEl.textContent = 'Diagnostic code: ' + code;
                    errorCodeEl.hidden = false;
                } else {
                    errorCodeEl.hidden = true;
                }
            }
            errorBox.hidden = false;
        }

        function clearTimers() {
            clearTimeout(timer);
            clearTimeout(slowTimer);
            timer = slowTimer = null;
            if (slowBanner) slowBanner.hidden = true;
        }

        function startVerificationTimers(abortCtrl, { slowMs = 6000, timeoutMs = 20000 } = {}) {
            clearTimers();
            verificationTimedOut = false;
            slowTimer = setTimeout(() => {
                if (slowBanner && root.dataset.phase === 'saving') {
                    slowBanner.hidden = false;
                }
            }, slowMs);
            timer = setTimeout(() => {
                verificationTimedOut = true;
                abortCtrl?.abort?.();
            }, timeoutMs);
        }

        function stopCamera() {
            lighting?.stop();
            if (managedCamera) {
                managedCamera.stop();
                managedCamera = null;
            } else {
                window.FaceCameraCapture?.stopAll?.();
            }
            if (video) video.srcObject = null;
        }

        function phase(name) {
            root.dataset.phase = name;
            const live = name === 'capture' || name === 'liveness_live';
            const review = name === 'review';
            const livenessFailed = name === 'liveness_failed';
            const hasPreview = review || livenessFailed;
            const busy = name === 'saving' || name === 'opening' || name === 'liveness_live';

            const iconEl = cameraState?.querySelector('i');
            const labelEl = cameraState?.querySelector('span');
            if (iconEl) iconEl.className = live ? 'bi bi-camera-video' : 'bi bi-camera-video-off';
            if (labelEl) {
                labelEl.textContent = ({
                    opening: 'Preparing camera',
                    capture: 'Camera on',
                    review: 'Preview ready',
                    liveness_live: 'Live liveness check',
                    liveness_failed: 'Ready to retry',
                    saving: 'Verifying scan',
                    saved: 'Enrolled',
                })[name] || 'Camera off';
            }

            cancel.textContent = name === 'opening' ? 'Cancel' : 'Cancel capture';
            heading.textContent = ({
                opening: 'Preparing face scan',
                capture: 'Look straight ahead',
                review: 'Review your scan',
                liveness_live: 'Live liveness check',
                liveness_failed: 'Liveness check needed',
                saving: 'Verifying your scan',
                saved: 'Face registered',
            })[name] || originalHeading;

            const step = { review: 1, liveness_live: 2, saving: 2, liveness_failed: 2, saved: 3 }[name] || 0;
            root.querySelectorAll('[data-face-step]').forEach((el, index) => {
                el.dataset.complete = String(index < step);
                if (index === step) el.setAttribute('aria-current', 'step');
                else el.removeAttribute('aria-current');
            });

            stage.classList.toggle('is-active', live || hasPreview);
            wrap.style.display = (live || hasPreview) ? 'block' : 'none';
            video.style.display = live ? 'block' : 'none';
            if (guide) guide.style.display = live ? '' : 'none';
            canvas.style.display = hasPreview ? 'block' : 'none';
            if (livenessHost) livenessHost.hidden = name !== 'liveness_live' || !livenessHost.hasChildNodes();

            passwordGroup.hidden = true;
            start.hidden = name !== 'idle';
            start.disabled = !consentCheckbox.checked;
            save.hidden = !review;
            save.disabled = !consentCheckbox.checked;
            retake.hidden = !review;
            if (retryLiveness) {
                retryLiveness.hidden = !livenessFailed;
                retryLiveness.disabled = !consentCheckbox.checked;
            }
            if (startOver) startOver.hidden = !livenessFailed;
            cancel.hidden = !['opening', 'capture', 'liveness_live', 'saving'].includes(name);
            done.hidden = name !== 'saved';
            root.setAttribute('aria-busy', String(busy));
            if (name !== 'capture' && name !== 'liveness_live') {
                instruction.textContent = '';
            }
        }

        function consentPayload() {
            return {
                consent_accepted: consentCheckbox.checked,
                adult_confirmed: root.dataset.approved !== '1' && consentCheckbox.checked,
                replace_existing: root.dataset.replace === '1',
            };
        }

        async function cancelBackendSessionIfActive() {
            const toCancel = activeSession?.session_id;
            activeSession = null;
            if (!toCancel || !root.dataset.sessionCancelUrl) return;
            try {
                await fetch(root.dataset.sessionCancelUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { ...baseHeaders, 'Content-Type': 'application/json' },
                    body: JSON.stringify({ session_id: toCancel }),
                });
            } catch (_) {}
        }

        function failLivenessKeepSamples(message, errorCode, failedStageKey = 'verify_liveness') {
            clearTimers();
            verificationTimedOut = false;
            attempt?.abort();
            attempt = null;
            stopCamera();
            if (reviewedSamples.length !== 3) {
                reset(message, errorCode);
                return;
            }
            phase('liveness_failed');
            if (stagesEl) stagesEl.hidden = false;
            failStage(failedStageKey);
            showError(errorCode, message, 'Live verification incomplete');
            status.textContent = 'Your 3 reference samples from Step 1 are still ready. Retry the live check or start over.';
            renderReviewPreview().catch(() => {});
            retryLiveness?.focus?.({ preventScroll: true });
        }

        function reset(message = '', errorCode = null, keepReviewed = false) {
            clearTimers();
            verificationTimedOut = false;
            attempt?.abort();
            attempt = null;
            stopCamera();
            if (!keepReviewed) {
                reviewedSamples = [];
                sampleHashes = [];
                canvas.width = 0;
            }
            phase('idle');
            resetStages(false);
            if (message && errorCode) {
                showError(errorCode, message);
                status.textContent = '';
            } else {
                clearError();
                status.textContent = message;
            }
            start.innerHTML = message
                ? '<i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Retry face scan'
                : startMarkup;
            if (message) start.focus({ preventScroll: true });
        }

        function classifyErrorObject(error) {
            const code = error?.error_code || error?.code || null;
            if (code && window.FaceLivenessSDK?.ERROR_MESSAGES?.[code]) {
                return { code, message: error.message || window.FaceLivenessSDK.errorMessage(code) };
            }
            if (error?.name && window.FaceCameraCapture?.classifyError) {
                const cam = window.FaceCameraCapture.classifyError(error);
                if (cam.code !== 'CAMERA_INITIALIZATION_FAILED' || ['NotReadableError', 'OverconstrainedError', 'SecurityError'].includes(error.name)) {
                    return cam;
                }
            }
            if (error instanceof TypeError) {
                return {
                    code: 'LIVENESS_NETWORK_TIMEOUT',
                    message: 'Connection lost while verifying your scan. Check your network and retry.',
                };
            }
            return {
                code: code || 'BACKEND_VERIFICATION_ERROR',
                message: error?.message || 'Face verification could not be completed. Tap Retry to start a new scan.',
            };
        }

        async function postJson(url, body, signal, authorization = null) {
            const headers = {
                ...baseHeaders,
                'Content-Type': 'application/json',
                ...(authorization ? { 'X-Biometric-Authorization': authorization } : {}),
            };
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: JSON.stringify(body || {}),
                signal,
            });
            const data = await response.json().catch(() => null);
            if (!response.ok || !data) {
                if (response.status === 429) {
                    const err = new Error('Too many scan attempts. Wait a minute before trying again.');
                    err.error_code = 'LIVENESS_RATE_LIMITED';
                    throw err;
                }
                if (response.status === 504) {
                    const err = new Error(data?.message || 'Connection timed out while verifying your scan — please retry.');
                    err.error_code = 'LIVENESS_NETWORK_TIMEOUT';
                    throw err;
                }
                const err = new Error(data?.message || 'Could not confirm biometric request. Please retry.');
                err.code = data?.code;
                err.error_code = data?.error_code || data?.code || 'BACKEND_VERIFICATION_ERROR';
                err.status = response.status;
                throw err;
            }
            return data;
        }

        async function postForm(url, formData, signal, authorization = null) {
            const headers = {
                ...baseHeaders,
                ...(authorization ? { 'X-Biometric-Authorization': authorization } : {}),
            };
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: formData,
                signal,
            });
            const data = await response.json().catch(() => null);
            if (!response.ok || !data) {
                if (response.status === 429) {
                    const err = new Error('Too many scan attempts. Wait a minute before trying again.');
                    err.error_code = 'LIVENESS_RATE_LIMITED';
                    throw err;
                }
                if (response.status === 504) {
                    const err = new Error(data?.message || 'Connection timed out while verifying your scan — please retry.');
                    err.error_code = 'LIVENESS_NETWORK_TIMEOUT';
                    throw err;
                }
                const err = new Error(data?.message || 'Could not verify your scan. Please retry.');
                err.code = data?.code;
                err.error_code = data?.error_code || data?.code || 'BACKEND_VERIFICATION_ERROR';
                err.status = response.status;
                throw err;
            }
            return data;
        }

        async function loadGuidance() {
            if (!guidancePair) {
                const mod = await import(root.dataset.guidanceUrl);
                const detector = await mod.acquireDetector();
                guidancePair = { mod, detector };
            }
            return guidancePair;
        }

        function updateEnrollmentSummaryUI(statusData) {
            if (!statusData || statusData.enrolled !== true) return;
            root.dataset.replace = '1';
            root.dataset.approved = '1';
            if (statusBadge) {
                statusBadge.classList.remove('is-empty');
                statusBadge.classList.add('is-enrolled');
                const icon = statusBadge.querySelector('i');
                const text = statusBadge.querySelector('span');
                if (icon) icon.className = 'bi bi-check-circle-fill';
                if (text) text.textContent = 'Enrolled';
            }
            if (dateLabel) dateLabel.textContent = 'Enrollment date';
            if (dateValue) {
                dateValue.textContent = statusData.enrolled_date_display || 'Just now';
                dateValue.hidden = false;
            }
            if (photoFrame && statusData.preview_photo_url) {
                const existingImg = photoFrame.querySelector('[data-face-photo]');
                const cacheBust = statusData.preview_photo_url + '?t=' + Date.now();
                if (existingImg) {
                    existingImg.src = cacheBust;
                    existingImg.hidden = false;
                } else {
                    const img = document.createElement('img');
                    img.src = cacheBust;
                    img.alt = 'Your enrolled face photo';
                    img.width = 88;
                    img.height = 104;
                    img.setAttribute('data-face-photo', '');
                    photoFrame.innerHTML = '';
                    photoFrame.appendChild(img);
                }
            }
        }

        async function refreshEnrollmentStatus() {
            if (!root.dataset.enrollStatusUrl) return null;
            try {
                const resp = await fetch(root.dataset.enrollStatusUrl, {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: baseHeaders,
                });
                const data = await resp.json().catch(() => null);
                if (resp.ok && data?.success) {
                    updateEnrollmentSummaryUI(data);
                    return data;
                }
            } catch (_) {}
            return null;
        }

        async function ensureAuthorization() {
            // Reuse valid scoped authorization across retries without prompting for password again.
            const token = await window.requestBiometricAuthorization(
                root.dataset.replace === '1' ? 'replace your registered face' : 'register your face',
                'profile.face.start'
            );
            if (!token) return null;
            faceAuthorization = token;
            return token;
        }

        function handleReauthInvalidation(error) {
            if (['REAUTHENTICATION_REQUIRED', 'REAUTHORIZATION_EXPIRED', 'REAUTHORIZATION_REVOKED'].includes(error?.code)) {
                window.invalidateBiometricAuthorization?.('profile.face.start', faceAuthorization);
                faceAuthorization = null;
            }
        }

        async function openLiveCamera(signal, { updateStage = true } = {}) {
            if (updateStage) activateStage('init_camera');
            const startedAt = performance.now();
            const cam = await window.FaceCameraCapture.openManaged({
                video,
                signal,
                timeoutMs: 10000,
                onInterrupted(info) {
                    if (!signal.aborted && root.dataset.phase !== 'saving' && root.dataset.phase !== 'saved') {
                        if (root.dataset.phase === 'liveness_live' && reviewedSamples.length === 3) {
                            failLivenessKeepSamples(info.message, info.code, 'capture_live');
                        } else {
                            reset(info.message, info.code);
                        }
                    }
                },
            });
            managedCamera = cam;
            await window.FaceCameraCapture.requestContinuousAutofocus(cam.track);
            lighting?.start(cam.stream, { video, stage });
            if (updateStage) setStageState('init_camera', 'done');
            return { cam, cameraInitMs: performance.now() - startedAt };
        }

        /**
         * Phase 1: Capture 3 distinct, quality-gated reference samples for Review.
         * These reference samples check image quality & consistency — they are NOT proof of liveness.
         */
        async function startSampleCapture() {
            if (!consentCheckbox.checked || ['opening', 'saving', 'liveness_live'].includes(root.dataset.phase)) return;
            const authorization = await ensureAuthorization();
            if (!authorization) return;

            clearError();
            password.value = '';
            await cancelBackendSessionIfActive();
            reset();

            attempt = new AbortController();
            const { signal } = attempt;
            phase('opening');
            resetStages(true);
            status.textContent = 'Initializing front camera and face detection…';
            timer = setTimeout(() => reset(
                'The camera took too long to initialize. Check permissions and tap Retry.',
                'CAMERA_INITIALIZATION_FAILED'
            ), 30000);

            try {
                if (!navigator.mediaDevices?.getUserMedia || !window.FaceCameraCapture) {
                    throw window.FaceLivenessSDK.createBiometricError('CAMERA_NOT_AVAILABLE');
                }

                const guidancePromise = loadGuidance();
                const { cameraInitMs } = await openLiveCamera(signal);
                signal.throwIfAborted();

                phase('capture');
                activateStage('detect_face');
                status.textContent = 'Move your face into the oval.';
                resetGuideVisual('Position your face');

                const { mod: guidance, detector } = await guidancePromise;
                signal.throwIfAborted();

                clearTimers();
                timer = setTimeout(() => reset(
                    'Capture timed out. Position your face in even light and tap Retry.',
                    'INCOMPLETE_CAPTURE'
                ), 65000);
                stage.scrollIntoView?.({ block: 'nearest' });

                let capturedCount = 0;
                const onProgress = count => {
                    capturedCount = count;
                    instruction.textContent = count + ' of 3 reference samples captured';
                    if (guideLabel) {
                        guideLabel.textContent = count ? (count + ' / 3 samples captured') : 'Move your face into the oval';
                    }
                    if (guide) {
                        const progressFrac = String(count / 3);
                        guide.style.setProperty('--face-stability-progress', progressFrac);
                        guide.style.setProperty('--face-countdown-progress', progressFrac);
                        guide.dataset.state = count >= 3 ? 'complete' : count > 0 ? 'capturing' : 'invalid';
                    }
                    if (count >= 1) activateStage('check_quality');
                };
                onProgress(0);

                const samples = await guidance.captureSequence({
                    video,
                    canvas: captureCanvas,
                    detector,
                    signal,
                    count: 3,
                    asBlobs: true,
                    cameraInitMs,
                    controlsAfter: status,
                    allowManual: true,
                    countdownMs: 2400,
                    expiresIn: 65,
                    startedAt: performance.now(),
                    onGuide(message, state, direction, seconds, details) {
                        status.textContent = message;
                        const visualState = state === 'valid' || state === 'detected' ? 'valid'
                            : state === 'adjust' ? 'adjust' : 'invalid';
                        const activeSeconds = visualState === 'valid' ? Number(seconds || 0) : 0;
                        if (guide) {
                            guide.dataset.state = visualState;
                            const ringProgress = visualState === 'valid'
                                ? (capturedCount > 0
                                    ? capturedCount / 3
                                    : (Number.isFinite(details?.countdownProgress)
                                        ? details.countdownProgress
                                        : (activeSeconds ? (4 - activeSeconds) / 3 : 1)))
                                : 0;
                            guide.style.setProperty('--face-countdown-progress', String(Math.max(0, Math.min(1, ringProgress))));
                            if (capturedCount === 0 && details && Number.isFinite(details.stability)) {
                                guide.style.setProperty('--face-stability-progress', String(details.stability));
                            }
                        }
                        if (visualState === 'valid') {
                            activateStage('check_quality');
                        }
                        if (guideLabel) {
                            if (activeSeconds) guideLabel.textContent = 'Hold still · ' + activeSeconds;
                            else if (capturedCount > 0 && visualState === 'valid') guideLabel.textContent = capturedCount + ' / 3 samples';
                            else guideLabel.textContent = visualState === 'valid' ? 'Hold still' : message;
                        }
                    },
                    onProgress,
                });

                signal.throwIfAborted();
                if (!Array.isArray(samples) || samples.length !== 3) {
                    throw window.FaceLivenessSDK.createBiometricError('INSUFFICIENT_SAMPLES');
                }
                setStageState('check_quality', 'done');

                // Pause live stream during review (never confuse review preview with live liveness).
                managedCamera?.pausePreview?.();
                lighting?.stop();

                reviewedSamples = samples;
                sampleHashes = (await Promise.all(samples.map(sha256Blob))).filter(Boolean);
                await renderReviewPreview(samples[0], signal);
                clearTimers();
                phase('review');
                status.textContent = 'Three quality reference samples ready. Tap Register face to verify live presence, or Retake scan.';
                save.focus({ preventScroll: true });
            } catch (error) {
                if (signal.aborted) return;
                handleReauthInvalidation(error);
                const mapped = classifyErrorObject(error);
                reset(mapped.message, mapped.code);
            }
        }

        /**
         * Phase 2 (Review -> Registration Transition):
         * Clicking "Register face" NEVER treats the static review photo as proof of liveness.
         * It initiates a fresh backend liveness session, runs the active provider's genuine
         * live liveness capture (FaceTec 3D SDK / AWS Rekognition / live active camera burst),
         * independently verifies liveness + matching on the backend, and only marks Enrolled
         * after confirmed backend storage.
         */
        async function completeRegistrationWithLiveLiveness() {
            if (!consentCheckbox.checked || reviewedSamples.length !== 3
                || !['review', 'liveness_failed'].includes(root.dataset.phase)) {
                return;
            }

            const authorization = faceAuthorization || await ensureAuthorization();
            if (!authorization) return;

            clearError();
            clearTimers();
            verificationTimedOut = false;
            attempt?.abort();
            attempt = new AbortController();
            const { signal } = attempt;

            phase('saving');
            resetStages(true);
            activateStage('capture_live');
            status.textContent = 'Starting live verification session…';

            let providerCaptureResult = null;
            try {
                // Step 1: Create a fresh single-use backend liveness session bound to this account & device.
                startVerificationTimers(attempt, { slowMs: 6000, timeoutMs: 18000 });
                const sessionResp = await postJson(
                    root.dataset.enrollSessionUrl,
                    {
                        ...consentPayload(),
                        ...(sampleHashes.length === 3 ? { sample_hashes: sampleHashes } : {}),
                    },
                    signal,
                    authorization
                );
                clearTimers();
                signal.throwIfAborted();
                activeSession = sessionResp;

                const provider = sessionResp.provider;

                // Step 2: Execute genuine live liveness capture for the selected provider.
                if (provider === 'facetec' || provider === 'aws_rekognition') {
                    // Release our preview camera cleanly so the official FaceTec / AWS SDK owns the hardware camera.
                    stopCamera();
                    phase('liveness_live');
                    activateStage('capture_live');
                    status.textContent = provider === 'facetec'
                        ? 'Follow the on-screen 3D liveness guide to verify you are physically present.'
                        : 'Follow the live verification oval to confirm real human presence.';

                    providerCaptureResult = await window.FaceLivenessSDK.runSession(sessionResp, {
                        container: livenessHost,
                        signal,
                        onStage(stageName, msg) {
                            if (msg) status.textContent = msg;
                            if (stageName === 'liveness') {
                                activateStage('verify_liveness');
                            }
                        },
                    });
                    signal.throwIfAborted();

                    phase('saving');
                    activateStage('verify_liveness');
                    status.textContent = 'Verifying live human presence on the server…';

                    const sampleDataUrls = await Promise.all(reviewedSamples.map(blobToDataUrl));
                    startVerificationTimers(attempt, { slowMs: 6000, timeoutMs: 20000 });

                    const completeResp = await postJson(
                        root.dataset.enrollCompleteUrl,
                        {
                            session_id: sessionResp.session_id,
                            provider_session_id: sessionResp.provider_session_id,
                            face_scan: providerCaptureResult.face_scan || '',
                            audit_trail_image: providerCaptureResult.audit_trail_image || '',
                            low_quality_audit_trail_image: providerCaptureResult.low_quality_audit_trail_image || '',
                            client_user_agent: providerCaptureResult.client_user_agent || navigator.userAgent,
                            sample_images: sampleDataUrls,
                        },
                        signal,
                        authorization
                    );
                    clearTimers();
                    signal.throwIfAborted();
                    window.FaceLivenessSDK.completeProviderUI(providerCaptureResult, completeResp);

                    if (completeResp.success !== true || completeResp.enrolled !== true) {
                        throw window.FaceLivenessSDK.createBiometricError(
                            completeResp.error_code || 'LIVENESS_VERIFICATION_FAILED',
                            completeResp.message
                        );
                    }

                    activateStage('compare_face');
                    activateStage('save_enrollment');
                    await finalizeSuccessfulEnrollment(completeResp);
                    return;
                }

                // Step 2 (Local Live Interactive Mode):
                // Re-activate the live camera and collect a genuine live temporal burst (NEVER trust the static review image alone).
                phase('liveness_live');
                activateStage('capture_live');
                resetGuideVisual('Position your face');
                status.textContent = 'Look at the camera and blink naturally (or gently nod) to confirm live presence.';

                let resumed = managedCamera ? await managedCamera.resumePreview() : false;
                if (!resumed || !managedCamera?.isActive()) {
                    stopCamera();
                    await openLiveCamera(signal, { updateStage: false });
                } else {
                    lighting?.start(managedCamera.stream, { video, stage });
                }
                signal.throwIfAborted();

                const { mod: guidance, detector } = await loadGuidance();
                signal.throwIfAborted();

                let liveCapturedCount = 0;
                const liveSamples = await guidance.captureSequence({
                    video,
                    canvas: captureCanvas,
                    detector,
                    signal,
                    count: 3,
                    asBlobs: true,
                    controlsAfter: status,
                    livenessMode: true,
                    allowManual: false,
                    countdownMs: 2400,
                    expiresIn: sessionResp.expires_in_seconds || 60,
                    startedAt: performance.now(),
                    onGuide(message, state, direction, seconds, details) {
                        status.textContent = message;
                        const visualState = state === 'valid' || state === 'detected' ? 'valid'
                            : state === 'adjust' ? 'adjust' : 'invalid';
                        const activeSeconds = visualState === 'valid' ? Number(seconds || 0) : 0;
                        if (guide) {
                            guide.dataset.state = visualState;
                            const ringProgress = visualState === 'valid'
                                ? (liveCapturedCount > 0
                                    ? liveCapturedCount / 3
                                    : (Number.isFinite(details?.countdownProgress)
                                        ? details.countdownProgress
                                        : (activeSeconds ? (4 - activeSeconds) / 3 : 1)))
                                : 0;
                            guide.style.setProperty('--face-countdown-progress', String(Math.max(0, Math.min(1, ringProgress))));
                            guide.style.setProperty('--face-stability-progress', '0');
                        }
                        if (guideLabel) {
                            if (activeSeconds) {
                                guideLabel.textContent = 'Blink naturally · ' + activeSeconds;
                            } else if (visualState === 'valid') {
                                guideLabel.textContent = liveCapturedCount > 0
                                    ? ('Verifying live · ' + liveCapturedCount + ' / 3')
                                    : 'Blink naturally';
                            } else {
                                guideLabel.textContent = message;
                            }
                        }
                    },
                    onProgress(count) {
                        liveCapturedCount = count;
                        instruction.textContent = 'Live verification capture ' + count + ' of 3';
                        if (guide) {
                            guide.style.setProperty('--face-countdown-progress', String(count / 3));
                            guide.dataset.state = count >= 3 ? 'complete' : 'capturing';
                        }
                        if (guideLabel && count > 0) {
                            guideLabel.textContent = 'Verifying live · ' + count + ' / 3';
                        }
                    },
                });

                signal.throwIfAborted();
                stopCamera();

                phase('saving');
                activateStage('verify_liveness');
                status.textContent = 'Verifying live human presence on the server…';

                const formData = new FormData();
                formData.append('session_id', sessionResp.session_id);
                const consent = consentPayload();
                formData.append('consent_accepted', consent.consent_accepted ? '1' : '0');
                formData.append('adult_confirmed', consent.adult_confirmed ? '1' : '0');
                formData.append('replace_existing', consent.replace_existing ? '1' : '0');
                liveSamples.forEach((blob, idx) => formData.append('face_images[' + idx + ']', blob, 'live-sample-' + idx + '.jpg'));

                startVerificationTimers(attempt, { slowMs: 6000, timeoutMs: 20000 });
                const completeResp = await postForm(root.dataset.enrollCompleteUrl, formData, signal, authorization);
                clearTimers();
                signal.throwIfAborted();

                if (completeResp.success !== true || completeResp.enrolled !== true) {
                    throw window.FaceLivenessSDK.createBiometricError(
                        completeResp.error_code || 'LIVENESS_VERIFICATION_FAILED',
                        completeResp.message
                    );
                }

                activateStage('compare_face');
                activateStage('save_enrollment');
                await finalizeSuccessfulEnrollment(completeResp);
            } catch (error) {
                window.FaceLivenessSDK?.completeProviderUI?.(providerCaptureResult, { success: false });
                if (verificationTimedOut) {
                    await cancelBackendSessionIfActive();
                    failLivenessKeepSamples(
                        'Connection timed out while verifying your scan — please check your network and retry.',
                        'LIVENESS_NETWORK_TIMEOUT',
                        'verify_liveness'
                    );
                    return;
                }
                if (signal.aborted) return;
                await cancelBackendSessionIfActive();
                handleReauthInvalidation(error);
                const mapped = classifyErrorObject(error);
                const failedStage = (mapped.code === 'FACE_MATCH_FAILED' || mapped.code === 'PROFILE_IDENTITY_MISMATCH')
                    ? 'compare_face'
                    : mapped.code === 'BIOMETRIC_STORAGE_FAILED'
                        ? 'save_enrollment'
                        : (mapped.code === 'INCOMPLETE_CAPTURE' || String(mapped.code || '').startsWith('CAMERA_'))
                            ? 'capture_live'
                            : 'verify_liveness';
                failLivenessKeepSamples(mapped.message, mapped.code, failedStage);
            }
        }

        async function finalizeSuccessfulEnrollment(completeResp) {
            completeAllStages();
            clearTimers();
            stopCamera();
            activeSession = null;
            reviewedSamples = [];
            sampleHashes = [];
            canvas.width = 0;

            await window.revokeBiometricAuthorization?.('profile.face.start');
            faceAuthorization = null;

            const refreshed = await refreshEnrollmentStatus();
            if (!refreshed) {
                updateEnrollmentSummaryUI({
                    enrolled: true,
                    enrolled_date_display: completeResp.enrolled_date_display || 'Just now',
                });
            }

            clearError();
            phase('saved');
            status.textContent = completeResp.message || 'Your face was verified and registered securely. Face sign-in is now active.';
            done.focus();
        }

        consentCheckbox.addEventListener('change', () => {
            if (!consentCheckbox.checked) {
                cancelBackendSessionIfActive();
                reset();
            } else {
                start.disabled = false;
                save.disabled = false;
                if (retryLiveness) retryLiveness.disabled = false;
            }
        });

        start.addEventListener('click', startSampleCapture);
        retake.addEventListener('click', startSampleCapture);
        save.addEventListener('click', completeRegistrationWithLiveLiveness);
        retryLiveness?.addEventListener('click', completeRegistrationWithLiveLiveness);
        startOver?.addEventListener('click', async () => {
            await cancelBackendSessionIfActive();
            reset('');
            start.focus({ preventScroll: true });
        });

        cancel.addEventListener('click', async () => {
            if (['liveness_live', 'saving'].includes(root.dataset.phase) && reviewedSamples.length === 3) {
                clearTimers();
                verificationTimedOut = false;
                attempt?.abort();
                attempt = null;
                stopCamera();
                await cancelBackendSessionIfActive();
                clearError();
                resetStages(false);
                phase('review');
                await renderReviewPreview().catch(() => {});
                status.textContent = 'Live verification canceled. Your 3 reference samples are still ready — tap Register face to retry, or Retake scan.';
                save.focus({ preventScroll: true });
                return;
            }
            await cancelBackendSessionIfActive();
            reset('Capture canceled.');
            await window.revokeBiometricAuthorization?.('profile.face.start');
            faceAuthorization = null;
            start.focus({ preventScroll: true });
        });

        document.addEventListener('visibilitychange', () => {
            if (document.hidden && attempt && !['idle', 'saved', 'saving'].includes(root.dataset.phase)) {
                cancelBackendSessionIfActive();
                reset(
                    'The camera paused because the app moved to the background. Tap Retry to start a fresh scan.',
                    'CAMERA_STREAM_INTERRUPTED'
                );
            }
        });

        window.addEventListener('pagehide', () => {
            password.value = '';
            stopCamera();
            if (attempt && root.dataset.phase !== 'saved') {
                cancelBackendSessionIfActive();
            }
        });

        // Expose safe lifecycle hook for Android/iOS native WebView backgrounding notifications.
        window.__ocFaceLifecycle = Object.freeze({
            onAppPaused() {
                if (attempt && !['idle', 'saved', 'saving'].includes(root.dataset.phase)) {
                    cancelBackendSessionIfActive();
                    reset(
                        'The camera was released while the app was in the background. Tap Retry to continue.',
                        'CAMERA_STREAM_INTERRUPTED'
                    );
                } else {
                    stopCamera();
                }
            },
        });

        phase('idle');
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize, { once: true });
    else initialize();
})();
