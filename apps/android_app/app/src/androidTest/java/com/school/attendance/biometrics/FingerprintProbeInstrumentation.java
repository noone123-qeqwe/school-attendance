package com.school.attendance.biometrics;

import android.app.Activity;
import android.app.Instrumentation;
import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.hardware.fingerprint.FingerprintManager;
import android.os.Build;
import android.os.Bundle;
import android.os.CancellationSignal;
import android.os.Handler;
import android.os.Looper;
import android.security.keystore.KeyGenParameterSpec;
import android.security.keystore.KeyProperties;
import com.school.attendance.MainActivity;
import com.school.attendance.biometrics.enrollment.AndroidFingerprintCapabilities;
import com.school.attendance.biometrics.enrollment.AndroidFingerprintVerifier;
import com.school.attendance.biometrics.enrollment.EnrollmentErrorCode;
import org.json.JSONObject;

import java.security.KeyPair;
import java.security.KeyPairGenerator;
import java.security.KeyStore;
import java.security.Signature;
import java.security.spec.ECGenParameterSpec;
import java.util.UUID;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicReference;

/** Device checks. Authentication is opt-in and uses a disposable, policy-checked key. */
@SuppressWarnings("deprecation")
public final class FingerprintProbeInstrumentation extends Instrumentation {
    private boolean authenticate;
    @Override public void onCreate(Bundle arguments) {
        super.onCreate(arguments);
        authenticate = arguments != null && "true".equals(arguments.getString("authenticate"));
        start();
    }
    @Override public void onStart() {
        Bundle result = new Bundle();
        try {
            Context context = getTargetContext();
            JSONObject report = AndroidFingerprintCapabilities.diagnostic(context);
            JSONObject fp = report.getJSONObject("fingerprint");
            JSONObject hardware = fp.getJSONObject("hardware");
            JSONObject enrollment = fp.getJSONObject("enrollment");
            JSONObject auth = fp.getJSONObject("authentication");
            boolean feature = context.getPackageManager().hasSystemFeature(PackageManager.FEATURE_FINGERPRINT);
            FingerprintManager manager = context.getSystemService(FingerprintManager.class);
            boolean detected = manager != null && manager.isHardwareDetected();
            if ((feature || detected) && !"available".equals(hardware.getString("status")))
                throw new AssertionError("Reported fingerprint hardware was lost");
            if (detected) {
                String expected = manager.hasEnrolledFingerprints() ? "enrolled" : "not-enrolled";
                if (!expected.equals(enrollment.getString("status")))
                    throw new AssertionError("Enrollment differs from Android");
                if ("not-enrolled".equals(expected)) {
                    AtomicReference<EnrollmentErrorCode> error = new AtomicReference<>();
                    AndroidFingerprintVerifier.authenticate(context, Signature.getInstance("SHA256withECDSA"),
                            new CancellationSignal(), new Handler(Looper.getMainLooper()),
                            new AndroidFingerprintVerifier.Callback() {
                        @Override public void onVerified(Signature signature) {
                            throw new AssertionError("Unenrolled fingerprint was verified");
                        }
                        @Override public void onNotRecognized() {
                            throw new AssertionError("Unexpected prompt for an unenrolled fingerprint");
                        }
                        @Override public void onError(EnrollmentErrorCode code) { error.set(code); }
                    });
                    if (error.get() != EnrollmentErrorCode.FINGERPRINT_NOT_ENROLLED)
                        throw new AssertionError("Unenrolled request was not rejected");
                    result.putString("unenrolledVerification", error.get().name());
                }
            }
            if ("fingerprint-only".equals(auth.getString("mode")) &&
                    (!detected || !"enrolled".equals(enrollment.getString("status"))))
                throw new AssertionError("Fingerprint-only reported without an enrolled sensor");
            if (!"unknown".equals(fp.getString("sensorTechnology")) || !"unknown".equals(fp.getString("sensorLocation")))
                throw new AssertionError("Physical sensor properties must remain undisclosed");
            result.putString("fingerprintProbe", report.toString());
            if (authenticate) {
                if (!"fingerprint-only".equals(auth.getString("mode")))
                    throw new IllegalStateException("Fingerprint-only authentication unavailable");
                Activity foreground = startActivitySync(new Intent(context, FingerprintTestActivity.class)
                        .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK));
                waitForIdleSync();
                try {
                    result.putString("authentication", verifyFingerprint());
                } finally {
                    runOnMainSync(foreground::finish);
                }
            }
            finish(Activity.RESULT_OK, result);
        } catch (Throwable e) {
            result.putString("fingerprintProbeError", e.getClass().getSimpleName() + ": " + e.getMessage());
            finish(Activity.RESULT_CANCELED, result);
        }
    }

    private String verifyFingerprint() throws Exception {
        String alias = "fingerprint_probe_" + UUID.randomUUID();
        KeyStore store = KeyStore.getInstance("AndroidKeyStore");
        store.load(null);
        CancellationSignal cancellation = new CancellationSignal();
        try {
            KeyGenParameterSpec.Builder spec = new KeyGenParameterSpec.Builder(alias, KeyProperties.PURPOSE_SIGN)
                    .setAlgorithmParameterSpec(new ECGenParameterSpec("secp256r1"))
                    .setDigests(KeyProperties.DIGEST_SHA256).setUserAuthenticationRequired(true)
                    .setInvalidatedByBiometricEnrollment(true);
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R)
                spec.setUserAuthenticationParameters(0, KeyProperties.AUTH_BIOMETRIC_STRONG);
            else spec.setUserAuthenticationValidityDurationSeconds(-1);
            KeyPairGenerator generator = KeyPairGenerator.getInstance(KeyProperties.KEY_ALGORITHM_EC, "AndroidKeyStore");
            generator.initialize(spec.build());
            KeyPair key = generator.generateKeyPair();
            // Apply the production key policy without relaxing it for emulators.
            java.lang.reflect.Method policy = MainActivity.class.getDeclaredMethod("isBiometricKey", java.security.PrivateKey.class);
            policy.setAccessible(true);
            if (!Boolean.TRUE.equals(policy.invoke(null, key.getPrivate())))
                throw new SecurityException("Production hardware-backed key policy not satisfied");
            Signature signature = Signature.getInstance("SHA256withECDSA");
            signature.initSign(key.getPrivate());
            CountDownLatch done = new CountDownLatch(1);
            AtomicReference<String> result = new AtomicReference<>();
            AndroidFingerprintVerifier.authenticate(getTargetContext(), signature, cancellation,
                    new Handler(Looper.getMainLooper()), new AndroidFingerprintVerifier.Callback() {
                @Override public void onVerified(Signature authorized) {
                    try {
                        byte[] challenge = UUID.randomUUID().toString().getBytes(java.nio.charset.StandardCharsets.UTF_8);
                        authorized.update(challenge);
                        byte[] proof = authorized.sign();
                        Signature verifier = Signature.getInstance("SHA256withECDSA");
                        verifier.initVerify(key.getPublic());
                        verifier.update(challenge);
                        if (!verifier.verify(proof)) throw new SecurityException("Invalid signature");
                        result.set("fingerprint signature verified");
                    } catch (Exception e) { result.set("error: " + e.getClass().getSimpleName()); }
                    done.countDown();
                }
                @Override public void onNotRecognized() { result.set("not-recognized"); }
                @Override public void onError(EnrollmentErrorCode error) {
                    result.set("error: " + error.name());
                    done.countDown();
                }
            });
            if (!done.await(45, TimeUnit.SECONDS)) throw new IllegalStateException("Fingerprint prompt timed out");
            if (!"fingerprint signature verified".equals(result.get())) throw new IllegalStateException(result.get());
            return result.get();
        } finally {
            cancellation.cancel();
            if (store.containsAlias(alias)) store.deleteEntry(alias);
        }
    }
}
