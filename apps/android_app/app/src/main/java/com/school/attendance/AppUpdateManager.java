package com.school.attendance;

import android.app.Activity;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageInfo;
import android.content.pm.PackageManager;
import android.content.pm.Signature;
import android.content.pm.SigningInfo;
import android.net.ConnectivityManager;
import android.net.Network;
import android.net.NetworkCapabilities;
import android.net.Uri;
import android.os.Build;
import android.os.Handler;
import android.os.Looper;
import android.provider.Settings;
import android.widget.Toast;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;
import androidx.appcompat.app.AlertDialog;
import androidx.core.content.FileProvider;

import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;

import java.io.BufferedInputStream;
import java.io.BufferedReader;
import java.io.File;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.lang.ref.WeakReference;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.util.HashSet;
import java.util.Locale;
import java.util.Set;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * Manages non-intrusive background update detection, resumable APK downloads,
 * SHA-256 + signing-certificate verification, and safe in-place installation.
 */
public class AppUpdateManager {

    public interface StateListener {
        void onUpdateStateChanged(@NonNull String stateJson);
    }

    public static final int INSTALL_UNKNOWN_APPS_REQUEST_CODE = 1004;

    private static final String PREFS_NAME = "app_update_state";
    private static final long AUTO_CHECK_INTERVAL_MS = 6L * 60L * 60L * 1000L; // 6 hours
    private static final long RESUME_DEBOUNCE_MS = 5L * 60L * 1000L;          // 5 minutes
    private static final long MAX_APK_BYTES = 100L * 1024L * 1024L;            // 100 MB safety cap
    private static final long MAX_METERED_AUTO_BYTES = 25L * 1024L * 1024L;   // 25 MB on metered network
    private static final int MAX_REDIRECTS = 3;
    private static final int MAX_DOWNLOAD_RETRIES = 3;

    private final Context appContext;
    private final String appUrl;
    private final Uri appOrigin;
    private final boolean tunnelBuild;
    private final StateListener listener;
    private final SharedPreferences prefs;
    private final ExecutorService executor = Executors.newSingleThreadExecutor();
    private final Handler mainHandler = new Handler(Looper.getMainLooper());

    private volatile boolean operationInFlight = false;
    private volatile boolean installWhenDownloadReady = false;
    private volatile boolean justUpdated = false;
    private long lastResumeTriggerMs = 0L;
    private WeakReference<Activity> pendingActivityRef = new WeakReference<>(null);
    private File pendingPermissionApkFile = null;
    private AlertDialog permissionDialog = null;

    // Live state fields
    private String status = "idle";
    private String latestVersionName = "";
    private long latestVersionCode = 0L;
    private String priority = "minor";
    private Integer downloadProgress = null;
    private String reason = "";
    private String error = "";
    private JSONArray releaseNotes = new JSONArray();
    private boolean requiresNativeUpdate = false;
    private boolean stagedReady = false;

    public AppUpdateManager(
            @NonNull Context context,
            @NonNull String appUrl,
            boolean tunnelBuild,
            @Nullable StateListener listener
    ) {
        this.appContext = context.getApplicationContext();
        this.appUrl = appUrl;
        this.appOrigin = Uri.parse(appUrl);
        this.tunnelBuild = tunnelBuild;
        this.listener = listener;
        this.prefs = this.appContext.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        hydratePersistedState();
    }

    private void hydratePersistedState() {
        long installedCode = getInstalledVersionCode();
        long stagedCode = prefs.getLong("staged_version_code", 0L);
        String stagedPath = prefs.getString("staged_apk_path", "");
        if (stagedCode > installedCode && !stagedPath.isEmpty()) {
            File stagedFile = new File(stagedPath);
            if (stagedFile.exists()) {
                this.stagedReady = true;
                this.requiresNativeUpdate = true;
                this.latestVersionCode = stagedCode;
                this.latestVersionName = prefs.getString("staged_version_name", "");
                this.priority = prefs.getString("staged_priority", "minor");
                this.reason = prefs.getString("staged_reason", "");
                this.status = "ready";
                try {
                    String notesRaw = prefs.getString("staged_release_notes", "[]");
                    this.releaseNotes = new JSONArray(notesRaw);
                } catch (JSONException ignored) {
                }
            }
        }
    }

