package com.school.attendance.biometrics.enrollment;

import android.content.Context;
import android.util.Base64;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;

import org.json.JSONException;
import org.json.JSONObject;

import java.nio.charset.StandardCharsets;
import java.security.KeyPair;
import java.security.KeyStore;
import java.security.PrivateKey;
import java.security.PublicKey;
import java.security.Signature;

/**
 * Hardware-backed Android Keystore EC P-256 key manager for the centralized
 * native biometric challenge-response authentication protocol (/api/biometric/native/*).
 */
public final class NativeBiometricKeyManager {
    private static final String KEYSTORE_PROVIDER = "AndroidKeyStore";
    private static final String ALIAS_PREFIX = "smart_att_native_bio_v1_";

    private NativeBiometricKeyManager() {}

    @NonNull
    public static String aliasFor(@NonNull String accountKey, @NonNull String deviceId) {
        String cleanAccount = accountKey.replaceAll("[^a-zA-Z0-9_-]", "_");
        String cleanDevice = deviceId.replaceAll("[^a-zA-Z0-9_-]", "_");
        return ALIAS_PREFIX + cleanAccount + "_" + cleanDevice;
    }

    /**
     * Canonical challenge payload matching server-side NativeBiometricAuthService::canonicalPayload.
     */
    @NonNull
    public static String canonicalPayload(
            @NonNull String purpose,
            long userId,
            @NonNull String deviceId,
            @NonNull String challenge) {
        return "smart-attendance-native-bio:v1|" + purpose + "|" + userId + "|" + deviceId.trim() + "|" + challenge;
    }

    /**
     * Generates (or atomically replaces) a hardware-backed EC P-256 signing key that requires
     * BIOMETRIC_STRONG authorization on every cryptographic operation (zero validity window).
     */
    @NonNull
    public static KeyPair generateOrReplaceKey(@NonNull String alias) throws Exception {
        deleteKey(alias);
        KeyPair pair = AndroidBiometricKeyPolicy.generate(alias);
        if (!AndroidBiometricKeyPolicy.accepts(pair.getPrivate())) {
            deleteKey(alias);
            throw new SecurityException("Generated key did not satisfy hardware-backed BIOMETRIC_STRONG policy.");
        }
        return pair;
    }

    @Nullable
    public static Signature prepareSignature(@NonNull String alias) throws Exception {
        KeyStore store = KeyStore.getInstance(KEYSTORE_PROVIDER);
        store.load(null);
        if (!store.containsAlias(alias)) {
            return null;
        }
        PrivateKey privateKey = (PrivateKey) store.getKey(alias, null);
        if (privateKey == null || !AndroidBiometricKeyPolicy.accepts(privateKey)) {
            deleteKey(alias);
            return null;
        }
        Signature signature = Signature.getInstance("SHA256withECDSA");
        signature.initSign(privateKey);
        return signature;
    }

    /**
     * Signs a server-issued canonical challenge using a biometric-unlocked Signature object.
     * Returns Base64-encoded ASN.1 DER ECDSA-SHA256 signature.
     */
    @NonNull
    public static String signCanonicalPayload(
            @NonNull Signature unlockedSignature,
            @NonNull String canonicalPayload) throws Exception {
        unlockedSignature.update(canonicalPayload.getBytes(StandardCharsets.UTF_8));
        byte[] derSignature = unlockedSignature.sign();
        return Base64.encodeToString(derSignature, Base64.NO_WRAP);
    }

    /**
     * Exports the X.509 SubjectPublicKeyInfo EC P-256 public key in PEM format.
     */
    @NonNull
    public static String exportPublicKeyPem(@NonNull PublicKey publicKey) {
        String b64 = Base64.encodeToString(publicKey.getEncoded(), Base64.NO_WRAP);
        StringBuilder pem = new StringBuilder();
        pem.append("-----BEGIN PUBLIC KEY-----\n");
        for (int i = 0; i < b64.length(); i += 64) {
            pem.append(b64, i, Math.min(i + 64, b64.length())).append('\n');
        }
        pem.append("-----END PUBLIC KEY-----\n");
        return pem.toString();
    }

    public static void deleteKey(@NonNull String alias) {
        try {
            KeyStore store = KeyStore.getInstance(KEYSTORE_PROVIDER);
            store.load(null);
            if (store.containsAlias(alias)) {
                store.deleteEntry(alias);
            }
        } catch (Exception ignored) {
        }
    }

    @NonNull
    public static JSONObject buildRegistrationMetadata(
            @NonNull Context context,
            @NonNull VendorFingerprintProvider vendorProvider) throws JSONException {
        FingerprintCapabilities caps = FingerprintCapabilities.inspect(
                new AndroidFingerprintCapabilities(context, vendorProvider));
        boolean strictFp = caps.isStrictFingerprintOnlyAvailable();
        JSONObject attestation = new JSONObject()
                .put("has_face_hardware", "YES".equals(caps.faceFeature))
                .put("has_iris_hardware", "YES".equals(caps.irisFeature))
                .put("device_credential_fallback", false)
                .put("key_policy_verified", "YES".equals(caps.keyPolicy));

        return new JSONObject()
                .put("platform", "android")
                .put("auth_modality", strictFp ? "fingerprint_only" : "device_biometric")
                .put("modality_evidence", strictFp ? caps.modalityEvidence : FingerprintCapabilities.EVIDENCE_GENERAL_BIOMETRIC)
                .put("hardware_backed", "YES".equals(caps.keyPolicy))
                .put("attestation", attestation);
    }
}
