package com.school.attendance;

import androidx.annotation.NonNull;

import com.google.firebase.messaging.FirebaseMessagingService;
import com.google.firebase.messaging.RemoteMessage;

/** Android shows alerts itself while the app is closed. This shows them while it is open. */
public class AttendanceMessagingService extends FirebaseMessagingService {
    @Override
    public void onMessageReceived(@NonNull RemoteMessage message) {
        RemoteMessage.Notification alert = message.getNotification();
        if (alert != null) {
            PhoneNotifications.show(this, alert.getTitle(), alert.getBody());
        }
    }

    @Override
    public void onNewToken(@NonNull String token) {
        // The website asks for the current token the next time the app is opened.
    }
}
