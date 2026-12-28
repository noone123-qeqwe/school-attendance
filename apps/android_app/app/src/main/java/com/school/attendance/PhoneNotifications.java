package com.school.attendance;

import android.Manifest;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.os.Build;
import android.util.Log;

import androidx.annotation.NonNull;
import androidx.annotation.Nullable;
import androidx.core.app.NotificationCompat;
import androidx.core.app.NotificationManagerCompat;
import androidx.core.content.ContextCompat;

import com.google.firebase.FirebaseApp;
import com.google.firebase.FirebaseOptions;
import com.google.firebase.messaging.FirebaseMessaging;

import org.json.JSONException;
import org.json.JSONObject;

/**
 * Firebase is set up with values from the website instead of a file inside the app,
 * so the school can create or change its Firebase project without a new app version.
 */
final class PhoneNotifications {
    /** Present on the intent that opens the app from an alert. */
    static final String OPENED_FROM_ALERT = "attendance_alert";
    static final String CHANNEL_ID = "attendance_alerts";

    private static final String TAG = "PhoneNotifications";
    private static final String PREFS = "phone_notifications";
    private static final String FIREBASE_KEY = "firebase";
    private static final int ALERT_ID = 1;

    interface TokenListener {
        void onToken(@NonNull String token);
    }

    private PhoneNotifications() {
    }

    static void restore(@NonNull Context context) {
        String saved = prefs(context).getString(FIREBASE_KEY, null);
        if (saved != null) {
            start(context, saved);
        }
    }

    /** Called when someone is signed in on their own phone. */
    static void enable(@NonNull Context context, @Nullable String firebase, @NonNull TokenListener listener) {
        if (firebase == null || !start(context, firebase)) {
            return;
        }
        prefs(context).edit().putString(FIREBASE_KEY, firebase).apply();
        FirebaseMessaging.getInstance().getToken().addOnCompleteListener(task -> {
            if (task.isSuccessful() && task.getResult() != null) {
                listener.onToken(task.getResult());
            } else {
                Log.w(TAG, "No notification token", task.getException());
            }
        });
    }

    /** Called when nobody is signed in, so the next person never gets someone else's alerts. */
    static void disable(@NonNull Context context) {
        if (!prefs(context).contains(FIREBASE_KEY)) {
            return;
        }
        prefs(context).edit().remove(FIREBASE_KEY).apply();
        NotificationManagerCompat.from(context).cancelAll();
        if (!FirebaseApp.getApps(context).isEmpty()) {
            FirebaseMessaging.getInstance().deleteToken();
        }
    }

    static void show(@NonNull Context context, @Nullable String title, @Nullable String body) {
        if (title == null || (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU
                && ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS)
                != PackageManager.PERMISSION_GRANTED)) {
            return;
        }
        Intent open = new Intent(context, MainActivity.class)
                .putExtra(OPENED_FROM_ALERT, "1")
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        NotificationManagerCompat.from(context).notify(CHANNEL_ID, ALERT_ID,
                new NotificationCompat.Builder(context, CHANNEL_ID)
                        .setSmallIcon(R.drawable.ic_notification)
                        .setColor(ContextCompat.getColor(context, R.color.accent))
                        .setContentTitle(title)
                        .setContentText(body)
                        .setPriority(NotificationCompat.PRIORITY_HIGH)
                        .setVisibility(NotificationCompat.VISIBILITY_PRIVATE)
                        .setAutoCancel(true)
                        .setContentIntent(PendingIntent.getActivity(context, 0, open,
                                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE))
                        .build());
    }

    private static synchronized boolean start(Context context, String firebase) {
        try {
            JSONObject values = new JSONObject(firebase);
            FirebaseOptions options = new FirebaseOptions.Builder()
                    .setProjectId(values.getString("projectId"))
                    .setGcmSenderId(values.getString("senderId"))
                    .setApplicationId(values.getString("appId"))
                    .setApiKey(values.getString("apiKey"))
                    .build();
            if (!FirebaseApp.getApps(context).isEmpty()) {
                FirebaseApp current = FirebaseApp.getInstance();
                if (current.getOptions().equals(options)) {
                    return true;
                }
                current.delete();
            }
            FirebaseApp.initializeApp(context.getApplicationContext(), options);
            createChannel(context);
            return true;
        } catch (JSONException | IllegalArgumentException | IllegalStateException e) {
            Log.w(TAG, "Firebase settings were not accepted", e);
            return false;
        }
    }

    private static void createChannel(Context context) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            NotificationChannel channel = new NotificationChannel(CHANNEL_ID,
                    context.getString(R.string.notification_channel), NotificationManager.IMPORTANCE_HIGH);
            context.getSystemService(NotificationManager.class).createNotificationChannel(channel);
        }
    }

    private static SharedPreferences prefs(Context context) {
        return context.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }
}
