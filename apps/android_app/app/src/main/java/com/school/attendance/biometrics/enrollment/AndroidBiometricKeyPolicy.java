package com.school.attendance.biometrics.enrollment;

import android.os.Build;
import android.security.keystore.KeyGenParameterSpec;
import android.security.keystore.KeyInfo;
import android.security.keystore.KeyProperties;

import java.security.KeyFactory;
import java.security.KeyPair;
import java.security.KeyPairGenerator;
import java.security.KeyStore;
import java.security.PrivateKey;
import java.security.spec.ECGenParameterSpec;
import java.util.UUID;

/** Shared policy for actual account keys and disposable capability probes. */
public final class AndroidBiometricKeyPolicy {
    private AndroidBiometricKeyPolicy() {}

    public static KeyPair generate(String alias) throws Exception {
        KeyGenParameterSpec.Builder spec = new KeyGenParameterSpec.Builder(alias, KeyProperties.PURPOSE_SIGN)
                .setAlgorithmParameterSpec(new ECGenParameterSpec("secp256r1"))
                .setDigests(KeyProperties.DIGEST_SHA256).setUserAuthenticationRequired(true)
                .setInvalidatedByBiometricEnrollment(true);
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R)
            spec.setUserAuthenticationParameters(0, KeyProperties.AUTH_BIOMETRIC_STRONG);
        else spec.setUserAuthenticationValidityDurationSeconds(-1);
        KeyPairGenerator generator = KeyPairGenerator.getInstance(KeyProperties.KEY_ALGORITHM_EC, "AndroidKeyStore");
        generator.initialize(spec.build());
        return generator.generateKeyPair();
    }

    public static boolean accepts(PrivateKey key) throws Exception {
        KeyInfo info = KeyFactory.getInstance(key.getAlgorithm(), "AndroidKeyStore").getKeySpec(key, KeyInfo.class);
        return info.isUserAuthenticationRequired()
                && info.isUserAuthenticationRequirementEnforcedBySecureHardware()
                && info.getUserAuthenticationValidityDurationSeconds() <= 0
                && (Build.VERSION.SDK_INT < Build.VERSION_CODES.R
                    || info.getUserAuthenticationType() == KeyProperties.AUTH_BIOMETRIC_STRONG);
    }

    private static FingerprintCapabilities.State cached;
    private static long checkedAt;
    /** Checks key policy only. It cannot establish fingerprint strength until a signature is authorized. */
    public static synchronized FingerprintCapabilities.State probe() {
        long now = android.os.SystemClock.elapsedRealtime();
        if (cached != null && now - checkedAt < 30000) return cached;
        String alias = "attendance_capability_" + UUID.randomUUID();
        FingerprintCapabilities.State result = FingerprintCapabilities.State.ERROR;
        try {
            KeyPair key = generate(alias);
            result = accepts(key.getPrivate()) ? FingerprintCapabilities.State.YES : FingerprintCapabilities.State.NO;
        } catch (java.security.InvalidAlgorithmParameterException unavailable) {
            result = FingerprintCapabilities.State.NO;
        } catch (Exception ignored) {
            result = FingerprintCapabilities.State.ERROR;
        } finally {
            try {
                KeyStore store = KeyStore.getInstance("AndroidKeyStore");
                store.load(null);
                if (store.containsAlias(alias)) store.deleteEntry(alias);
            } catch (Exception ignored) {
                result = FingerprintCapabilities.State.ERROR;
            }
        }
        cached = result;
        checkedAt = now;
        return result;
    }
}
