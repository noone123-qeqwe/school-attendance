package com.school.attendance;

import android.Manifest;
import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.content.pm.ServiceInfo;
import android.location.Location;
import android.location.LocationListener;
import android.location.LocationManager;
import android.media.AudioAttributes;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.IBinder;
import android.os.Looper;
import android.os.PowerManager;
import android.os.SystemClock;
import android.os.VibrationAttributes;
import android.os.VibrationEffect;
import android.os.Vibrator;
import android.text.format.DateFormat;
import android.util.Log;
import android.webkit.CookieManager;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;
import androidx.core.app.NotificationCompat;
import androidx.core.app.NotificationManagerCompat;
import androidx.core.content.ContextCompat;
import androidx.core.location.LocationCompat;
import androidx.core.location.LocationManagerCompat;

import org.json.JSONException;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.Date;
import java.util.HashMap;
import java.util.Map;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * Keeps checking that a checked-in student is still in class while the phone is locked or the app
 * is in the background. It runs only from check-in until the class session ends, always with a
 * visible notification, and never starts by itself. While the app is on screen the page checks.
 */
public class ClassLocationService extends Service implements LocationListener {
    /** Set by the activity. The page does the checks while this is true. */
    static volatile boolean appVisible = false;

    private static final String TAG = "ClassLocation";
    private static final String CHANNEL_ID = "class_location";
    private static final int NOTIFICATION_ID = 2;
    private static final long CHECK_EVERY_MS = 45_000;
    private static final long FIX_EVERY_MS = 15_000;
    private static final long FIX_MAX_AGE_MS = 25_000;
    private static final long MOCK_MAX_AGE_MS = 120_000;
    private static final long LONGEST_CLASS_MS = 12 * 60 * 60 * 1000L;

    private final Handler handler = new Handler(Looper.getMainLooper());
    private final ExecutorService network = Executors.newSingleThreadExecutor();
    private final Map<String, Location> fixes = new HashMap<>();
    private final Runnable check = this::check;
    private PowerManager.WakeLock wakeLock;
    private LocationManager locations;
    private boolean listening;
    private boolean sending;
    private boolean finished;
    private long sessionId;
    private long endsAt;
    private String subject = "";
    private String csrf = "";
    private String deviceKey = "";
    private String userAgent = "";

    /** @return false when the phone does not allow it, so the page is still the only check. */
    static boolean start(@NonNull Context context, @Nullable String details, @NonNull String userAgent) {
        try {
            JSONObject values = new JSONObject(details == null ? "" : details);
            long end = values.getLong("ends_at") * 1000L;
            long left = end - System.currentTimeMillis();
            // No visible notification, no check.
            if (values.getLong("session_id") <= 0 || left <= 0 || left > LONGEST_CLASS_MS || !mayLocate(context)
                    || !NotificationManagerCompat.from(context).areNotificationsEnabled()) {
                return false;
            }
            // The app is on screen here, so an ordinary start is allowed and a quick stop is safe.
            context.startService(new Intent(context, ClassLocationService.class)
                    .putExtra("session_id", values.getLong("session_id"))
                    .putExtra("ends_at", end)
                    .putExtra("subject", values.optString("subject"))
                    .putExtra("csrf", values.optString("csrf"))
                    .putExtra("device_key", values.optString("device_key"))
                    .putExtra("user_agent", userAgent));
            return true;
        } catch (JSONException | IllegalStateException | SecurityException e) {
            Log.w(TAG, "Class location check could not start", e);
            return false;
        }
    }

    static void stop(@NonNull Context context) {
        context.stopService(new Intent(context, ClassLocationService.class));
    }

