package com.school.attendance.diagnostic;

import android.content.ClipData;
import android.content.ClipboardManager;
import android.content.Context;
import android.content.pm.PackageManager;
import android.hardware.fingerprint.FingerprintManager;
import android.os.Build;
import android.os.Bundle;
import android.os.CancellationSignal;
import android.os.Handler;
import android.os.Looper;
import android.util.Log;
import android.view.View;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.TextView;
import androidx.biometric.BiometricManager;
import androidx.biometric.BiometricPrompt;
import androidx.core.content.ContextCompat;
import androidx.fragment.app.FragmentActivity;
import com.school.attendance.biometrics.enrollment.AndroidBiometricKeyPolicy;
import com.school.attendance.biometrics.enrollment.FingerprintCapabilities;
import java.security.KeyPair;
import java.security.KeyStore;
import java.security.SecureRandom;
import java.security.Signature;
import java.util.UUID;

/** Standalone, offline diagnostic. It never changes Android biometric enrollment. */
@SuppressWarnings("deprecation")
public final class DiagnosticActivity extends FragmentActivity {
    private static final String TAG = "AttendanceBioProbe";
    private final Handler handler = new Handler(Looper.getMainLooper());
    private final StringBuilder report = new StringBuilder();
    private TextView output;
    private Button fingerprintButton, generalButton, refreshButton;
    private CancellationSignal cancellation;
    private BiometricPrompt prompt;
    private String alias;
    private boolean busy;
    private boolean fingerprintAvailable;
    private int failures;
    private final Runnable timeout = () -> { if (busy) { append("Authentication timed out"); stopTest(); } };

    @Override protected void onCreate(Bundle state) {
        super.onCreate(state);
        ScrollView scroll = new ScrollView(this);
        LinearLayout column = new LinearLayout(this);
        column.setOrientation(LinearLayout.VERTICAL);
        int padding = (int) (20 * getResources().getDisplayMetrics().density);
        column.setPadding(padding, padding, padding, padding);
        scroll.addView(column);
        TextView title = new TextView(this);
        title.setText("Fingerprint diagnostic");
        title.setTextSize(25);
        column.addView(title);
        TextView note = new TextView(this);
        note.setText("Tests use temporary keys only. No fingerprints are added, removed or read. General biometric prompts may use any eligible modality.");
        note.setTextSize(16);
        column.addView(note);
        refreshButton = button(column, "Refresh capability report", v -> refresh());
        generalButton = button(column, "Test general strong biometric", v -> testGeneral());
        fingerprintButton = button(column, "Test fingerprint-only signing", v -> testFingerprint());
        button(column, "Cancel test", v -> { if (busy) { append("Cancelled by user"); stopTest(); } });
        button(column, "Copy report", v -> {
            ClipboardManager clipboard = (ClipboardManager) getSystemService(CLIPBOARD_SERVICE);
            clipboard.setPrimaryClip(ClipData.newPlainText("Biometric diagnostic", report.toString()));
        });
        output = new TextView(this);
        output.setTextSize(14);
        output.setTextIsSelectable(true);
        column.addView(output);
        setContentView(scroll);
        refresh();
    }

    private Button button(LinearLayout parent, String label, View.OnClickListener action) {
        Button button = new Button(this);
        button.setText(label);
        button.setOnClickListener(action);
        parent.addView(button);
        return button;
    }

    private void append(String line) {
        report.append(line).append('\n');
        if (output != null) output.setText(report.toString());
        Log.i(TAG, line);
    }

    private String generalName(int code) {
        if (code == BiometricManager.BIOMETRIC_SUCCESS) return "SUCCESS";
        if (code == BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED) return "NONE_ENROLLED";
        if (code == BiometricManager.BIOMETRIC_ERROR_NO_HARDWARE) return "NO_HARDWARE";
        if (code == BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE) return "HW_UNAVAILABLE";
        if (code == BiometricManager.BIOMETRIC_ERROR_SECURITY_UPDATE_REQUIRED) return "SECURITY_UPDATE_REQUIRED";
        return "UNKNOWN_OR_OTHER";
    }