    public long getInstalledVersionCode() {
        try {
            PackageInfo info = appContext.getPackageManager().getPackageInfo(appContext.getPackageName(), 0);
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                return info.getLongVersionCode();
            }
            @SuppressWarnings("deprecation")
            long legacy = info.versionCode;
            return legacy;
        } catch (Exception ignored) {
            return BuildConfig.VERSION_CODE;
        }
    }

    @NonNull
    public String getInstalledVersionName() {
        try {
            PackageInfo info = appContext.getPackageManager().getPackageInfo(appContext.getPackageName(), 0);
            if (info.versionName != null && !info.versionName.isEmpty()) {
                return info.versionName;
            }
        } catch (Exception ignored) {
        }
        return BuildConfig.VERSION_NAME;
    }

    public void onStartupCleanup() {
        long installedCode = getInstalledVersionCode();
        long stagedCode = prefs.getLong("staged_version_code", 0L);
        if (stagedCode > 0L && installedCode >= stagedCode) {
            justUpdated = true;
            prefs.edit()
                    .putLong("last_updated_at", System.currentTimeMillis())
                    .putString("last_updated_version", getInstalledVersionName())
                    .remove("staged_version_code")
                    .remove("staged_version_name")
                    .remove("staged_apk_path")
                    .remove("staged_sha256")
                    .remove("staged_size_bytes")
                    .remove("staged_priority")
                    .remove("staged_reason")
                    .remove("staged_release_notes")
                    .apply();
            stagedReady = false;
            requiresNativeUpdate = false;
            status = "up_to_date";
            cleanupUpdateCache(null);
        } else {
            // Remove stray .part files older than 7 days
            cleanupStaleTempFiles();
        }
    }

    private void cleanupStaleTempFiles() {
        try {
            File dir = new File(appContext.getCacheDir(), "updates");
            if (!dir.exists()) return;
            File[] files = dir.listFiles();
            if (files == null) return;
            long cutoff = System.currentTimeMillis() - (7L * 24L * 60L * 60L * 1000L);
            for (File f : files) {
                if (f.getName().endsWith(".part") && f.lastModified() < cutoff) {
                    //noinspection ResultOfMethodCallIgnored
                    f.delete();
                }
            }
        } catch (Exception ignored) {
        }
    }

    private void cleanupUpdateCache(@Nullable File keepFile) {
        try {
            File dir = new File(appContext.getCacheDir(), "updates");
            if (!dir.exists()) return;
            File[] files = dir.listFiles();
            if (files == null) return;
            for (File f : files) {
                if (keepFile != null && f.getAbsolutePath().equals(keepFile.getAbsolutePath())) continue;
                //noinspection ResultOfMethodCallIgnored
                f.delete();
            }
        } catch (Exception ignored) {
        }
    }

    public void checkForUpdate(boolean manual) {
        if (operationInFlight) return;

        long nowWall = System.currentTimeMillis();
        long nowElapsed = android.os.SystemClock.elapsedRealtime();
        if (!manual) {
            if (lastResumeTriggerMs > 0L && (nowElapsed - lastResumeTriggerMs) < RESUME_DEBOUNCE_MS) {
                return;
            }
            long lastChecked = prefs.getLong("last_checked_at", 0L);
            long nextRetryAt = prefs.getLong("next_retry_at", 0L);
            if (nowWall < nextRetryAt) return;
            if (lastChecked > 0L && (nowWall - lastChecked) < AUTO_CHECK_INTERVAL_MS) {
                return;
            }
        }
        lastResumeTriggerMs = nowElapsed;

        if (!isNetworkAvailable()) {
            status = "offline";
            error = "Device is offline.";
            notifyListener();
            return;
        }

        operationInFlight = true;
        status = "checking";
        error = "";
        notifyListener();

        executor.execute(() -> {
            HttpURLConnection conn = null;
            try {
                long installedCode = getInstalledVersionCode();
                String installedName = getInstalledVersionName();
                String endpoint = appUrl + "/pwa/version?_apk_check=" + System.currentTimeMillis()
                        + "&platform=android&v_code=" + installedCode
                        + "&v_name=" + Uri.encode(installedName);
                conn = (HttpURLConnection) new URL(endpoint).openConnection();
                conn.setConnectTimeout(10000);
                conn.setReadTimeout(12000);
                conn.setRequestProperty("Accept", "application/json");
                if (tunnelBuild) conn.setRequestProperty("ngrok-skip-browser-warning", "1");
                String savedEtag = prefs.getString("manifest_etag", "");
                if (!manual && !savedEtag.isEmpty()) {
                    conn.setRequestProperty("If-None-Match", savedEtag);
                }
                conn.setUseCaches(false);

                int code = conn.getResponseCode();
                if (code == HttpURLConnection.HTTP_NOT_MODIFIED) {
                    prefs.edit()
                            .putLong("last_checked_at", System.currentTimeMillis())
                            .putInt("failure_count", 0)
                            .putLong("next_retry_at", 0L)
                            .apply();
                    hydratePersistedState();
                    if (!stagedReady) {
                        status = "up_to_date";
                    }
                    notifyListener();
                    return;
                }
                if (code != HttpURLConnection.HTTP_OK) {
                    throw new IllegalStateException("HTTP " + code);
                }

                String nextEtag = conn.getHeaderField("ETag");
                StringBuilder sb = new StringBuilder();
                try (BufferedReader reader = new BufferedReader(
                        new InputStreamReader(conn.getInputStream(), StandardCharsets.UTF_8))) {
                    String line;
                    while ((line = reader.readLine()) != null) {
                        sb.append(line);
                    }
                }

                JSONObject json = new JSONObject(sb.toString());
                JSONObject platforms = json.optJSONObject("platforms");
                JSONObject androidMeta = platforms != null ? platforms.optJSONObject("android") : null;
                JSONObject updatePolicy = json.optJSONObject("update");

                long remoteCode = androidMeta != null
                        ? androidMeta.optLong("version_code", json.optLong("apk_version_code", -1L))
                        : json.optLong("apk_version_code", -1L);
                String remoteName = androidMeta != null
                        ? androidMeta.optString("version", json.optString("apk_version_name", ""))
                        : json.optString("apk_version_name", "");
                String downloadUrl = androidMeta != null
                        ? androidMeta.optString("download_url", json.optString("apk_download_url", ""))
                        : json.optString("apk_download_url", "");
                String expectedSha256 = androidMeta != null
                        ? androidMeta.optString("sha256", json.optString("apk_sha256", ""))
                        : json.optString("apk_sha256", "");
                long expectedSize = androidMeta != null
                        ? androidMeta.optLong("size_bytes", json.optLong("apk_size_bytes", -1L))
                        : json.optLong("apk_size_bytes", -1L);
                String expectedCert = androidMeta != null
                        ? androidMeta.optString("signing_cert_sha256", json.optString("apk_signing_cert_sha256", ""))
                        : json.optString("apk_signing_cert_sha256", "");
                long minCode = androidMeta != null ? androidMeta.optLong("min_version_code", 0L) : 0L;
                String minSupportedVer = androidMeta != null ? androidMeta.optString("min_supported_version", "") : "";

                String remotePriority = androidMeta != null
                        ? androidMeta.optString("priority", "minor")
                        : json.optString("priority", "minor");
                if ((minCode > 0L && installedCode < minCode)
                        || (!minSupportedVer.isEmpty() && compareSemver(installedName, minSupportedVer) < 0)) {
                    remotePriority = "critical";
                }
                remotePriority = normalizePriority(remotePriority);

                JSONArray notes = androidMeta != null && androidMeta.optJSONArray("release_notes") != null
                        ? androidMeta.optJSONArray("release_notes")
                        : (json.optJSONArray("release_notes") != null ? json.optJSONArray("release_notes") : new JSONArray());
                String updateReason = updatePolicy != null ? updatePolicy.optString("reason", "") : "";

                prefs.edit()
                        .putLong("last_checked_at", System.currentTimeMillis())
                        .putInt("failure_count", 0)
                        .putLong("next_retry_at", 0L)
                        .putString("manifest_etag", nextEtag != null ? nextEtag : "")
                        .apply();

                if (remoteCode <= installedCode) {
                    cleanupUpdateCache(null);
                    clearStagedPrefs();
                    requiresNativeUpdate = false;
                    stagedReady = false;
                    latestVersionCode = remoteCode > 0 ? remoteCode : installedCode;
                    latestVersionName = remoteName.isEmpty() ? installedName : remoteName;
                    priority = "minor";
                    status = "up_to_date";
                    notifyListener();
                    return;
                }

                if (downloadUrl.isEmpty()) {
                    downloadUrl = "/download/apk";
                }
                if (downloadUrl.startsWith("/")) {
                    downloadUrl = appUrl + downloadUrl;
                }
                if (!isAllowedDownloadUrl(downloadUrl)) {
                    throw new SecurityException("Disallowed APK download URL");
                }

                latestVersionCode = remoteCode;
                latestVersionName = remoteName;
                priority = remotePriority;
                reason = updateReason;
                releaseNotes = notes != null ? notes : new JSONArray();
                requiresNativeUpdate = true;

                // Reuse already-staged verified APK if present
                File stagedTarget = new File(new File(appContext.getCacheDir(), "updates"), "SmartAttendance-" + remoteCode + ".apk");
                if (stagedTarget.exists() && verifyApk(stagedTarget, expectedSize, expectedSha256, expectedCert, remoteCode)) {
                    persistStagedMetadata(remoteCode, remoteName, stagedTarget, expectedSha256, expectedSize, remotePriority, updateReason, releaseNotes);
                    stagedReady = true;
                    status = "ready";
                    downloadProgress = 100;
                    notifyListener();
                    maybeLaunchPendingInstall();
                    return;
                }

                if (!shouldAutoDownload(remotePriority, expectedSize, manual)) {
                    stagedReady = false;
                    status = "deferred_metered";
                    notifyListener();
                    return;
                }

                downloadAndVerifyApk(downloadUrl, remoteCode, remoteName, expectedSize, expectedSha256, expectedCert, remotePriority, updateReason, releaseNotes);
            } catch (Exception ex) {
                int fails = prefs.getInt("failure_count", 0) + 1;
                long backoff = Math.min(900_000L, 60_000L * (1L << Math.min(4, fails - 1)));
                prefs.edit()
                        .putInt("failure_count", fails)
                        .putLong("next_retry_at", System.currentTimeMillis() + backoff)
                        .apply();
                status = isNetworkAvailable() ? "error" : "offline";
                error = "Could not complete update check.";
                notifyListener();
            } finally {
                if (conn != null) conn.disconnect();
                operationInFlight = false;
                installWhenDownloadReady = false;
            }
        });
    }

    private void downloadAndVerifyApk(
            @NonNull String downloadUrl,
            long remoteCode,
            @NonNull String remoteName,
            long expectedSize,
            @NonNull String expectedSha256,
            @NonNull String expectedCert,
            @NonNull String remotePriority,
            @NonNull String updateReason,
            @NonNull JSONArray notes
    ) throws Exception {
        File updatesDir = new File(appContext.getCacheDir(), "updates");
        if (!updatesDir.exists() && !updatesDir.mkdirs()) {
            throw new IllegalStateException("Unable to create update cache directory");
        }

        File partFile = new File(updatesDir, "SmartAttendance-" + remoteCode + ".apk.part");
        File finalFile = new File(updatesDir, "SmartAttendance-" + remoteCode + ".apk");

        status = "downloading";
        downloadProgress = 0;
        notifyListener();

        Exception lastError = null;
        for (int attempt = 0; attempt < MAX_DOWNLOAD_RETRIES; attempt++) {
            if (attempt > 0) {
                long sleepMs = attempt == 1 ? 2000L : (attempt == 2 ? 6000L : 15000L);
                Thread.sleep(sleepMs);
            }

            try {
                downloadSingleAttempt(downloadUrl, partFile, expectedSize);
                if (!verifyApk(partFile, expectedSize, expectedSha256, expectedCert, remoteCode)) {
                    //noinspection ResultOfMethodCallIgnored
                    partFile.delete();
                    throw new SecurityException("Downloaded APK failed integrity or signature verification");
                }

                cleanupUpdateCache(partFile);
                if (finalFile.exists()) {
                    //noinspection ResultOfMethodCallIgnored
                    finalFile.delete();
                }
                if (!partFile.renameTo(finalFile)) {
                    throw new IllegalStateException("Could not finalize verified APK");
                }

                persistStagedMetadata(remoteCode, remoteName, finalFile, expectedSha256, expectedSize, remotePriority, updateReason, notes);
                stagedReady = true;
                downloadProgress = 100;
                status = "ready";
                error = "";
                notifyListener();
                maybeLaunchPendingInstall();
                return;
            } catch (Exception attemptEx) {
                lastError = attemptEx;
                if (attemptEx instanceof SecurityException) {
                    break;
                }
            }
        }

        throw lastError != null ? lastError : new IllegalStateException("APK download failed");
    }

    private void downloadSingleAttempt(@NonNull String downloadUrl, @NonNull File partFile, long expectedSize) throws Exception {
        long existingBytes = partFile.exists() ? partFile.length() : 0L;
        if (expectedSize > 0L && existingBytes > expectedSize) {
            //noinspection ResultOfMethodCallIgnored
            partFile.delete();
            existingBytes = 0L;
        }

        HttpURLConnection conn = openSafeConnection(downloadUrl, existingBytes);
        try {
            int responseCode = conn.getResponseCode();
            if (responseCode == 416) {
                // Range not satisfiable -> restart cleanly
                //noinspection ResultOfMethodCallIgnored
                partFile.delete();
                conn.disconnect();
                conn = openSafeConnection(downloadUrl, 0L);
                responseCode = conn.getResponseCode();
                existingBytes = 0L;
            }

            boolean append = false;
            long totalBytes;
            if (responseCode == HttpURLConnection.HTTP_PARTIAL && existingBytes > 0L) {
                append = true;
                long contentLen = conn.getContentLengthLong();
                totalBytes = contentLen > 0 ? existingBytes + contentLen : expectedSize;
            } else if (responseCode == HttpURLConnection.HTTP_OK) {
                append = false;
                existingBytes = 0L;
                long contentLen = conn.getContentLengthLong();
                totalBytes = contentLen > 0 ? contentLen : expectedSize;
            } else {
                throw new IllegalStateException("HTTP " + responseCode);
            }

            if (totalBytes > MAX_APK_BYTES) {
                throw new IllegalStateException("APK exceeds safety limit");
            }

            byte[] buffer = new byte[16384];
            long downloaded = existingBytes;
            int lastReportedPct = -1;

            try (InputStream in = new BufferedInputStream(conn.getInputStream());
                 FileOutputStream out = new FileOutputStream(partFile, append)) {
                int read;
                while ((read = in.read(buffer)) != -1) {
                    downloaded += read;
                    if (downloaded > MAX_APK_BYTES) {
                        throw new IllegalStateException("APK exceeds safety limit");
                    }
                    out.write(buffer, 0, read);
                    if (totalBytes > 0L) {
                        int pct = (int) Math.min(99L, (downloaded * 100L) / totalBytes);
                        if (pct >= lastReportedPct + 5 || pct == 99) {
                            lastReportedPct = pct;
                            downloadProgress = pct;
                            notifyListener();
                        }
                    }
                }
                out.flush();
            }
        } finally {
            conn.disconnect();
        }
    }

    private HttpURLConnection openSafeConnection(@NonNull String startUrl, long resumeOffset) throws Exception {
        String currentUrl = startUrl;
        for (int hops = 0; hops <= MAX_REDIRECTS; hops++) {
            if (!isAllowedDownloadUrl(currentUrl)) {
                throw new SecurityException("Blocked redirect outside application origin");
            }
            HttpURLConnection conn = (HttpURLConnection) new URL(currentUrl).openConnection();
            conn.setInstanceFollowRedirects(false);
            conn.setConnectTimeout(15000);
            conn.setReadTimeout(60000);
            if (tunnelBuild) conn.setRequestProperty("ngrok-skip-browser-warning", "1");
            if (resumeOffset > 0L && hops == 0) {
                conn.setRequestProperty("Range", "bytes=" + resumeOffset + "-");
            }
            int code = conn.getResponseCode();
            if (code == HttpURLConnection.HTTP_MOVED_PERM
                    || code == HttpURLConnection.HTTP_MOVED_TEMP
                    || code == 307 || code == 308) {
                String location = conn.getHeaderField("Location");
                conn.disconnect();
                if (location == null || location.isEmpty()) {
                    throw new IllegalStateException("Empty redirect location");
                }
                URL resolved = new URL(new URL(currentUrl), location);
                currentUrl = resolved.toString();
                continue;
            }
            return conn;
        }
        throw new IllegalStateException("Too many redirects");
    }

    private boolean verifyApk(
            @NonNull File apkFile,
            long expectedSize,
            @Nullable String expectedSha256,
            @Nullable String expectedCertSha256,
            long expectedMinVersionCode
    ) {
        try {
            if (!apkFile.exists() || apkFile.length() <= 0L || apkFile.length() > MAX_APK_BYTES) {
                return false;
            }
            if (expectedSize > 0L && apkFile.length() != expectedSize) {
                return false;
            }
            if (expectedSha256 != null && !expectedSha256.trim().isEmpty()) {
                String actualSha = computeFileSha256(apkFile);
                if (actualSha == null || !actualSha.equalsIgnoreCase(expectedSha256.trim())) {
                    return false;
                }
            }

            PackageManager pm = appContext.getPackageManager();
            int flags = Build.VERSION.SDK_INT >= Build.VERSION_CODES.P
                    ? PackageManager.GET_SIGNING_CERTIFICATES
                    : PackageManager.GET_SIGNATURES;

            PackageInfo archiveInfo = pm.getPackageArchiveInfo(apkFile.getAbsolutePath(), flags);
            if (archiveInfo == null || !appContext.getPackageName().equals(archiveInfo.packageName)) {
                return false;
            }

            long archiveVersionCode;
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                archiveVersionCode = archiveInfo.getLongVersionCode();
            } else {
                @SuppressWarnings("deprecation")
                long legacy = archiveInfo.versionCode;
                archiveVersionCode = legacy;
            }
            long installedCode = getInstalledVersionCode();
            if (archiveVersionCode <= installedCode || (expectedMinVersionCode > 0L && archiveVersionCode < expectedMinVersionCode)) {
                return false;
            }

            PackageInfo installedInfo = pm.getPackageInfo(appContext.getPackageName(), flags);
            Set<String> installedCerts = extractSigningCertSha256Set(installedInfo);
            Set<String> archiveCerts = extractSigningCertSha256Set(archiveInfo);
            if (installedCerts.isEmpty() || archiveCerts.isEmpty()) {
                return false;
            }

            boolean hasMatchingSigner = false;
            for (String cert : archiveCerts) {
                if (installedCerts.contains(cert)) {
                    hasMatchingSigner = true;
                    break;
                }
            }
            if (!hasMatchingSigner) {
                return false;
            }

            if (expectedCertSha256 != null && !expectedCertSha256.trim().isEmpty()) {
                String normalizedExpected = expectedCertSha256.replace(":", "").trim().toUpperCase(Locale.US);
                if (!archiveCerts.contains(normalizedExpected)) {
                    return false;
                }
            }

            return true;
        } catch (Exception ignored) {
            return false;
        }
    }

    @NonNull
    private static Set<String> extractSigningCertSha256Set(@Nullable PackageInfo info) {
        Set<String> result = new HashSet<>();
        if (info == null) return result;
        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P && info.signingInfo != null) {
                SigningInfo si = info.signingInfo;
                Signature[] sigs = si.hasMultipleSigners() ? si.getApkContentsSigners() : si.getSigningCertificateHistory();
                if (sigs != null) {
                    for (Signature s : sigs) {
                        addSignatureSha256(result, s);
                    }
                }
            }
            if (result.isEmpty()) {
                @SuppressWarnings("deprecation")
                Signature[] legacySigs = info.signatures;
                if (legacySigs != null) {
                    for (Signature s : legacySigs) {
                        addSignatureSha256(result, s);
                    }
                }
            }
        } catch (Exception ignored) {
        }
        return result;
    }

    private static void addSignatureSha256(@NonNull Set<String> target, @Nullable Signature signature) {
        if (signature == null) return;
        try {
            byte[] digest = MessageDigest.getInstance("SHA-256").digest(signature.toByteArray());
            target.add(bytesToHexUpper(digest));
        } catch (Exception ignored) {
        }
    }

    @Nullable
    private static String computeFileSha256(@NonNull File file) {
        try {
            MessageDigest md = MessageDigest.getInstance("SHA-256");
            byte[] buf = new byte[16384];
            try (InputStream in = new FileInputStream(file)) {
                int read;
                while ((read = in.read(buf)) != -1) {
                    md.update(buf, 0, read);
                }
            }
            return bytesToHexUpper(md.digest());
        } catch (Exception ignored) {
            return null;
        }
    }

    @NonNull
    private static String bytesToHexUpper(@NonNull byte[] bytes) {
        StringBuilder sb = new StringBuilder(bytes.length * 2);
        for (byte b : bytes) {
            sb.append(String.format(Locale.US, "%02X", b & 0xff));
        }
        return sb.toString();
    }

    private void persistStagedMetadata(
            long remoteCode,
            @NonNull String remoteName,
            @NonNull File apkFile,
            @NonNull String sha256,
            long sizeBytes,
            @NonNull String priority,
            @NonNull String reason,
            @NonNull JSONArray notes
    ) {
        prefs.edit()
                .putLong("staged_version_code", remoteCode)
                .putString("staged_version_name", remoteName)
                .putString("staged_apk_path", apkFile.getAbsolutePath())
                .putString("staged_sha256", sha256)
                .putLong("staged_size_bytes", sizeBytes)
                .putString("staged_priority", priority)
                .putString("staged_reason", reason)
                .putString("staged_release_notes", notes.toString())
                .apply();
    }

    private void clearStagedPrefs() {
        prefs.edit()
                .remove("staged_version_code")
                .remove("staged_version_name")
                .remove("staged_apk_path")
                .remove("staged_sha256")
                .remove("staged_size_bytes")
                .remove("staged_priority")
                .remove("staged_reason")
                .remove("staged_release_notes")
                .apply();
    }

    public void installStagedUpdate(@NonNull Activity activity) {
        if (activity.isFinishing() || activity.isDestroyed()) return;

        String stagedPath = prefs.getString("staged_apk_path", "");
        long stagedCode = prefs.getLong("staged_version_code", 0L);
        String stagedSha = prefs.getString("staged_sha256", "");
        long stagedSize = prefs.getLong("staged_size_bytes", -1L);
        File apkFile = stagedPath.isEmpty() ? null : new File(stagedPath);

        if (apkFile == null || !apkFile.exists() || !verifyApk(apkFile, stagedSize, stagedSha, null, stagedCode)) {
            if (apkFile != null && apkFile.exists()) {
                //noinspection ResultOfMethodCallIgnored
                apkFile.delete();
            }
            clearStagedPrefs();
            stagedReady = false;
            pendingActivityRef = new WeakReference<>(activity);
            installWhenDownloadReady = true;
            checkForUpdate(true);
            return;
        }

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O && !activity.getPackageManager().canRequestPackageInstalls()) {
            pendingPermissionApkFile = apkFile;
            if (permissionDialog != null && permissionDialog.isShowing()) {
                permissionDialog.dismiss();
            }
            permissionDialog = new AlertDialog.Builder(activity)
                    .setTitle("Allow App Updates")
                    .setMessage("To install updates directly inside Smart Attendance, allow \"Install unknown apps\" for Smart Attendance on the next screen.")
                    .setPositiveButton("Open settings", (dialog, which) -> {
                        Intent intent = new Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                                Uri.parse("package:" + activity.getPackageName()));
                        @SuppressWarnings("deprecation")
                        int reqCode = INSTALL_UNKNOWN_APPS_REQUEST_CODE;
                        activity.startActivityForResult(intent, reqCode);
                    })
                    .setNegativeButton("Cancel", (dialog, which) -> pendingPermissionApkFile = null)
                    .show();
            return;
        }

        launchApkInstallerIntent(activity, apkFile);
    }

    private void maybeLaunchPendingInstall() {
        if (!installWhenDownloadReady) return;
        installWhenDownloadReady = false;
        Activity activity = pendingActivityRef.get();
        if (activity != null && !activity.isFinishing() && !activity.isDestroyed()) {
            mainHandler.post(() -> installStagedUpdate(activity));
        }
    }

    public void onInstallPermissionResult(@NonNull Activity activity) {
        File apk = pendingPermissionApkFile;
        pendingPermissionApkFile = null;
        if (apk != null && apk.exists()) {
            if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O || activity.getPackageManager().canRequestPackageInstalls()) {
                launchApkInstallerIntent(activity, apk);
            } else {
                Toast.makeText(activity, "Enable \"Allow from this source\" to install the update.", Toast.LENGTH_LONG).show();
            }
        }
    }

    private void launchApkInstallerIntent(@NonNull Activity activity, @NonNull File apkFile) {
        try {
            Uri contentUri = FileProvider.getUriForFile(
                    activity, activity.getPackageName() + ".fileprovider", apkFile);
            Intent installIntent = new Intent(Intent.ACTION_VIEW);
            installIntent.setDataAndType(contentUri, "application/vnd.android.package-archive");
            installIntent.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
            installIntent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            activity.startActivity(installIntent);
        } catch (Exception ex) {
            Toast.makeText(activity, "Could not open installer. Please try again.", Toast.LENGTH_LONG).show();
        }
    }

    public void dismissVersion(long versionCode) {
        prefs.edit().putLong("dismissed_version_code", versionCode).apply();
    }

    public void shutdown() {
        if (permissionDialog != null && permissionDialog.isShowing()) {
            permissionDialog.dismiss();
            permissionDialog = null;
        }
        executor.shutdownNow();
    }

    @NonNull
    public String getStateJson() {
        try {
            JSONObject obj = new JSONObject();
            obj.put("platform", "android");
            obj.put("status", status);
            obj.put("installedVersion", getInstalledVersionName());
            obj.put("installedVersionCode", getInstalledVersionCode());
            obj.put("latestVersion", latestVersionName.isEmpty() ? getInstalledVersionName() : latestVersionName);
            obj.put("latestVersionCode", latestVersionCode > 0 ? latestVersionCode : getInstalledVersionCode());
            obj.put("priority", priority);
            obj.put("downloadProgress", downloadProgress != null ? downloadProgress : JSONObject.NULL);
            long lastChecked = prefs.getLong("last_checked_at", 0L);
            long lastUpdated = prefs.getLong("last_updated_at", 0L);
            obj.put("lastCheckedAt", lastChecked > 0 ? lastChecked : JSONObject.NULL);
            obj.put("lastUpdatedAt", lastUpdated > 0 ? lastUpdated : JSONObject.NULL);
            obj.put("lastUpdatedVersion", prefs.getString("last_updated_version", ""));
            obj.put("releaseNotes", releaseNotes);
            obj.put("reason", reason);
            obj.put("error", error);
            obj.put("stagedReady", stagedReady);
            obj.put("requiresNativeUpdate", requiresNativeUpdate);
            obj.put("justUpdated", justUpdated);
            obj.put("canInstall", true);
            return obj.toString();
        } catch (JSONException ex) {
            return "{}";
        }
    }

    private void notifyListener() {
        if (listener == null) return;
        final String snapshot = getStateJson();
        mainHandler.post(() -> listener.onUpdateStateChanged(snapshot));
    }

    private boolean isAllowedDownloadUrl(@Nullable String rawUrl) {
        if (rawUrl == null || rawUrl.isEmpty()) return false;
        Uri uri = Uri.parse(rawUrl);
        return "https".equalsIgnoreCase(uri.getScheme())
                && appOrigin.getHost() != null
                && appOrigin.getHost().equalsIgnoreCase(uri.getHost())
                && (uri.getPort() == -1 || uri.getPort() == 443);
    }

    private boolean isNetworkAvailable() {
        try {
            ConnectivityManager cm = (ConnectivityManager) appContext.getSystemService(Context.CONNECTIVITY_SERVICE);
            if (cm == null) return true;
            Network active = cm.getActiveNetwork();
            if (active == null) return false;
            NetworkCapabilities caps = cm.getNetworkCapabilities(active);
            return caps != null && caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET);
        } catch (Exception ignored) {
            return true;
        }
    }

    private boolean shouldAutoDownload(@NonNull String remotePriority, long sizeBytes, boolean manual) {
        if (manual || "critical".equals(remotePriority)) return true;
        try {
            ConnectivityManager cm = (ConnectivityManager) appContext.getSystemService(Context.CONNECTIVITY_SERVICE);
            if (cm == null) return true;
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.N
                    && cm.getRestrictBackgroundStatus() == ConnectivityManager.RESTRICT_BACKGROUND_STATUS_ENABLED) {
                return false;
            }
            Network active = cm.getActiveNetwork();
            if (active != null && Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                NetworkCapabilities caps = cm.getNetworkCapabilities(active);
                if (caps != null && !caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_NOT_ROAMING)) {
                    return false;
                }
            }
            if (cm.isActiveNetworkMetered() && sizeBytes > MAX_METERED_AUTO_BYTES) {
                return false;
            }
        } catch (Exception ignored) {
        }
        return true;
    }

    @NonNull
    private static String normalizePriority(@Nullable String raw) {
        if (raw == null) return "minor";
        String lower = raw.trim().toLowerCase(Locale.US);
        if ("critical".equals(lower) || "major".equals(lower)) return lower;
        return "minor";
    }

    private static int compareSemver(@Nullable String v1, @Nullable String v2) {
        if (v1 == null) v1 = "0";
        if (v2 == null) v2 = "0";
        String[] p1 = v1.replaceFirst("^[vV]", "").split("\\.");
        String[] p2 = v2.replaceFirst("^[vV]", "").split("\\.");
        int len = Math.max(p1.length, p2.length);
        for (int i = 0; i < len; i++) {
            int n1 = i < p1.length ? parseIntSafe(p1[i]) : 0;
            int n2 = i < p2.length ? parseIntSafe(p2[i]) : 0;
            if (n1 != n2) return Integer.compare(n1, n2);
        }
        return 0;
    }

    private static int parseIntSafe(@NonNull String raw) {
        try {
            String digits = raw.replaceAll("[^0-9]", "");
            return digits.isEmpty() ? 0 : Integer.parseInt(digits);
        } catch (NumberFormatException ignored) {
            return 0;
        }
    }
}
