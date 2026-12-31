const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// The check-in page with the real device rules, on phones that differ only in what Android reports.
const read = file => fs.readFileSync(path.join(__dirname, '../../public/js', file), 'utf8');

async function openStep({ native, strong = true, face = false, finger = true, rules = {} }) {
    const elements = {};
    const element = id => elements[id] ??= {
        id, value: '', textContent: '', innerHTML: '', className: '', style: {}, dataset: {}, hidden: false,
        classList: { toggle() {}, add() {}, remove() {} },
        setAttribute() {}, addEventListener() {}, querySelectorAll: () => [],
        replaceChildren() { this.textContent = ''; },
        appendChild(child) { this.textContent += child.textContent || ''; },
    };
    const requests = [];
    const bridge = new EventTarget();
    bridge.postMessage = message => requests.push(JSON.parse(message));
    const box = {
        console: { log() {}, debug() {}, warn() {}, error() {} }, isSecureContext: true,
        setTimeout, clearTimeout, AbortController, DOMException, atob, btoa, performance,
        navigator: { userAgent: 'Mozilla/5.0 (Linux; Android 16) Chrome/140' },
        addEventListener() {}, localStorage: { getItem: () => null, setItem() {} },
        document: {
            readyState: 'loading', getElementById: element, querySelector: () => null, querySelectorAll: () => [], addEventListener() {},
            createElement: () => ({ style: {}, textContent: '', setAttribute() {} }),
            createTextNode: text => ({ textContent: String(text) }),
        },
        fetch: async () => ({ ok: true, json: async () => ({ success: true, challenge: 'Bwg', rpId: 'school.example', allowCredentials: [{ id: 'AQI' }] }) }),
        __QR_VERIFY_CONFIG__: { qrToken: 'token', hasFingerprint: finger, hasFaceMethod: face, activeMethod: 'fingerprint', pageStatus: 'ready', ...rules },
    };
    if (native) {
        box.AttendancePasskey = bridge;
        box.AndroidDeviceBridge = {
            isNativeApp: () => true,
            matchesLocalPasskey: () => true,
            getBiometricCapabilities: () => JSON.stringify({ hardware_present: true, has_enrolled_biometrics: true, biometric_strength: strong ? 'STRONG_CLASS_3' : 'WEAK_CLASS_2' }),
            getFingerprintDiagnostics: () => JSON.stringify({ platform: 'android-apk', fingerprint: {
                hardware: { status: 'available', multiBiometricHardware: true },
                enrollment: { status: 'enrolled' },
                authentication: { status: 'general-only', mode: 'general', modalityEvidence: 'android_multi_biometric_cannot_guarantee_fingerprint' },
            } }),
        };
    }
    box.window = box;
    vm.createContext(box);
    vm.runInContext(read('device-passkey-capabilities.js'), box);
    vm.runInContext(read('qr-verify.js'), box);
    await box.showFingerprintReady();
    return { box, elements, requests };
}

test('a phone with face unlock and a fingerprint can check in from the app', async () => {
    const page = await openStep({ native: true });

    assert.equal(page.elements.vTitle.textContent, 'Ready for Fingerprint Verification');
    assert.equal(page.elements.vSub.textContent, 'Tap the button below, then follow the prompt on your phone.');
    assert.equal(page.elements.retryFpBtn.style.display, 'flex');
    assert.equal(page.requests.length, 0, 'nothing opens before the student taps');

    page.elements.retryFpBtn.onclick();
    await new Promise(resolve => setTimeout(resolve, 50));
    assert.equal(page.requests.length, 1);
    assert.equal(page.requests[0].type, 'get');
    assert.equal(page.requests[0].publicKey.userVerification, 'required');
    assert.notEqual(page.requests[0].authenticationMethod, 'fingerprint', 'the app must not be told this is fingerprint-only');
    page.box.fingerprintController?.abort();
});

test('a phone with only a weak biometric is still refused, and is not sent to a face check it cannot open', async () => {
    const page = await openStep({ native: true, strong: false });

    assert.notEqual(page.elements.retryFpBtn.style.display, 'flex');
    assert.doesNotMatch(page.elements.vTitle.textContent, /Ready/);
    const shown = Object.values(page.elements).map(item => item.textContent).join(' ');
    assert.doesNotMatch(shown, /Use Face Verification|Tap Face above/);
});

test('a way that is not saved yet shows how to set it up, and going back works', async () => {
    const fingerOnly = await openStep({ native: true });
    fingerOnly.box.switchMethod('face');
    assert.equal(fingerOnly.elements.vTitle.textContent, 'No face saved yet');
    assert.equal(fingerOnly.elements.faceSetupOption.style.display, 'block');
    assert.equal(fingerOnly.elements.retryFpBtn.style.display, 'none');
    fingerOnly.box.switchMethod('fingerprint');
    await new Promise(resolve => setTimeout(resolve, 20));
    assert.equal(fingerOnly.elements.faceSetupOption.style.display, 'none');
    assert.equal(fingerOnly.elements.retryFpBtn.style.display, 'flex');

    const faceOnly = await openStep({ native: true, face: true, finger: false });
    faceOnly.box.switchMethod('fingerprint');
    assert.equal(faceOnly.elements.vTitle.textContent, 'No fingerprint saved yet');
    assert.equal(faceOnly.elements.fingerprintSetupOption.style.display, 'block');
    assert.equal(faceOnly.requests.length, 0, 'no fingerprint prompt opens');
    faceOnly.box.switchMethod('face');
    assert.equal(faceOnly.elements.fingerprintSetupOption.style.display, 'none');
    assert.equal(faceOnly.elements.faceScanArea.style.display, 'block');
});

test('a student with a saved face is told when the fingerprint is not enough', async () => {
    const rules = { fingerprintAppOnly: true, fingerprintAppOnlyText: 'Use the Android app', fingerprintFaceReason: null };
    const app = await openStep({ native: true, face: true, rules });
    assert.equal(app.elements.vTitle.textContent, 'Ready for Fingerprint Verification');

    const browser = await openStep({ native: false, face: true, rules });
    assert.equal(browser.elements.vTitle.textContent, 'Fingerprint works in the app');
    assert.equal(browser.elements.vSub.textContent, 'Use the Android app');

    const surprise = await openStep({ native: true, face: true, rules: { ...rules, fingerprintFaceReason: 'Surprise' } });
    assert.equal(surprise.elements.vTitle.textContent, 'Show your face this time');
    assert.equal(surprise.requests.length, 0, 'no fingerprint prompt opens');
    surprise.elements.retryFpBtn.onclick();
    assert.equal(surprise.elements.faceScanArea.style.display, 'block');
    assert.equal(surprise.elements.retryFpBtn.style.display, 'none');
});

test('the app keeps asking Android for a strong biometric only, never the screen lock', () => {
    const app = fs.readFileSync(path.join(__dirname, '../../apps/android_app/app/src/main/java/com/school/attendance/MainActivity.java'), 'utf8');
    assert.match(app, /setAllowedAuthenticators\(BiometricManager\.Authenticators\.BIOMETRIC_STRONG\)/);
    assert.doesNotMatch(app, /setAllowedAuthenticators\([^)]*DEVICE_CREDENTIAL/);
});