    private void refresh() {
        if (busy) return;
        report.setLength(0);
        append("Device: " + Build.MODEL + "; Android " + Build.VERSION.RELEASE + "; API " + Build.VERSION.SDK_INT);
        try {
            append("FEATURE_FINGERPRINT: " + getPackageManager().hasSystemFeature(PackageManager.FEATURE_FINGERPRINT));
        } catch (RuntimeException e) { append("Feature check error: " + e.getClass().getSimpleName()); }
        try {
            FingerprintManager manager = getSystemService(FingerprintManager.class);
            append("FingerprintManager present: " + (manager != null));
            if (manager != null) {
                boolean hardware = manager.isHardwareDetected();
                append("isHardwareDetected(): " + hardware);
                append("hasEnrolledFingerprints(): " + (hardware ? Boolean.toString(manager.hasEnrolledFingerprints()) : "unknown (no detected sensor)"));
            }
        } catch (RuntimeException e) { append("Fingerprint check error: " + e.getClass().getSimpleName()); }
        for (int strength : new int[] {BiometricManager.Authenticators.BIOMETRIC_STRONG, BiometricManager.Authenticators.BIOMETRIC_WEAK}) {
            String label = strength == BiometricManager.Authenticators.BIOMETRIC_STRONG ? "BIOMETRIC_STRONG" : "BIOMETRIC_WEAK";
            try {
                int code = BiometricManager.from(this).canAuthenticate(strength);
                append(label + ": " + code + " (" + generalName(code) + ")");
            } catch (RuntimeException e) { append(label + " error: " + e.getClass().getSimpleName()); }
        }
        FingerprintCapabilities caps = FingerprintCapabilities.inspect(new Probe());
        append("Hardware: " + caps.hardware + "; sensor access: " + caps.sensorAccess);
        append("Enrollment: " + caps.enrollment);
        append("Fingerprint authentication: " + caps.authentication + "; mode: " + caps.mode + "; key policy: " + caps.keyPolicy);
        append("Sensor technology and location: unknown / not exposed by public API");
        append("General biometric strength does not identify a modality.");
        fingerprintAvailable = "fingerprint-only".equals(caps.mode) && "available".equals(caps.authentication);
        fingerprintButton.setEnabled(fingerprintAvailable);
    }

    private final class Probe implements FingerprintCapabilities.Probe {
        private FingerprintManager manager() { return getSystemService(FingerprintManager.class); }
        public FingerprintCapabilities.State feature() { return getPackageManager().hasSystemFeature(PackageManager.FEATURE_FINGERPRINT) ? FingerprintCapabilities.State.YES : FingerprintCapabilities.State.NO; }
        public FingerprintCapabilities.State sensor() { FingerprintManager m = manager(); return m == null ? FingerprintCapabilities.State.UNKNOWN : m.isHardwareDetected() ? FingerprintCapabilities.State.YES : FingerprintCapabilities.State.NO; }
        public FingerprintCapabilities.State enrolled() { FingerprintManager m = manager(); return m == null || !m.isHardwareDetected() ? FingerprintCapabilities.State.UNKNOWN : m.hasEnrolledFingerprints() ? FingerprintCapabilities.State.YES : FingerprintCapabilities.State.NO; }
        public FingerprintCapabilities.State integration() { return checkSelfPermission(android.Manifest.permission.USE_FINGERPRINT) == PackageManager.PERMISSION_GRANTED && manager() != null ? FingerprintCapabilities.State.YES : FingerprintCapabilities.State.UNKNOWN; }
        public FingerprintCapabilities.State keyPolicy() { return AndroidBiometricKeyPolicy.probe(); }
        public FingerprintCapabilities.General strong() { return general(BiometricManager.Authenticators.BIOMETRIC_STRONG); }
        public FingerprintCapabilities.General weak() { return general(BiometricManager.Authenticators.BIOMETRIC_WEAK); }
    }

    private FingerprintCapabilities.General general(int strength) {
        int code = BiometricManager.from(this).canAuthenticate(strength);
        if (code == BiometricManager.BIOMETRIC_SUCCESS) return FingerprintCapabilities.General.AVAILABLE;
        if (code == BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED) return FingerprintCapabilities.General.NOT_ENROLLED;
        if (code == BiometricManager.BIOMETRIC_ERROR_NO_HARDWARE) return FingerprintCapabilities.General.NO_HARDWARE;
        if (code == BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE || code == BiometricManager.BIOMETRIC_ERROR_SECURITY_UPDATE_REQUIRED) return FingerprintCapabilities.General.TEMPORARY;
        return FingerprintCapabilities.General.UNKNOWN;
    }

    private void begin() {
        busy = true;
        failures = 0;
        generalButton.setEnabled(false);
        fingerprintButton.setEnabled(false);
        refreshButton.setEnabled(false);
        handler.postDelayed(timeout, 120000);
    }

