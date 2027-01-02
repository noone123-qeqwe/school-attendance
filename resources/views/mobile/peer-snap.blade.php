@extends('layouts.app')

@section('page-title', 'Peer Check-in')

@section('content')
<div class="peer-page">
    <header class="peer-heading">
        <h1>Check in for a Classmate</h1>
        <p>Help a classmate who is here but cannot use their own phone. You must already be checked in and inside the classroom.</p>
    </header>

    <section class="peer-card" id="peerFormCard">
        <form id="peerStartForm" novalidate>
            <div class="peer-step"><span>1</span><div><strong>Choose your class</strong><small>Only eligible live sessions appear here.</small></div></div>
            <label for="peerSession">Active attendance session</label>
            <select id="peerSession" required><option value="">Loading sessions…</option></select>
            <div class="peer-step peer-step-second"><span>2</span><div><strong>Pass the phone to your classmate</strong><small>They enter their own student number privately.</small></div></div>
            <label for="peerStudent">Student number</label>
            <input id="peerStudent" type="text" autocomplete="off" autocapitalize="characters" maxlength="40" placeholder="Enter student number" required>
            <button id="peerStart" type="submit" class="peer-primary" disabled>Continue to camera <i class="bi bi-arrow-right"></i></button>
        </form>
        <p id="peerFormMessage" class="peer-form-message" role="status" aria-live="polite">Loading available sessions…</p>
        <button id="peerRetrySessions" type="button" class="peer-secondary" hidden>Refresh available sessions</button>
    </section>

    <section class="peer-card peer-camera-card" id="peerCameraCard" hidden>
        <div class="peer-camera-top"><span class="peer-live-dot"></span><span>Live camera</span><span id="peerCountdown" class="peer-countdown"></span></div>
        <div class="peer-viewport">
            {{-- The empty poster hides Android's grey play icon while the camera is off. --}}
                <video id="peerVideo" poster="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7" autoplay muted playsinline aria-label="Live front camera preview"></video>
            <div class="peer-oval" aria-hidden="true"></div>
        </div>
        <p class="peer-camera-note" id="peerGuidance" role="status" aria-live="polite">Keep one face in view. Look directly at the camera.</p>
        @include('partials.camera-light-controls', ['cameraLightId' => 'peerFaceLight'])
        <div class="peer-challenge" id="peerChallenge" hidden></div>
        <button id="peerCapture" type="button" class="peer-primary" disabled>Begin live challenge</button>
        <button id="peerCancel" type="button" class="peer-secondary">Cancel and release camera</button>
    </section>

    <section id="peerResult" class="peer-card peer-result" role="status" aria-live="polite" tabindex="-1" hidden></section>
    <p class="peer-privacy"><i class="bi bi-shield-lock"></i> We compare live samples with the classmate’s enrollment. One encrypted check-in photo may be kept for the teacher to review. Ask your teacher for manual attendance if needed.</p>
</div>

<style>
.peer-page{max-width:720px;margin:0 auto;padding:8px 0 48px;color:var(--sf-text)}
.peer-heading{margin-bottom:18px}
.peer-heading h1{font-size:1.25rem;font-weight:700;letter-spacing:-.025em;line-height:1.2;margin:0 0 6px;color:var(--sf-text)}
.peer-heading p{color:var(--sf-text-secondary);font-size:0.8125rem;line-height:1.5;max-width:60ch;margin:0}
.peer-card{background:var(--sf-surface);border:1px solid var(--sf-border);border-radius:14px;padding:18px;margin-bottom:14px;min-width:0;overflow-wrap:anywhere}
.peer-step{display:flex;gap:12px;align-items:center;margin-bottom:14px}
.peer-step>span{width:28px;height:28px;display:grid;place-items:center;border-radius:8px;background:var(--sf-brand-soft);border:1px solid var(--sf-border-accent);color:var(--sf-rose);font-weight:700;font-size:0.78125rem;flex:none}
.peer-step strong{display:block;font-size:0.84375rem;color:var(--sf-text)}
.peer-step small{display:block;color:var(--sf-text-muted);margin-top:2px;font-size:0.75rem}
.peer-step-second{margin-top:18px;padding-top:16px;border-top:1px solid var(--sf-border)}
.peer-card label{display:block;font-size:0.75rem;font-weight:600;color:var(--sf-text-secondary);margin-bottom:6px}
.peer-card select,.peer-card input{width:100%;min-height:44px;background:var(--sf-input-bg);color:var(--sf-text);border:1px solid var(--sf-border-strong);border-radius:9px;padding:9px 12px;font-size:1rem}
.peer-card select:focus,.peer-card input:focus{outline:none;border-color:var(--sf-rose);box-shadow:0 0 0 3px var(--sf-brand-soft)}
.peer-primary,.peer-secondary{min-height:42px;width:100%;border:1px solid transparent;border-radius:9px;font-weight:600;padding:10px 16px;font-size:0.8125rem;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:8px;transition:background-color .15s ease,border-color .15s ease}
.peer-primary{margin-top:16px;background:var(--sf-brand);border-color:rgba(216, 190, 196, 0.35);color:#FFFFFF}
.peer-primary:hover:not(:disabled){background:var(--sf-brand-hover)}
.peer-primary:disabled{opacity:.45;cursor:not-allowed}
.peer-secondary{margin-top:8px;background:var(--sf-surface-2);color:var(--sf-text);border-color:var(--sf-border-strong)}
.peer-secondary:hover:not(:disabled){background:var(--sf-surface-3)}
.peer-form-message{min-height:1.5em;margin:12px 0 0;color:var(--sf-text-secondary);font-size:0.75rem;line-height:1.45}
.peer-camera-top{display:flex;align-items:center;gap:8px;font-size:0.75rem;text-transform:uppercase;letter-spacing:.08em;font-weight:600;margin-bottom:12px;color:var(--sf-text-secondary)}
.peer-live-dot{width:8px;height:8px;border-radius:50%;background:var(--sf-emerald)}
.peer-countdown{margin-left:auto;color:var(--sf-rose);font-family:var(--sf-font-mono);font-variant-numeric:tabular-nums}
.peer-viewport{position:relative;overflow:hidden;border-radius:14px;background:#080406;border:1px solid var(--sf-border-strong);aspect-ratio:4/5;max-height:calc(var(--oc-usable-h, 100svh) * 0.54)}
.peer-viewport video{width:100%;height:100%;object-fit:contain;transform:scaleX(-1)}
.peer-oval{position:absolute;inset:0;margin:auto;border:3px solid var(--sf-rose-bright);border-radius:50%;box-shadow:0 0 0 999px rgba(11,4,6,.52);pointer-events:none}
.peer-camera-note{text-align:center;color:var(--sf-text-secondary);font-size:0.78125rem;line-height:1.45;margin:14px 0 0}
.peer-challenge{margin-top:14px;border:1px solid var(--sf-border-accent);background:var(--sf-brand-soft);border-radius:10px;padding:12px 14px;text-align:center;font-size:0.84375rem;font-weight:700;color:var(--sf-text)}
.peer-result h2{font-size:1rem;font-weight:700;margin:0 0 6px;color:var(--sf-text)}
.peer-result p{margin:0;color:var(--sf-text-secondary);font-size:0.78125rem;line-height:1.5}
.peer-result.success{border-color:var(--sf-emerald-border)}
.peer-result.error{border-color:var(--sf-danger-border)}
.peer-privacy{display:flex;gap:8px;align-items:flex-start;font-size:0.75rem;line-height:1.5;color:var(--sf-text-muted);padding:0 4px}
@media(min-width:700px){.peer-card{padding:22px}.peer-viewport{aspect-ratio:4/3;max-height:500px}}
</style>
@endsection

@push('scripts')
@include('partials.face-camera-capture-script')
<script @cspNonce>
(() => {
    const $ = id => document.getElementById(id);
    const sessionSelect = $('peerSession'), studentInput = $('peerStudent');
    const formCard = $('peerFormCard'), cameraCard = $('peerCameraCard'), result = $('peerResult');
    const video = $('peerVideo'), guidance = $('peerGuidance'), captureButton = $('peerCapture');
    const peerOval = document.querySelector('.peer-viewport .peer-oval');
    const lighting = window.CameraLighting?.mount($('peerFaceLight'));
    const challengeBox = $('peerChallenge'), countdown = $('peerCountdown');
    const startButton = $('peerStart'), retrySessionsButton = $('peerRetrySessions'), formMessage = $('peerFormMessage');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const startUrl = @json(route('peer-snap.start'));
    const confirmUrl = @json(route('peer-snap.confirm'));
    const sessionsUrl = @json(route('peer-snap.sessions'));
    const transitions = {
        IDLE:['IDENTIFYING'], IDENTIFYING:['CAMERA_STARTING','FAILED','LOCKED','EXPIRED','IDLE'],
        CAMERA_STARTING:['FACE_SEARCH','FAILED','EXPIRED','IDLE'], FACE_SEARCH:['LIVENESS_CHECK','FAILED','EXPIRED','IDLE'],
        LIVENESS_CHECK:['MATCHING','FAILED','EXPIRED','IDLE'], MATCHING:['SUCCESS','FAILED','LOCKED','EXPIRED','IDLE'],
        SUCCESS:['IDLE'], FAILED:['IDLE'], LOCKED:['IDLE'], EXPIRED:['IDLE']
    };
    const defaultGuidance = 'Keep one face in view. Look directly at the camera.';
    const pendingKey = 'peer-snap-pending-confirmation';
    let state = 'IDLE', stream = null, ticket = null, timer = null, detector = null, flowId = 0, sessionLoadId = 0;
    let cameraInitMs;
    let captureAttempt = null;
    const isCurrent = id => id === flowId;
    function setState(next) { if (!transitions[state]?.includes(next)) throw new Error('Invalid verification state'); state = next; }
    function markPending(value) { try { if (value) sessionStorage.setItem(pendingKey, '1'); else sessionStorage.removeItem(pendingKey); } catch (_) { /* Storage may be unavailable in private browsing. */ } }
    function wasPending() { try { return sessionStorage.getItem(pendingKey) === '1'; } catch (_) { return false; } }
    function updateStartAvailability() { startButton.disabled = state !== 'IDLE' || !sessionSelect.value || !studentInput.value.trim(); }
    function stopCamera() {
        captureAttempt?.abort();
        captureAttempt = null;
        lighting?.stop();
        const active = stream;
        stream = null;
        video.pause?.();
        video.srcObject = null;
        if (active) active.getTracks().forEach(track => track.stop());
    }
    function showResult(title, message, type) {
        result.className = `peer-card peer-result ${type}`;
        result.replaceChildren();
        const h = document.createElement('h2'), p = document.createElement('p');
        h.textContent = title; p.textContent = message; result.append(h, p); result.hidden = false;
        result.focus?.();
    }
    function reset() {
        flowId++;
        stopCamera();
        clearInterval(timer); timer = null;
        ticket = null; detector = null;
        cameraCard.hidden = true; formCard.hidden = false;
        sessionSelect.disabled = false; studentInput.disabled = false;
        captureButton.disabled = false; captureButton.textContent = 'Begin live challenge'; challengeBox.hidden = true; challengeBox.textContent = '';
        countdown.textContent = ''; guidance.textContent = defaultGuidance;
        if (peerOval) delete peerOval.dataset.state;
        if (state !== 'IDLE') setState('IDLE');
        updateStartAvailability();
    }
    function fail(message, status) {
        if (state === 'IDLE') return;
        if (state !== 'FAILED' && state !== 'LOCKED' && state !== 'EXPIRED') setState(status === 429 ? 'LOCKED' : status === 410 ? 'EXPIRED' : 'FAILED');
        reset();
        formMessage.textContent = 'You can retry this classmate or ask your teacher for a manual attendance check.';
        showResult(status === 429 ? 'Temporarily locked' : status === 410 ? 'Session expired' : 'Verification could not finish', message, 'error');
    }
    function cameraError(error) {
        if (['NotAllowedError', 'PermissionDeniedError', 'SecurityError'].includes(error.name)) return 'Camera access was denied. Allow it in browser settings and retry, or ask your teacher for a manual attendance check.';
        if (['NotFoundError', 'DevicesNotFoundError'].includes(error.name)) return 'No camera is available. Ask your teacher for a manual attendance check.';
        if (['NotReadableError', 'TrackStartError', 'AbortError'].includes(error.name)) return 'The camera could not start or stopped working. Close other camera apps, then retry.';
        if (['OverconstrainedError', 'ConstraintNotSatisfiedError'].includes(error.name)) return 'This camera cannot use the requested settings. Try another browser or ask your teacher for help.';
        return error.message || 'The camera could not start. Retry or ask your teacher for help.';
    }
    async function jsonResponse(response) {
        const body = await response.json().catch(() => ({}));
        if (!response.ok) {
            const serverMessage = typeof body.message === 'string' ? body.message : '';
            const error = new Error(serverMessage || 'Request failed. Please try again.');
            error.status = response.status;
            error.errorType = body.error_type || body.error || null;
            error.serverMessage = serverMessage;
            throw error;
        }
        return body;
    }
    async function loadSessions() {
        const id = ++sessionLoadId, selected = sessionSelect.value;
        retrySessionsButton.hidden = true; retrySessionsButton.disabled = true;
        sessionSelect.disabled = true; startButton.disabled = true;
        formMessage.textContent = 'Checking available sessions…';
        try {
            const body = await jsonResponse(await fetch(sessionsUrl, {headers:{Accept:'application/json'}, credentials:'same-origin'}));
            if (id !== sessionLoadId) return;
            sessionSelect.replaceChildren();
            if (!body.available) { sessionSelect.add(new Option('Peer verification is not available yet', '')); formMessage.textContent = 'Ask your teacher for a manual attendance check.'; retrySessionsButton.hidden = false; return; }
            if (!Array.isArray(body.sessions) || !body.sessions.length) { sessionSelect.add(new Option('No eligible active class sessions', '')); formMessage.textContent = 'No class is available right now. Refresh or ask your teacher for help.'; retrySessionsButton.hidden = false; return; }
            sessionSelect.add(new Option('Choose a session', ''));
            body.sessions.forEach(s => sessionSelect.add(new Option(`${s.subject_code} · ${s.subject_name || 'Class'} · ${s.remaining_vouches} remaining`, s.id)));
            if (body.sessions.some(s => String(s.id) === selected)) sessionSelect.value = selected;
            formMessage.textContent = 'Have the classmate enter their own student number before starting.';
        } catch (error) {
            if (id !== sessionLoadId) return;
            let message = 'Could not connect to load classes. Check your connection, then refresh the list.';
            if (error.errorType === 'device_mismatch') {
                message = error.serverMessage || 'Use your registered device to continue, or ask your teacher to reset the device binding.';
            } else if (error.status === 401) {
                message = 'Your sign-in has expired. Sign in again, then return to this page.';
            } else if (error.status === 403) {
                message = error.serverMessage || 'Peer verification is unavailable for this account or device. Ask your teacher for help.';
            } else if (error.status === 429) {
                message = 'Too many refresh requests. Wait a moment, then try again.';
            } else if (error.status >= 500) {
                message = 'The server could not load classes. Please try again shortly or ask your teacher for help.';
            } else if (error.status) {
                message = error.message;
            }
            sessionSelect.replaceChildren(new Option(message, ''));
            formMessage.textContent = message;
            retrySessionsButton.hidden = error.status === 401 || error.errorType === 'device_mismatch';
        } finally {
            if (id === sessionLoadId) { sessionSelect.disabled = state !== 'IDLE'; retrySessionsButton.disabled = false; updateStartAvailability(); }
        }
    }
    async function start() {
        if (state !== 'IDLE' || !sessionSelect.value || !studentInput.value.trim()) return;
        if (window.isSecureContext === false || !navigator.mediaDevices?.getUserMedia) {
            showResult('Camera unavailable', 'Use an updated browser over HTTPS, or ask your teacher for a manual attendance check.', 'error');
            return;
        }
        const id = ++flowId;
        const sessionId = Number(sessionSelect.value), studentNumber = studentInput.value.trim();
        markPending(false);
        result.hidden = true; setState('IDENTIFYING'); updateStartAvailability();
        sessionSelect.disabled = true; studentInput.disabled = true;
        formMessage.textContent = 'Checking classmate eligibility…';
        try {
            const newTicket = await jsonResponse(await fetch(startUrl, {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/json','X-CSRF-TOKEN':csrf,Accept:'application/json'}, body:JSON.stringify({session_id:sessionId,student_number:studentNumber})}));
            if (!isCurrent(id)) return;
            if (!newTicket.verification_id || !newTicket.nonce || !Number.isFinite(Date.parse(newTicket.expires_at))) throw new Error('The verification session could not start. Please try again.');
            ticket = newTicket;
            setState('CAMERA_STARTING');
            formMessage.textContent = 'Allow camera access when your browser asks.';
            timer = setInterval(() => {
                if (!isCurrent(id) || !ticket) return;
                const seconds = Math.max(0, Math.ceil((Date.parse(ticket.expires_at) - Date.now()) / 1000));
                countdown.textContent = seconds ? `${seconds}s left` : 'Finalizing…';
                if (!seconds && ['CAMERA_STARTING', 'FACE_SEARCH', 'LIVENESS_CHECK'].includes(state)) fail('The verification window ended. Start again.', 410);
            }, 500);
            const frontGuidanceReady = ticket.challenge === 'front'
                ? import(@json(Vite::asset('resources/js/attendance-face-guidance.js'))).then(async mod => ({
                    mod,
                    model: await mod.acquireDetector(),
                }))
                : null;
            frontGuidanceReady?.catch(() => {});
            const cameraStartedAt = performance.now();
            const newStream = await window.FaceCameraCapture.open();
            cameraInitMs = performance.now() - cameraStartedAt;
            if (!isCurrent(id)) { newStream.getTracks().forEach(track => track.stop()); return; }
            stream = newStream;
            const videoTrack = newStream.getVideoTracks?.()[0] || newStream.getTracks()[0];
            if (!videoTrack || videoTrack.readyState === 'ended') throw new Error('The camera stopped before the preview opened. Try again.');
            videoTrack.addEventListener?.('ended', () => {
                if (stream === newStream && isCurrent(id)) fail('The camera stopped. Reconnect it and start again.', null);
            }, {once:true});
            formCard.hidden = true; cameraCard.hidden = false;
            video.srcObject = stream;
            await Promise.all([video.play(), window.FaceCameraCapture.requestContinuousAutofocus(videoTrack)]);
            if (!isCurrent(id)) return;
            lighting?.start(newStream, { video, stage: video?.parentElement });
            if (ticket.challenge === 'front') {
                setState('FACE_SEARCH');
                challengeBox.hidden = false;
                challengeBox.textContent = 'Look straight at the camera.';
                captureButton.textContent = 'Capturing samples…';
                await capture(frontGuidanceReady);
                return;
            }
            try { detector = 'FaceDetector' in window ? new FaceDetector({fastMode:true,maxDetectedFaces:3}) : null; }
            catch { detector = null; }
            challengeBox.textContent = {blink_twice:'Blink twice while looking at the camera',turn_left:'Turn your head slightly left, then face forward',turn_right:'Turn your head slightly right, then face forward'}[ticket.challenge] || 'Follow the on-screen challenge';
            challengeBox.hidden = false; captureButton.disabled = false; setState('FACE_SEARCH');
            guidance.textContent = defaultGuidance;
        } catch (error) { if (isCurrent(id)) fail(error.status ? error.message : cameraError(error), error.status); }
        finally { if (isCurrent(id)) updateStartAvailability(); }
    }
    async function captureFrame(canvas, context) {
        if (!video.videoWidth || !video.videoHeight) throw new Error('Camera is still starting. Wait a moment and try again.');
        const height = Math.round(480 * video.videoHeight / video.videoWidth);
        if (canvas.width !== 480 || canvas.height !== height) { canvas.width = 480; canvas.height = height; }
        context.drawImage(video, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise(resolve => canvas.toBlob(resolve,'image/jpeg',.72));
        if (!blob) throw new Error('Camera frame could not be captured.');
        if (blob.size > 350 * 1024) throw new Error('Camera image is too large. Improve lighting and try again.');
        return blob;
    }
    async function capture(preloadedGuidance = null) {
        if (state !== 'FACE_SEARCH' || !ticket) return;
        const id = flowId;
        captureButton.disabled = true;
        lighting?.lock(true);
        const canvas = document.createElement('canvas'), context = canvas.getContext?.('2d', { willReadFrequently: true });
        try {
            if (lighting) await lighting.settle();
            if (!isCurrent(id)) return;
            if (!context || typeof canvas.toBlob !== 'function') { const error = new Error('This browser cannot capture camera frames. Try an updated browser or ask your teacher for help.'); error.fatal = true; throw error; }
            const data = new FormData(); data.append('verification_id',ticket.verification_id); data.append('nonce',ticket.nonce);
            if (ticket.challenge === 'front') {
                setState('LIVENESS_CHECK');
                guidance.textContent = 'Preparing face detection…';
                captureAttempt = new AbortController();
                const { signal } = captureAttempt;
                const { mod, model } = preloadedGuidance
                    ? await preloadedGuidance
                    : await import(@json(Vite::asset('resources/js/attendance-face-guidance.js'))).then(async loaded => ({
                        mod: loaded,
                        model: await loaded.acquireDetector(),
                    }));
                if (!isCurrent(id)) return;
                const samples = await mod.captureSequence({
                    video, canvas, detector: model, signal, asBlobs: true, cameraInitMs,
                    controlsAfter: video.parentElement, lighting,
                    livenessMode: true, quickCapture: true, allowManual: false, confirmReview: false,
                    expiresIn: (Date.parse(ticket.expires_at) - Date.now()) / 1000,
                    onGuide: (message, visualState) => {
                        guidance.textContent = message;
                        if (peerOval) {
                            peerOval.dataset.state = (visualState === 'valid' || visualState === 'detected' || visualState === 'review')
                                ? 'valid' : (visualState === 'adjust' ? 'adjust' : 'invalid');
                        }
                    },
                    onProgress: count => {
                        challengeBox.textContent = count + ' of 5 samples captured';
                        if (peerOval && count >= 5) peerOval.dataset.state = 'complete';
                    },
                });
                samples.forEach((frame, i) => data.append('frames[' + i + ']', frame, 'sample.jpg'));
            } else {
                // Preserve the configured external verifier's challenge contract.
                if (detector) {
                    let faces = null;
                    try { faces = await detector.detect(video); } catch (_) { detector = null; }
                    if (!isCurrent(id)) return;
                    if (faces) {
                        if (faces.length !== 1) throw new Error(faces.length ? 'Multiple faces detected. Keep only one person in view.' : 'No face detected. Move into the oval.');
                        const box = faces[0].boundingBox;
                        const ratio = box.width / video.videoWidth;
                        if (ratio < .17) throw new Error('Face is too far away. Move closer.');
                        if (ratio > .75) throw new Error('Face is too close. Move back.');
                        if (box.x < 0 || box.x + box.width > video.videoWidth) throw new Error('Keep your whole face inside the frame.');
                    }
                }
                if (Date.parse(ticket.expires_at) <= Date.now()) { const error = new Error('The verification window ended. Start again.'); error.status = 410; throw error; }
                setState('LIVENESS_CHECK'); guidance.textContent = 'Perform the challenge now. Hold the phone still while five live frames are captured.';
                await new Promise(resolve => setTimeout(resolve, 600));
                for (let i=0;i<5;i++) { if (!isCurrent(id)) return; guidance.textContent = `Live challenge running · frame ${i+1} of 5`; const frame = await captureFrame(canvas, context); if (!isCurrent(id)) return; data.append(`frames[${i}]`,frame,`frame-${i}.jpg`); if (i<4) await new Promise(resolve => setTimeout(resolve,650)); }
            }
            if (!isCurrent(id)) return;
            setState('MATCHING'); guidance.textContent = 'Checking liveness and identity…';
            captureButton.textContent = 'Verifying identity…';
            stopCamera();
            markPending(true);
            const submission = new AbortController();
            const timeout = setTimeout(() => submission.abort(), 35000);
            let body;
            try {
                const response = await fetch(confirmUrl, {
                    method: 'POST', credentials: 'same-origin', signal: submission.signal,
                    headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }, body: data,
                });
                if (!response.ok && response.status < 500) markPending(false);
                body = await jsonResponse(response);
            } finally {
                clearTimeout(timeout);
            }
            if (body.status !== 'Present' || !Number.isSafeInteger(Number(body.attendance_id))) throw new Error('The server did not confirm attendance. Ask your teacher to check the result.');
            markPending(false);
            if (!isCurrent(id)) return;
            setState('SUCCESS'); studentInput.value = ''; reset();
            showResult('Identity verified', `Attendance recorded for ${body.student_name}. The phone is ready for the next classmate.`, 'success');
            await loadSessions();
        } catch (error) {
            if (!isCurrent(id)) return;
            if (state === 'FACE_SEARCH' && !error.status && !error.fatal) { guidance.textContent = error.message; captureButton.disabled = false; return; }
            const uncertain = state === 'MATCHING' && (!error.status || error.status >= 500);
            fail(uncertain ? 'The final result could not be confirmed. Ask your teacher to check attendance before trying this classmate again.' : (error.message || 'Verification failed. Please try again.'), error.status);
        } finally { lighting?.lock(false); canvas.width = 0; canvas.height = 0; }
    }
    $('peerStartForm').addEventListener('submit', e => { e.preventDefault(); start(); });
    retrySessionsButton.addEventListener('click',loadSessions);
    sessionSelect.addEventListener('change',updateStartAvailability);
    studentInput.addEventListener('input',updateStartAvailability);
    captureButton.addEventListener('click',() => capture());
    $('peerCancel').addEventListener('click',() => { reset(); result.hidden = true; });
    let interruptedOnPagehide = false;
    window.addEventListener('pagehide',() => { interruptedOnPagehide = state === 'MATCHING'; reset(); });
    window.addEventListener('pageshow',() => {
        if (!interruptedOnPagehide) return;
        interruptedOnPagehide = false; markPending(false);
        showResult('Check the previous result', 'The page was left after a check-in was submitted. Ask your teacher to check attendance before trying that classmate again.', 'error');
        loadSessions();
    });
    document.addEventListener('visibilitychange',() => { if (document.hidden && state !== 'IDLE' && state !== 'MATCHING') { reset(); showResult('Verification paused', 'The camera was released when you left this page. Start again to continue.', 'error'); } });
    window.addEventListener('online',() => { if (state === 'IDLE') loadSessions(); });
    if (wasPending()) { markPending(false); showResult('Check the previous result', 'A previous check-in was interrupted after submission. Ask your teacher to check attendance before trying that classmate again.', 'error'); }
    loadSessions();
})();
</script>
@endpush
