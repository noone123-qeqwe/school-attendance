(function () {
    'use strict';

    function initialize() {
        const root = document.getElementById('cameraFaceEnrollment');
        const start = document.getElementById('cameraFaceStartBtn');
        if (!root || !start) return;
        const startMarkup = start.innerHTML;

        const video = document.getElementById('cameraFaceVideo');
        const canvas = document.getElementById('cameraFaceCanvas');
        const wrap = document.getElementById('cameraFacePreviewWrap');
        const stage = document.getElementById('cameraFaceStage');
        const save = document.getElementById('cameraFaceSaveBtn');
        const retake = document.getElementById('cameraFaceRetakeBtn');
        const cancel = document.getElementById('cameraFaceCancelBtn');
        const status = document.getElementById('cameraFaceStatus');
        const instruction = document.getElementById('cameraFacePoseInstruction');
        const guide = document.getElementById('cameraFaceGuide');
        const guideLabel = guide.querySelector('span');
        const done = document.getElementById('cameraFaceDone');
        const password = document.getElementById('cameraFacePassword');
        const passwordGroup = document.getElementById('cameraFacePasswordGroup');
        const consentCheckbox = document.getElementById('cameraFaceConsentCheckbox');
        const cameraState = document.getElementById('cameraState');
        const heading = document.getElementById('faceHeading');
        const originalHeading = heading.textContent;
        const lighting = window.CameraLighting?.mount(document.getElementById('cameraFaceLight'));
        const headers = {
            'Accept': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
        };
        let stream, attempt, ticket, timer, faceAuthorization = null;
        let frames = [];

        function phase(name) {
            root.dataset.phase = name;
            const live = name === 'capture';
            const review = name === 'review';
            const busy = name === 'saving';
            cameraState.querySelector('i').className = live ? 'bi bi-camera-video' : 'bi bi-camera-video-off';
            cameraState.querySelector('span').textContent = ({
                opening: 'Preparing scan', capture: 'Camera on', review: 'Preview',
                saving: 'Checking scan', saved: 'Camera off',
            })[name] || 'Camera off';
            cancel.textContent = name === 'opening' ? 'Cancel' : 'Cancel capture';
            heading.textContent = ({
                capture: 'Look straight ahead', review: 'Review your scan',
                saving: 'Checking your scan', saved: 'Face registered',
            })[name] || originalHeading;
            const step = { review: 1, saving: 2, saved: 3 }[name] || 0;
            root.querySelectorAll('[data-face-step]').forEach((el, index) => {
                el.dataset.complete = String(index < step);
                if (index === step) el.setAttribute('aria-current', 'step');
                else el.removeAttribute('aria-current');
            });
            stage.classList.toggle('is-active', live || review);
            wrap.style.display = live || review ? 'block' : 'none';
            video.style.display = live ? 'block' : 'none';
            guide.style.display = live ? '' : 'none';
            canvas.style.display = review ? 'block' : 'none';
            passwordGroup.hidden = true;
            start.hidden = name !== 'idle';
            start.disabled = !consentCheckbox.checked;
            save.hidden = !review;
            save.disabled = !consentCheckbox.checked;
            retake.hidden = !review;
            cancel.hidden = !['opening', 'capture', 'review'].includes(name);
            done.hidden = name !== 'saved';
            root.setAttribute('aria-busy', String(name === 'opening' || busy));
            instruction.textContent = '';
        }

        function stopCamera() {
            lighting?.stop();
            stream?.getTracks().forEach(track => track.stop());
            stream = null;
            video.srcObject = null;
        }

        function reset(message = '') {
            clearTimeout(timer);
            attempt?.abort();
            attempt = ticket = null;
            frames = [];
            stopCamera();
            canvas.width = 0;
            phase('idle');
            start.innerHTML = message
                ? '<i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Try scan again'
                : startMarkup;
            status.textContent = message;
            if (message) start.focus({ preventScroll: true });
        }

        function consent() {
            return {
                consent_accepted: consentCheckbox.checked ? '1' : '0',
                adult_confirmed: root.dataset.approved !== '1' && consentCheckbox.checked ? '1' : '0',
                replace_existing: root.dataset.replace,
            };
        }

        async function post(url, body, signal, authorization = null) {
            const requestHeaders = authorization ? { ...headers, 'X-Biometric-Authorization': authorization } : headers;
            const response = await fetch(url, { method: 'POST', credentials: 'same-origin', headers: requestHeaders, body, signal });
            const result = await response.json().catch(() => null);
            if (!response.ok || !result) {
                if (response.status === 429) throw new Error('Too many scans. Wait a minute before trying again.');
                const error = new Error(result?.message || 'Could not confirm the scan. Refresh and check your profile.');
                error.code = result?.code;
                throw error;
            }
            return result;
        }

        function cameraErrorMessage(error) {
            if (error?.name === 'NotAllowedError') return 'Unable to access your camera. Please check your camera permissions.';
            if (error?.name === 'NotFoundError') return 'No camera was found. Connect a camera or use another device, then try again.';
            if (error?.name === 'NotReadableError') return 'The camera is busy. Close other camera apps and try again.';
            if (error?.name === 'SecurityError' || error instanceof TypeError) return 'Camera access needs a secure HTTPS connection. Open the secure site and try again.';
            if (error?.name === 'OverconstrainedError' || error?.name === 'ConstraintNotSatisfiedError') return 'This camera could not use the requested settings. Close other camera apps and try again.';
            if (error?.name === 'AbortError') return 'Camera startup was interrupted. Tap Try scan again.';
            return error?.message || 'Unable to access your camera. Please check your camera permissions.';
        }

        function friendlyEnrollmentError(error) {
            if (error instanceof TypeError) {
                return 'Connection lost. Refresh to check your saved face before trying again.';
            }
            if (error?.code === 'REAUTHORIZATION_EXPIRED') {
                return 'Your verification session has expired. Please verify your identity again.';
            }
            if (['LIVE_IMAGE_BLURRY', 'LIVE_FACE_NOT_FOUND', 'LIVE_IMAGE_QUALITY', 'LIVE_IMAGE_UNREADABLE'].includes(error?.code)) {
                return error.message || "We couldn't capture your face clearly. Please try again.";
            }
            return error?.message || "We couldn't capture your face clearly. Please try again.";
        }

        async function scan() {
            if (!consentCheckbox.checked || root.dataset.phase === 'saving') return;
            const authorization = await window.requestBiometricAuthorization(
                root.dataset.replace === '1' ? 'replace your registered face' : 'register your face',
                'profile.face.start'
            );
            if (!authorization) return;
            faceAuthorization = authorization;
            const proof = new URLSearchParams(consent());
            password.value = '';
            reset();
            attempt = new AbortController();
            const { signal } = attempt;
            phase('opening');
            status.textContent = 'Preparing your secure camera scan…';
            timer = setTimeout(() => reset('The camera took too long to open. Check permission and try again.'), 30000);
            try {
                if (!navigator.mediaDevices?.getUserMedia) throw new Error('Camera unavailable. Use a secure browser or ask your teacher for help.');
                const challenge = await post(root.dataset.challengeUrl, proof, signal, authorization);
                signal.throwIfAborted();
                const issued = { ...challenge, startedAt: performance.now() };
                status.textContent = 'Allow camera access if prompted. Keep your full face and both eyes visible.';
                const model = import(root.dataset.guidanceUrl).then(async mod => [mod, await mod.acquireDetector()]);
                const cameraStartedAt = performance.now();
                let cameraInitMs;
                const camera = window.FaceCameraCapture.open().then(async opened => {
                    cameraInitMs = performance.now() - cameraStartedAt;
                    if (signal.aborted) {
                        opened.getTracks().forEach(track => track.stop());
                        return;
                    }
                    stream = opened;
                    phase('capture');
                    status.textContent = 'Move your face inside the oval.';
                    guideLabel.textContent = 'Starting camera…';
                    guide.dataset.state = 'invalid';
                    guide.style.setProperty('--face-stability-progress', '0');
                    video.srcObject = opened;
                    opened.getVideoTracks()[0]?.addEventListener('ended', () => {
                        if (!signal.aborted && stream === opened) reset('Camera disconnected. Start a new scan.');
                    }, { once: true });
                    await video.play();
                }).catch(error => {
                    throw new Error(cameraErrorMessage(error));
                });
                const [[guidance, detector]] = await Promise.all([model, camera]);
                signal.throwIfAborted();
                if (!issued.id || issued.frame_count !== 3) throw new Error('Unable to prepare the scan. Refresh the page.');
                await window.FaceCameraCapture.requestContinuousAutofocus(stream?.getVideoTracks?.()[0]);
                signal.throwIfAborted();
                ticket = issued;
                clearTimeout(timer);
                timer = setTimeout(() => reset('Scan expired. Start a new scan.'),
                    issued.expires_in * 1000 - (performance.now() - issued.startedAt));
                lighting?.start(stream);
                stage.scrollIntoView({ block: 'nearest' });
                let capturedCount = 0;
                const progress = count => {
                    capturedCount = count;
                    instruction.textContent = count + ' of 3 samples captured';
                    guideLabel.textContent = count ? count + ' / 3 captured' : 'Move your face inside the oval';
                    guide.style.setProperty('--face-stability-progress', String(count / 3));
                    guide.dataset.state = count >= 3 ? 'complete' : count > 0 ? 'capturing' : 'invalid';
                };
                progress(0);
                const samples = await guidance.captureSequence({
                    video, canvas, detector, signal, count: 3, asBlobs: true, cameraInitMs,
                    controlsAfter: status,
                    expiresIn: issued.expires_in, startedAt: issued.startedAt,
                    onGuide(message, state, direction, seconds, details) {
                        status.textContent = message;
                        const visualState = state === 'valid' || state === 'detected' ? 'valid'
                            : state === 'adjust' ? 'adjust' : 'invalid';
                        guide.dataset.state = visualState;
                        if (capturedCount === 0 && details && Number.isFinite(details.stability)) {
                            guide.style.setProperty('--face-stability-progress', String(details.stability));
                        }
                        if (seconds) {
                            guideLabel.textContent = 'Hold still · ' + seconds;
                        } else if (capturedCount > 0 && visualState === 'valid') {
                            guideLabel.textContent = capturedCount + ' / 3 captured';
                        } else {
                            guideLabel.textContent = visualState === 'valid' ? 'Hold still' : message;
                        }
                    },
                    onProgress: progress,
                });
                signal.throwIfAborted();
                stopCamera();
                const url = URL.createObjectURL(samples[0]);
                try {
                    const preview = new Image();
                    preview.src = url;
                    await preview.decode();
                    signal.throwIfAborted();
                    canvas.width = preview.naturalWidth;
                    canvas.height = preview.naturalHeight;
                    canvas.getContext('2d').drawImage(preview, 0, 0);
                } finally {
                    URL.revokeObjectURL(url);
                }
                frames = samples;
                phase('review');
                status.textContent = 'One of three samples. Save to run the checks and keep your clearest verified photo.';
                save.focus({ preventScroll: true });
            } catch (error) {
                if (signal.aborted) return;
                reset(error instanceof TypeError ? 'The scan could not connect. Check your connection and try again.' :
                    error.message || cameraErrorMessage(error));
                if (['REAUTHENTICATION_REQUIRED', 'REAUTHORIZATION_EXPIRED', 'REAUTHORIZATION_REVOKED'].includes(error.code)) {
                    window.invalidateBiometricAuthorization?.('profile.face.start', authorization);
                    faceAuthorization = null;
                }
            }
        }

        save.addEventListener('click', async () => {
            if (!consentCheckbox.checked || frames.length !== 3 || root.dataset.phase !== 'review') return;
            const { signal } = attempt;
            const data = new FormData();
            Object.entries(consent()).forEach(([key, value]) => data.append(key, value));
            data.append('face_challenge', ticket.id);
            frames.forEach((frame, i) => data.append('face_images[' + i + ']', frame, 'sample.jpg'));
            frames = [];
            canvas.width = 0;
            phase('saving');
            status.textContent = 'Checking quality, liveness and consistency…';
            clearTimeout(timer);
            timer = setTimeout(() => reset('No confirmation received. Refresh to check your saved face before retrying.'), 30000);
            try {
                const result = await post(root.dataset.enrollmentUrl, data, signal, faceAuthorization);
                signal.throwIfAborted();
                if (result.success !== true) throw new Error('Unable to confirm registration. Check your saved face before retrying.');
                await window.revokeBiometricAuthorization?.('profile.face.start');
                faceAuthorization = null;
                reset(result.message || 'Your face was registered securely.');
                phase('saved');
                done.focus();
            } catch (error) {
                if (!signal.aborted) {
                    if (['REAUTHENTICATION_REQUIRED', 'REAUTHORIZATION_EXPIRED', 'REAUTHORIZATION_REVOKED'].includes(error.code)) {
                        window.invalidateBiometricAuthorization?.('profile.face.start', faceAuthorization);
                        faceAuthorization = null;
                    }
                    reset(friendlyEnrollmentError(error));
                }
            }
        });
        consentCheckbox.addEventListener('change', () => {
            if (!consentCheckbox.checked) reset();
            else start.disabled = false;
        });
        start.addEventListener('click', scan);
        retake.addEventListener('click', scan);
        cancel.addEventListener('click', async () => {
            reset('Capture canceled.');
            await window.revokeBiometricAuthorization?.('profile.face.start');
            faceAuthorization = null;
            start.focus({ preventScroll: true });
        });
        document.addEventListener('visibilitychange', () => {
            if (document.hidden && attempt && root.dataset.phase !== 'saving') reset('Camera closed. Start a new scan.');
        });
        window.addEventListener('pagehide', () => {
            password.value = '';
            if (attempt) reset('Scan closed. Check your profile before trying again.');
        });
        phase('idle');
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize, { once: true });
    else initialize();
})();