    private void testGeneral() {
        if (busy) return;
        begin();
        append("Launching BiometricPrompt with BIOMETRIC_STRONG, no device credential");
        try {
            prompt = new BiometricPrompt(this, ContextCompat.getMainExecutor(this), new BiometricPrompt.AuthenticationCallback() {
                @Override public void onAuthenticationSucceeded(BiometricPrompt.AuthenticationResult result) {
                    if (!busy) return;
                    append("BiometricPrompt success; authenticationType=" + result.getAuthenticationType() + "; modality not identified; failedMatches=" + failures);
                    stopTest();
                }
                @Override public void onAuthenticationFailed() { if (busy) { failures++; append("BiometricPrompt match rejected"); } }
                @Override public void onAuthenticationError(int code, CharSequence message) {
                    if (!busy) return;
                    append("BiometricPrompt error=" + code + "; " + message); stopTest();
                }
            });
            prompt.authenticate(new BiometricPrompt.PromptInfo.Builder().setTitle("Biometric diagnostic")
                    .setSubtitle("Use an enrolled biometric")
                    .setAllowedAuthenticators(BiometricManager.Authenticators.BIOMETRIC_STRONG)
                    .setNegativeButtonText("Cancel").build());
        } catch (RuntimeException e) { append("BiometricPrompt launch error: " + e.getClass().getSimpleName()); stopTest(); }
    }

    private void testFingerprint() {
        if (busy) return;
        begin();
        try {
            alias = "diagnostic_fingerprint_" + UUID.randomUUID();
            KeyPair key = AndroidBiometricKeyPolicy.generate(alias);
            if (!AndroidBiometricKeyPolicy.accepts(key.getPrivate())) {
                append("Fingerprint signing unavailable: production key policy rejected the key"); stopTest(); return;
            }
            Signature signature = Signature.getInstance("SHA256withECDSA");
            signature.initSign(key.getPrivate());
            byte[] challenge = new byte[32];
            new SecureRandom().nextBytes(challenge);
            FingerprintManager manager = getSystemService(FingerprintManager.class);
            if (manager == null || !manager.isHardwareDetected() || !manager.hasEnrolledFingerprints()) {
                append("Fingerprint signing unavailable: sensor or enrollment absent"); stopTest(); return;
            }
            cancellation = new CancellationSignal();
            append("Touch the enrolled fingerprint sensor to authorize the temporary signing key");
            manager.authenticate(new FingerprintManager.CryptoObject(signature), cancellation, 0, new FingerprintManager.AuthenticationCallback() {
                @Override public void onAuthenticationFailed() { if (busy) { failures++; append("Fingerprint match rejected"); } }
                @Override public void onAuthenticationError(int code, CharSequence message) {
                    if (!busy) return;
                    append("FingerprintManager error=" + code + "; " + message); stopTest();
                }
                @Override public void onAuthenticationSucceeded(FingerprintManager.AuthenticationResult result) {
                    if (!busy) return;
                    try {
                        if (result.getCryptoObject() == null || result.getCryptoObject().getSignature() != signature) throw new SecurityException();
                        signature.update(challenge);
                        byte[] signed = signature.sign();
                        Signature check = Signature.getInstance("SHA256withECDSA");
                        check.initVerify(key.getPublic());
                        check.update(challenge);
                        if (!check.verify(signed)) throw new SecurityException();
                        append("Fingerprint-only signature verified; failedMatches=" + failures);
                    } catch (Exception e) { append("Fingerprint signature error: " + e.getClass().getSimpleName()); }
                    stopTest();
                }
            }, handler);
        } catch (Exception e) { append("Fingerprint launch error: " + e.getClass().getSimpleName()); stopTest(); }
    }

    private void stopTest() {
        busy = false;
        handler.removeCallbacks(timeout);
        if (cancellation != null) { cancellation.cancel(); cancellation = null; }
        if (prompt != null) { prompt.cancelAuthentication(); prompt = null; }
        if (alias != null) {
            try {
                KeyStore store = KeyStore.getInstance("AndroidKeyStore");
                store.load(null);
                if (store.containsAlias(alias)) store.deleteEntry(alias);
            } catch (Exception e) { append("Temporary key cleanup error: " + e.getClass().getSimpleName()); }
            alias = null;
        }
        generalButton.setEnabled(true);
        refreshButton.setEnabled(true);
        fingerprintButton.setEnabled(fingerprintAvailable);
    }

    @Override protected void onDestroy() {
        if (busy) stopTest();
        handler.removeCallbacksAndMessages(null);
        super.onDestroy();
    }
}