    /** Alarm vibration, because the ordinary kind does nothing on a phone set to silent. */
    static void vibrate(@NonNull Context context) {
        Vibrator vibrator = (Vibrator) context.getSystemService(Context.VIBRATOR_SERVICE);
        if (vibrator == null || !vibrator.hasVibrator()) {
            return;
        }
        long[] pattern = {0, 500, 200, 500, 200, 800};
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            vibrator.vibrate(VibrationEffect.createWaveform(pattern, -1),
                    VibrationAttributes.createForUsage(VibrationAttributes.USAGE_ALARM));
            return;
        }
        AudioAttributes alarm = new AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_ALARM).build();
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            vibrator.vibrate(VibrationEffect.createWaveform(pattern, -1), alarm);
        } else {
            vibrator.vibrate(pattern, -1, alarm);
        }
    }

    @Nullable
    @Override
    public IBinder onBind(Intent intent) {
        return null;
    }

    @Override
    public int onStartCommand(Intent intent, int flags, int startId) {
        if (intent == null) {
            stopSelf();
            return START_NOT_STICKY;
        }
        long id = intent.getLongExtra("session_id", 0);
        boolean sameClass = id == sessionId;
        sessionId = id;
        endsAt = intent.getLongExtra("ends_at", 0);
        subject = text(intent, "subject");
        csrf = text(intent, "csrf");
        deviceKey = text(intent, "device_key");
        userAgent = text(intent, "user_agent");

        try {
            Notification notification = notification(watchingText());
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                startForeground(NOTIFICATION_ID, notification, ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION);
            } else {
                startForeground(NOTIFICATION_ID, notification);
            }
        } catch (RuntimeException e) {
            // Android refuses when the location permission was just taken away.
            Log.w(TAG, "Android did not allow the class location check", e);
            stopSelf();
            return START_NOT_STICKY;
        }

        listen();
        holdAwake();
        if (!sameClass) {
            handler.removeCallbacks(check);
            handler.postDelayed(check, CHECK_EVERY_MS);
        }
        // Android may not restart this in the background, where it could not use location anyway.
        return START_NOT_STICKY;
    }

    @Override
    public void onDestroy() {
        finished = true;
        handler.removeCallbacks(check);
        if (locations != null) {
            locations.removeUpdates(this);
        }
        if (wakeLock != null && wakeLock.isHeld()) {
            wakeLock.release();
        }
        network.shutdown();
        super.onDestroy();
    }

    private void check() {
        if (finished) {
            return;
        }
        if (System.currentTimeMillis() >= endsAt) {
            stopSelf();
            return;
        }
        handler.postDelayed(check, CHECK_EVERY_MS);
        if (appVisible) {
            show(watchingText());
            return;
        }
        if (sending) {
            return;
        }
        listen(); // Location may have been switched on again.
        sending = true;
        JSONObject reading = reading();
        network.execute(() -> {
            JSONObject answer = send(reading);
            handler.post(() -> {
                sending = false;
                if (!finished && answer != null) {
                    handle(answer, reading.has("error_code"));
                }
            });
        });
    }

    private JSONObject reading() {
        JSONObject body = new JSONObject();
        try {
            body.put("session_id", sessionId).put("device_key", deviceKey).put("device_fingerprint", deviceKey);
            if (!mayLocate(this)) {
                return body.put("error_code", "permission_denied");
            }
            if (locations == null || !LocationManagerCompat.isLocationEnabled(locations)) {
                return body.put("error_code", "position_unavailable");
            }
            Location fix = bestFix();
            if (fix == null) {
                return body.put("error_code", "weak_signal");
            }
            return body.put("latitude", fix.getLatitude()).put("longitude", fix.getLongitude())
                    .put("accuracy", fix.getAccuracy()).put("location_timestamp_ms", fix.getTime())
                    .put("location_is_mock", LocationCompat.isMock(fix));
        } catch (JSONException e) {
            throw new IllegalStateException(e);
        }
    }

    /** True when the last position of this phone came from a fake GPS app, as Android itself reports it. */
    static boolean isMocked(Context context) {
        LocationManager manager = (LocationManager) context.getSystemService(Context.LOCATION_SERVICE);
        if (manager == null || !mayLocate(context)) {
            return false;
        }
        for (String provider : manager.getAllProviders()) {
            try {
                Location last = manager.getLastKnownLocation(provider);
                if (last != null && LocationCompat.isMock(last)
                        && SystemClock.elapsedRealtimeNanos() - last.getElapsedRealtimeNanos() <= MOCK_MAX_AGE_MS * 1_000_000L) {
                    return true;
                }
            } catch (SecurityException | IllegalArgumentException e) {
                Log.w(TAG, "No last position from " + provider, e);
            }
        }
        return false;
    }

    /** The most exact recent position, or null when there is none or when the sources contradict each other. */
    @Nullable
    private Location bestFix() {
        Location best = null;
        for (Location fix : fixes.values()) {
            if (isRecent(fix) && (best == null || fix.getAccuracy() < best.getAccuracy())) {
                best = fix;
            }
        }
        if (best == null) {
            return null;
        }
        for (Location fix : fixes.values()) {
            if (isRecent(fix) && best.distanceTo(fix) > Math.max(60f, best.getAccuracy() + fix.getAccuracy())) {
                return null;
            }
        }
        return best;
    }

    private static boolean isRecent(Location fix) {
        return fix.hasAccuracy()
                && SystemClock.elapsedRealtimeNanos() - fix.getElapsedRealtimeNanos() <= FIX_MAX_AGE_MS * 1_000_000L;
    }

    /** @return the server's answer, or null when it could not be reached and the next check tries again. */
    @Nullable
    private JSONObject send(JSONObject body) {
        HttpURLConnection connection = null;
        try {
            connection = (HttpURLConnection) new URL(MainActivity.APP_URL + "/student/presence-verify").openConnection();
            connection.setRequestMethod("POST");
            connection.setConnectTimeout(10_000);
            connection.setReadTimeout(15_000);
            connection.setInstanceFollowRedirects(false);
            connection.setDoOutput(true);
            connection.setRequestProperty("Content-Type", "application/json");
            connection.setRequestProperty("Accept", "application/json");
            connection.setRequestProperty("X-Requested-With", "XMLHttpRequest");
            connection.setRequestProperty("X-CSRF-TOKEN", csrf);
            connection.setRequestProperty("X-Device-Key", deviceKey);
            connection.setRequestProperty("X-Device-Fingerprint", deviceKey);
            connection.setRequestProperty("User-Agent", userAgent);
            String cookies = CookieManager.getInstance().getCookie(MainActivity.APP_URL);
            if (cookies != null) {
                connection.setRequestProperty("Cookie", cookies);
            }
            try (OutputStream out = connection.getOutputStream()) {
                out.write(body.toString().getBytes(StandardCharsets.UTF_8));
            }
            int code = connection.getResponseCode();
            if (code == 401 || code == 404 || code == 419 || (code >= 300 && code < 400)) {
                // Signed out, or the check-in is gone.
                return new JSONObject().put("session_active", false);
            }
            if (code != 200) {
                return null;
            }
            try (InputStream in = connection.getInputStream()) {
                ByteArrayOutputStream text = new ByteArrayOutputStream();
                byte[] part = new byte[4096];
                for (int read; (read = in.read(part)) != -1; ) {
                    text.write(part, 0, read);
                }
                return new JSONObject(text.toString("UTF-8"));
            }
        } catch (IOException | JSONException e) {
            Log.w(TAG, "Class location check was not sent", e);
            return null;
        } finally {
            if (connection != null) {
                connection.disconnect();
            }
        }
    }

    private void handle(JSONObject answer, boolean withoutPosition) {
        String state = answer.optString("monitoring_status");
        if (!answer.optBoolean("session_active", true)) {
            stopSelf();
            return;
        }
        switch (state) {
            case "escaped":
                vibrate(this);
                stopSelf();
                break;
            case "completed":
            case "disabled":
            case "peer_verified":
            case "manual_verified":
                stopSelf();
                break;
            case "warning":
                // The page takes over, and may already show this, when the app was just opened.
                if (!appVisible) {
                    vibrate(this);
                }
                int minutes = Math.max(1, (int) Math.ceil(answer.optInt("remaining_grace_seconds", 60) / 60.0));
                String limit = getResources().getQuantityString(R.plurals.class_location_minutes, minutes, minutes);
                show(getString(withoutPosition ? R.string.class_location_blocked : R.string.class_location_left, limit));
                break;
            default:
                show(watchingText());
        }
    }

    private void listen() {
        if (listening && locations != null && LocationManagerCompat.isLocationEnabled(locations)) {
            return;
        }
        locations = (LocationManager) getSystemService(Context.LOCATION_SERVICE);
        listening = false;
        if (locations == null || !mayLocate(this) || !LocationManagerCompat.isLocationEnabled(locations)) {
            return;
        }
        locations.removeUpdates(this);
        for (String provider : new String[]{LocationManager.GPS_PROVIDER, LocationManager.NETWORK_PROVIDER}) {
            try {
                if (locations.getAllProviders().contains(provider)) {
                    locations.requestLocationUpdates(provider, FIX_EVERY_MS, 0f, this, Looper.getMainLooper());
                    listening = true;
                }
            } catch (SecurityException | IllegalArgumentException e) {
                Log.w(TAG, "No updates from " + provider, e);
            }
        }
    }

    @Override
    public void onLocationChanged(@NonNull Location location) {
        if (location.getProvider() != null) {
            fixes.put(location.getProvider(), location);
        }
    }

    // Older Android versions call these and crash when they are missing.
    @Override
    public void onStatusChanged(String provider, int status, Bundle extras) {
    }

    @Override
    public void onProviderEnabled(@NonNull String provider) {
    }

    @Override
    public void onProviderDisabled(@NonNull String provider) {
        fixes.remove(provider);
        listening = false;
    }

    private void holdAwake() {
        PowerManager power = (PowerManager) getSystemService(Context.POWER_SERVICE);
        if (wakeLock == null && power != null) {
            wakeLock = power.newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "attendance:class-location");
            wakeLock.setReferenceCounted(false);
        }
        if (wakeLock != null) {
            wakeLock.acquire(Math.max(1_000, endsAt - System.currentTimeMillis()));
        }
    }

    private String watchingText() {
        return getString(R.string.class_location_on, DateFormat.getTimeFormat(this).format(new Date(endsAt)));
    }

    private void show(String text) {
        if (!finished) {
            getSystemService(NotificationManager.class).notify(NOTIFICATION_ID, notification(text));
        }
    }

    private Notification notification(String text) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            // Quiet: this notification only shows that the check is on.
            getSystemService(NotificationManager.class).createNotificationChannel(new NotificationChannel(
                    CHANNEL_ID, getString(R.string.class_location_channel), NotificationManager.IMPORTANCE_LOW));
        }
        return new NotificationCompat.Builder(this, CHANNEL_ID)
                .setSmallIcon(R.drawable.ic_notification)
                .setColor(ContextCompat.getColor(this, R.color.accent))
                .setContentTitle(subject.isEmpty() ? getString(R.string.class_location_channel) : subject)
                .setContentText(text)
                .setStyle(new NotificationCompat.BigTextStyle().bigText(text))
                .setOngoing(true)
                .setOnlyAlertOnce(true)
                .setShowWhen(false)
                .setForegroundServiceBehavior(NotificationCompat.FOREGROUND_SERVICE_IMMEDIATE)
                .setContentIntent(PendingIntent.getActivity(this, 1, new Intent(this, MainActivity.class),
                        PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE))
                .build();
    }

    private static boolean mayLocate(Context context) {
        return ContextCompat.checkSelfPermission(context, Manifest.permission.ACCESS_FINE_LOCATION)
                == PackageManager.PERMISSION_GRANTED;
    }

    private static String text(Intent intent, String key) {
        String value = intent.getStringExtra(key);
        return value == null ? "" : value;
    }
}
