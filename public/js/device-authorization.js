(function () {
    'use strict';

    const root = document.getElementById('deviceAuthApp');
    if (!root) return;

    const cfg = JSON.parse(root.dataset.config || '{}');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';

    const screens = {
        intro: document.getElementById('daScreenIntro'),
        face: document.getElementById('daScreenFace'),
        methods: document.getElementById('daScreenMethods'),
        otp: document.getElementById('daScreenOtp'),
        recovery: document.getElementById('daScreenRecovery'),
    };
    const steps = {
        notice: document.getElementById('daStep1'),
        face: document.getElementById('daStep2'),
        method: document.getElementById('daStep3'),
    };

    const faceAlert = document.getElementById('daFaceAlert');
    const methodAlert = document.getElementById('daMethodAlert');
    const otpAlert = document.getElementById('daOtpAlert');
    const recoveryAlert = document.getElementById('daRecoveryAlert');

    const video = document.getElementById('deviceAuthVideo');
    const canvas = document.getElementById('deviceAuthCanvas');
    const ovalGuide = document.getElementById('deviceAuthOvalGuide');
    const statusDot = document.getElementById('daCameraStatusDot');
    const statusText = document.getElementById('daCameraStatusText');
    const progressLabel = document.getElementById('daFaceProgressLabel');
    const progressStatus = document.getElementById('daFaceLivenessStatus');
    const progressFill = document.getElementById('daFaceProgressFill');
    const retryFaceBtn = document.getElementById('daRetryFaceBtn');
    const faceLighting = window.CameraLighting?.mount(document.getElementById('deviceAuthLight'));

    const btnContinueFace = document.getElementById('daContinueFaceBtn');
    const btnSelectSms = document.getElementById('daSelectSmsBtn');
    const btnSelectEmail = document.getElementById('daSelectEmailBtn');
    const btnSelectRecovery = document.getElementById('daSelectRecoveryBtn');
    const smsDesc = document.getElementById('daSmsMethodSub');
    const emailDesc = document.getElementById('daEmailMethodSub');
    const recoveryDesc = document.getElementById('daRecoveryMethodSub');

    const otpHeading = document.getElementById('daOtpHeading');
    const otpSubtitle = document.getElementById('daOtpSubtitle');
    const otpSendBtn = document.getElementById('daOtpSendBtn');
    const otpVerifySection = document.getElementById('daOtpVerifySection');
    const otpInput = document.getElementById('daOtpInput');
    const otpVerifyBtn = document.getElementById('daOtpVerifyBtn');
    const otpResendBtn = document.getElementById('daOtpResendBtn');
    const otpExpiryText = document.getElementById('daOtpExpiryText');
    const otpCooldownText = document.getElementById('daOtpCooldownText');

    const recoveryInput = document.getElementById('daRecoveryInput');
    const recoveryVerifyBtn = document.getElementById('daRecoveryVerifyBtn');

    let methodsState = cfg.methods || null;
    let activeChannel = null;
    let activeStream = null;
    let faceAttempt = null;
    let faceBusy = false;
    let guidanceModulePromise = null;
    let retryTimer = null;
    let otpExpireInterval = null;
    let otpCooldownInterval = null;
    let otpExpiresAt = 0;
    let otpCooldownUntil = 0;

    function setAlert(el, type, text) {
        if (!el) return;
        if (!text) {
            el.hidden = true;
            el.textContent = '';
            return;
        }
        el.className = 'da-alert ' + (type === 'ok' ? 'da-alert--ok' : type === 'info' ? 'da-alert--info' : 'da-alert--err');
        el.textContent = text;
        el.hidden = false;
    }

    function updateStepper(active) {
        const order = { intro: 1, face: 2, methods: 3, otp: 3, recovery: 3 };
        const current = order[active] || 1;
        [
            [steps.notice, 1],
            [steps.face, 2],
            [steps.method, 3],
        ].forEach(([el, idx]) => {
            if (!el) return;
            el.classList.toggle('is-done', idx < current);
            el.classList.toggle('is-active', idx === current);
        });
    }

    function showScreen(name) {
        Object.entries(screens).forEach(([key, el]) => {
            if (el) el.hidden = key !== name;
        });
        updateStepper(name);
    }

    function closeFaceStream() {
        faceLighting?.stop();
        activeStream?.getTracks().forEach(t => t.stop());
        activeStream = null;
        if (video) video.srcObject = null;
        if (canvas) canvas.width = 0;
    }

    function stopFaceCamera() {
        faceAttempt?.abort();
        faceAttempt = null;
        closeFaceStream();
    }

    function loadGuidance() {
        if (typeof window.__deviceAuthGuidanceLoader === 'function') {
            return Promise.resolve(window.__deviceAuthGuidanceLoader());
        }
        if (!cfg.faceGuidanceUrl) return Promise.reject(new Error('Verification service unavailable.'));
        if (!guidanceModulePromise) {
            guidanceModulePromise = import(cfg.faceGuidanceUrl).catch(err => {
                guidanceModulePromise = null;
                throw err;
            });
        }
        return guidanceModulePromise;
    }

    async function postJson(url, body, outerSignal, timeoutMs = 30000) {
        const ctrl = new AbortController();
        let timedOut = false;
        const onOuterAbort = () => ctrl.abort();
        if (outerSignal) {
            if (outerSignal.aborted) {
                ctrl.abort();
            } else {
                outerSignal.addEventListener('abort', onOuterAbort, { once: true });
            }
        }
        const timer = timeoutMs > 0
            ? setTimeout(() => {
                timedOut = true;
                ctrl.abort();
            }, timeoutMs)
            : null;

        let response;
        try {
            response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                signal: ctrl.signal,
                headers: {
                    'X-CSRF-TOKEN': csrf,
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify(body || {}),
            });
        } catch (err) {
            if (timedOut && !outerSignal?.aborted) {
                throw new Error('Verification timed out. Check your internet connection and try again.');
            }
            if (outerSignal?.aborted || err?.name === 'AbortError') throw err;
            throw new Error('Network connection unavailable. Check your internet connection and try again.');
        } finally {
            if (timer !== null) clearTimeout(timer);
            if (outerSignal) outerSignal.removeEventListener('abort', onOuterAbort);
        }

        const data = await response.json().catch(() => ({}));
        if (response.status === 419) {
            throw new Error('Your session expired. Please sign in again.');
        }
        return { response, data };
    }

    function cameraErrorMessage(error) {
        if (error?.name === 'NotAllowedError') return 'Camera unavailable. Allow camera permission in your browser settings and try again.';
        if (error?.name === 'NotFoundError') return 'Camera unavailable. No working front camera was detected on this device.';
        if (error?.name === 'NotReadableError') return 'Camera unavailable. Close other apps using the camera and try again.';
        if (error?.name === 'SecurityError') return 'Camera unavailable. A secure HTTPS connection is required.';
        return error?.message || 'Camera unavailable. Please try again or ask your teacher for help.';
    }

    function renderMethods(methods) {
        methodsState = methods;
        if (!methods) return;

        if (smsDesc) {
            if (!methods.sms.has_contact) {
                smsDesc.textContent = 'No registered mobile number is saved on your account.';
            } else if (!methods.sms.service_ready) {
                smsDesc.textContent = `Registered number ending in ${methods.sms.masked} (SMS service currently unavailable).`;
            } else {
                smsDesc.textContent = `Send a 6-digit code to your registered number ending in ${methods.sms.masked}.`;
            }
        }
        if (btnSelectSms) btnSelectSms.disabled = !methods.sms.available;

        if (emailDesc) {
            if (!methods.email.has_contact) {
                emailDesc.textContent = 'No registered email address is saved on your account.';
            } else if (!methods.email.service_ready) {
                emailDesc.textContent = `Registered email ${methods.email.masked} (Email delivery currently unavailable).`;
            } else {
                emailDesc.textContent = `Send a 6-digit code to your registered email ${methods.email.masked}.`;
            }
        }
        if (btnSelectEmail) btnSelectEmail.disabled = !methods.email.available;

        if (recoveryDesc) {
            if (methods.recovery_code.available) {
                recoveryDesc.textContent = `Use one of your ${methods.recovery_code.remaining_count} unused single-use recovery codes.`;
            } else {
                recoveryDesc.textContent = 'No unused recovery codes available. Generate codes in Settings on your personal device.';
            }
        }
        if (btnSelectRecovery) btnSelectRecovery.disabled = !methods.recovery_code.available;
    }

    const retryLabel = retryFaceBtn?.innerHTML || '';

    // A locked account cannot scan yet, so count down instead of opening the camera for nothing.
    function waitToRetry(seconds) {
        clearInterval(retryTimer);
        retryTimer = null;
        if (!retryFaceBtn) return;
        const until = Date.now() + seconds * 1000;
        const tick = () => {
            const left = Math.ceil((until - Date.now()) / 1000);
            retryFaceBtn.disabled = left > 0;
            if (left > 0) {
                retryFaceBtn.textContent = `Try again in ${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`;
                return;
            }
            clearInterval(retryTimer);
            retryTimer = null;
            retryFaceBtn.innerHTML = retryLabel;
            setAlert(faceAlert, '', '');
        };
        retryTimer = setInterval(tick, 1000);
        tick();
    }

    function refusal(data, fallback) {
        return Object.assign(new Error(data?.message || fallback), { retryAfter: Number(data?.retry_after) || 0 });
    }

    async function startFaceVerification() {
        if (faceBusy || retryTimer) return;
        faceBusy = true;
        stopFaceCamera();
        showScreen('face');
        setAlert(faceAlert, '', '');
        if (retryFaceBtn) retryFaceBtn.hidden = true;
        if (ovalGuide) ovalGuide.dataset.state = 'invalid';
        if (statusDot) statusDot.dataset.state = 'adjust';
        if (statusText) statusText.textContent = 'Starting camera…';
        if (progressLabel) progressLabel.textContent = '0/5 samples captured';
        if (progressStatus) progressStatus.textContent = 'Preparing verification…';
        if (progressFill) progressFill.style.width = '0%';

        const attempt = new AbortController();
        faceAttempt = attempt;
        const { signal } = attempt;

        try {
            if (!cfg.faceReady) {
                throw new Error('Verification service unavailable. Please try again later or ask your teacher for help.');
            }
            if (!navigator.mediaDevices?.getUserMedia || !window.FaceCameraCapture) {
                throw new Error('Camera unavailable. Use a supported browser over HTTPS or ask your teacher for help.');
            }

            const guidancePromise = loadGuidance().then(async mod => ({
                mod,
                detector: await mod.acquireDetector(),
            }));
            let optionsIssuedAt = performance.now();
            const optionsPromise = postJson(cfg.routes.faceOptions, {}, signal).then(res => {
                optionsIssuedAt = performance.now();
                return res;
            });
            guidancePromise.catch(() => {});
            optionsPromise.catch(() => {});

            const cameraStart = performance.now();
            const stream = await window.FaceCameraCapture.open().catch(err => {
                throw new Error(cameraErrorMessage(err));
            });
            const cameraInitMs = performance.now() - cameraStart;
            if (signal.aborted) {
                stream.getTracks().forEach(t => t.stop());
                return;
            }
            activeStream = stream;
            video.srcObject = stream;
            await Promise.all([video.play(), window.FaceCameraCapture.requestContinuousAutofocus(stream.getVideoTracks?.()[0])]);
            window.FaceCameraCapture.fitPreview?.(video);
            signal.throwIfAborted();
            faceLighting?.start(stream, { video, stage: video?.parentElement, surround: video?.closest?.('.da-card') });
            if (statusText) statusText.textContent = 'Preparing face detection…';

            const [{ mod, detector }, { response: optRes, data: optData }] = await Promise.all([guidancePromise, optionsPromise]);
            signal.throwIfAborted();

            if (!optRes.ok || !optData?.face_challenge?.id) {
                throw refusal(optData, 'Verification service unavailable.');
            }
            const challenge = optData.face_challenge;

            const streamer = typeof mod.createChunkStreamer === 'function'
                ? mod.createChunkStreamer({
                    url: cfg.routes.faceChunk,
                    signal,
                    headers: { 'X-CSRF-TOKEN': csrf },
                    buildBody: framesByIndex => ({
                        face_challenge: challenge.id,
                        frames_by_index: framesByIndex,
                    }),
                })
                : null;

            const frames = await mod.captureSequence({
                video,
                canvas,
                detector,
                poses: challenge.poses,
                signal,
                expiresIn: challenge.expires_in,
                startedAt: optionsIssuedAt,
                cameraInitMs,
                controlsAfter: video.parentElement,
                lighting: faceLighting,
                livenessMode: true,
                quickCapture: true,
                allowManual: false,
                confirmReview: false,
                onGuide(message, state, direction) {
                    const visual = (state === 'valid' || state === 'detected' || state === 'review') ? 'valid'
                        : state === 'adjust' ? 'adjust' : 'invalid';
                    if (ovalGuide) ovalGuide.dataset.state = visual;
                    if (statusDot) statusDot.dataset.state = visual;
                    if (statusText) statusText.textContent = message;
                    if (progressStatus) {
                        progressStatus.textContent = state === 'review' ? 'Review capture'
                            : visual === 'valid' ? 'Scanning live — verifying automatically…'
                            : visual === 'adjust' ? ((direction && direction !== message) ? direction : 'Adjust position')
                            : 'Show your face to the camera';
                    }
                },
                onProgress(count) {
                    if (progressLabel) progressLabel.textContent = count + '/5 samples captured';
                    if (progressFill) progressFill.style.width = Math.round((count / 5) * 100) + '%';
                    if (ovalGuide && count >= 5) ovalGuide.dataset.state = 'complete';
                },
                onChunk: chunk => streamer?.enqueue(0, chunk),
                onReset: () => streamer?.abort(),
                streamer,
            });

            signal.throwIfAborted();
            const turnFrames = challenge.turns?.length ? await mod.captureHeadTurns({
                video,
                canvas,
                turns: challenge.turns,
                signal,
                expiresIn: challenge.expires_in,
                startedAt: optionsIssuedAt,
                onGuide(message, state, done, side) {
                    if (ovalGuide) ovalGuide.dataset.state = state;
                    if (statusDot) statusDot.dataset.state = state;
                    if (statusText) statusText.textContent = message;
                    if (progressStatus) progressStatus.textContent = done ? 'Checking…' : side ? 'Turn toward the arrow and hold' : 'Look straight';
                },
                onProgress(done, total) {
                    if (progressLabel) progressLabel.textContent = done + '/' + total + ' head turns';
                    if (progressFill) progressFill.style.width = Math.round((done / total) * 100) + '%';
                },
            }) : null;

            signal.throwIfAborted();
            closeFaceStream();
            if (progressStatus) progressStatus.textContent = 'Face verification in progress…';
            if (statusText) statusText.textContent = 'Face verification in progress…';

            const payload = typeof mod.buildFaceLoginPayload === 'function'
                ? await mod.buildFaceLoginPayload({
                    frames,
                    streamer,
                    startedAt: optionsIssuedAt,
                    minElapsedMs: challenge.min_elapsed_ms,
                    signal,
                })
                : (streamer ? await streamer.buildFinalPayload(frames) : { live_frames: frames });
            signal.throwIfAborted();

            const { response: verRes, data: verData } = await postJson(cfg.routes.faceVerify, {
                face_challenge: challenge.id,
                ...payload,
                ...(turnFrames ? { turn_frames: turnFrames } : {}),
            }, signal);

            mod.noteScanResult?.(verData?.success ? null : verData?.code);
            if (!verRes.ok || !verData?.success) {
                throw refusal(verData, 'Face verification failed. Please try again.');
            }

            if (verData.redirect) {
                if (statusText) statusText.textContent = verData.title || 'Face Verification Successful';
                if (progressStatus) progressStatus.textContent = verData.message || 'Opening your dashboard…';
                window.location.replace(verData.redirect);
                return;
            }

            renderMethods(verData.methods);
            setAlert(methodAlert, 'ok', (verData.title || 'Face Verification Successful') + ' — ' + (verData.message || ''));
            showScreen('methods');
        } catch (err) {
            if (!signal.aborted) {
                closeFaceStream();
                if (ovalGuide) ovalGuide.dataset.state = 'invalid';
                if (statusDot) statusDot.dataset.state = 'invalid';
                if (statusText) statusText.textContent = err?.retryAfter ? 'Please wait before trying again' : 'Face verification unsuccessful';
                if (progressStatus) progressStatus.textContent = 'Not verified';
                setAlert(faceAlert, 'err', err?.message || 'Authorization failed. Please try again.');
                if (retryFaceBtn) retryFaceBtn.hidden = false;
                if (err?.retryAfter > 0) waitToRetry(err.retryAfter);
            }
        } finally {
            if (faceAttempt === attempt) faceAttempt = null;
            faceBusy = false;
        }
    }

    function stopOtpTimers() {
        clearInterval(otpExpireInterval);
        clearInterval(otpCooldownInterval);
        otpExpireInterval = otpCooldownInterval = null;
    }

    function startOtpTimers(expiresInSeconds, cooldownSeconds) {
        stopOtpTimers();
        otpExpiresAt = Date.now() + expiresInSeconds * 1000;
        otpCooldownUntil = Date.now() + cooldownSeconds * 1000;

        const tickExpiry = () => {
            const left = Math.max(0, Math.ceil((otpExpiresAt - Date.now()) / 1000));
            const mins = String(Math.floor(left / 60)).padStart(2, '0');
            const secs = String(left % 60).padStart(2, '0');
            if (otpExpiryText) otpExpiryText.textContent = left > 0 ? `Code expires in ${mins}:${secs}` : 'Expired OTP — request a new code.';
            if (left <= 0) clearInterval(otpExpireInterval);
        };
        const tickCooldown = () => {
            const left = Math.max(0, Math.ceil((otpCooldownUntil - Date.now()) / 1000));
            if (otpResendBtn) {
                otpResendBtn.disabled = left > 0;
                otpResendBtn.textContent = left > 0 ? `Resend Code (${left}s)` : 'Resend Code';
            }
            if (otpCooldownText) otpCooldownText.textContent = left > 0 ? `Resend available in ${left}s` : 'Ready to resend';
            if (left <= 0) clearInterval(otpCooldownInterval);
        };
        tickExpiry();
        tickCooldown();
        otpExpireInterval = setInterval(tickExpiry, 1000);
        otpCooldownInterval = setInterval(tickCooldown, 1000);
    }

    function openOtpScreen(channel) {
        activeChannel = channel;
        stopOtpTimers();
        setAlert(otpAlert, '', '');
        if (otpInput) otpInput.value = '';
        if (otpVerifySection) otpVerifySection.hidden = true;
        if (otpSendBtn) {
            otpSendBtn.hidden = false;
            otpSendBtn.disabled = false;
        }
        if (channel === 'sms') {
            if (otpHeading) otpHeading.textContent = 'Verify Your Mobile Number';
            if (otpSubtitle) otpSubtitle.textContent = `We will send a verification code to your registered mobile number ending in ${methodsState?.sms?.masked || '****'}.`;
        } else {
            if (otpHeading) otpHeading.textContent = 'Verify Your Email Address';
            if (otpSubtitle) otpSubtitle.textContent = `We will send a verification code to your registered email address: ${methodsState?.email?.masked || '***'}.`;
        }
        showScreen('otp');
    }

    async function requestOtp() {
        if (!activeChannel) return;
        setAlert(otpAlert, '', '');
        if (otpSendBtn) otpSendBtn.disabled = true;
        if (otpResendBtn) otpResendBtn.disabled = true;
        try {
            const { response, data } = await postJson(cfg.routes.otpSend, { channel: activeChannel });
            if (!response.ok || !data.success) {
                setAlert(otpAlert, 'err', data.message || 'Verification service unavailable.');
                if (data.cooldown_remaining > 0) {
                    if (otpVerifySection) otpVerifySection.hidden = false;
                    if (otpSendBtn) otpSendBtn.hidden = true;
                    startOtpTimers((methodsState?.otp_expire_minutes || 5) * 60, data.cooldown_remaining);
                } else if (otpSendBtn) {
                    otpSendBtn.disabled = false;
                }
                return;
            }
            setAlert(otpAlert, 'ok', data.message);
            if (otpSendBtn) otpSendBtn.hidden = true;
            if (otpVerifySection) otpVerifySection.hidden = false;
            startOtpTimers(data.expires_in || 300, data.cooldown_seconds || 30);
            otpInput?.focus();
        } catch (err) {
            setAlert(otpAlert, 'err', err?.message || 'Network connection unavailable.');
            if (otpSendBtn) otpSendBtn.disabled = false;
        }
    }

    async function submitOtp() {
        if (!activeChannel) return;
        const code = (otpInput?.value || '').replace(/\D+/g, '').trim();
        if (code.length !== 6) {
            setAlert(otpAlert, 'err', 'Enter the 6-digit verification code.');
            otpInput?.focus();
            return;
        }
        setAlert(otpAlert, '', '');
        if (otpVerifyBtn) otpVerifyBtn.disabled = true;
        try {
            const { response, data } = await postJson(cfg.routes.otpVerify, { channel: activeChannel, otp: code });
            if (!response.ok || !data.success) {
                setAlert(otpAlert, 'err', data.message || 'Invalid OTP.');
                if (otpVerifyBtn) otpVerifyBtn.disabled = false;
                return;
            }
            stopOtpTimers();
            setAlert(otpAlert, 'ok', data.message || 'Authorization successful.');
            window.location.replace(data.redirect || cfg.routes.complete);
        } catch (err) {
            setAlert(otpAlert, 'err', err?.message || 'Network connection unavailable.');
            if (otpVerifyBtn) otpVerifyBtn.disabled = false;
        }
    }

    async function submitRecovery() {
        const code = (recoveryInput?.value || '').trim();
        if (!code) {
            setAlert(recoveryAlert, 'err', 'Enter one of your previously generated recovery codes.');
            recoveryInput?.focus();
            return;
        }
        setAlert(recoveryAlert, '', '');
        if (recoveryVerifyBtn) recoveryVerifyBtn.disabled = true;
        try {
            const { response, data } = await postJson(cfg.routes.recoveryVerify, { recovery_code: code });
            if (!response.ok || !data.success) {
                setAlert(recoveryAlert, 'err', data.message || 'Recovery code invalid.');
                if (recoveryVerifyBtn) recoveryVerifyBtn.disabled = false;
                return;
            }
            setAlert(recoveryAlert, 'ok', data.message || 'Recovery code successfully accepted.');
            window.location.replace(data.redirect || cfg.routes.complete);
        } catch (err) {
            setAlert(recoveryAlert, 'err', err?.message || 'Network connection unavailable.');
            if (recoveryVerifyBtn) recoveryVerifyBtn.disabled = false;
        }
    }

    btnContinueFace?.addEventListener('click', startFaceVerification);
    retryFaceBtn?.addEventListener('click', startFaceVerification);
    btnSelectSms?.addEventListener('click', () => openOtpScreen('sms'));
    btnSelectEmail?.addEventListener('click', () => openOtpScreen('email'));
    btnSelectRecovery?.addEventListener('click', () => {
        setAlert(recoveryAlert, '', '');
        if (recoveryInput) recoveryInput.value = '';
        showScreen('recovery');
        recoveryInput?.focus();
    });
    otpSendBtn?.addEventListener('click', requestOtp);
    otpResendBtn?.addEventListener('click', requestOtp);
    otpVerifyBtn?.addEventListener('click', submitOtp);
    otpInput?.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); submitOtp(); } });
    recoveryVerifyBtn?.addEventListener('click', submitRecovery);
    recoveryInput?.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); submitRecovery(); } });

    document.querySelectorAll('[data-da-back-methods]').forEach(btn => {
        btn.addEventListener('click', () => {
            stopOtpTimers();
            showScreen('methods');
        });
    });

    window.addEventListener('pagehide', () => {
        stopFaceCamera();
        stopOtpTimers();
    });

    if (cfg.faceVerified && methodsState) {
        renderMethods(methodsState);
        setAlert(methodAlert, 'ok', 'Face Verification Successful — Your identity has been successfully verified. Complete one additional security verification to authorize this device.');
        showScreen('methods');
    } else {
        showScreen('intro');
        if (cfg.faceReady && cfg.faceGuidanceUrl) {
            const warm = () => loadGuidance().then(mod => mod?.warmupDetector?.()).catch(() => {});
            if (typeof window.requestIdleCallback === 'function') window.requestIdleCallback(warm, { timeout: 1500 });
            else setTimeout(warm, 150);
        }
    }
})();
