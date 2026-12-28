package com.school.attendance;

import android.app.Application;

public class AttendanceApplication extends Application {
    @Override
    public void onCreate() {
        super.onCreate();
        // Also runs when a notification starts the app in the background.
        PhoneNotifications.restore(this);
    }
}
