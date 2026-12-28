<?php

/*
 * Notifications on phones with the installed Android app, sent through Firebase.
 * Both values are JSON files from the Firebase console, pasted as text or as base64.
 * Without them nothing is sent and the app is not asked to register.
 */
return [
    // Secret. Project settings, Service accounts, Generate new private key.
    'service_account' => env('FIREBASE_SERVICE_ACCOUNT'),

    // google-services.json for the Android app.
    'android' => env('FIREBASE_ANDROID_CONFIG'),

    'android_package' => 'com.school.attendance',

    // An alert older than this is not worth interrupting anyone for.
    'max_age_minutes' => 15,

    // Alerts that repeat what the person just did, or that go out with every release.
    'quiet_types' => ['system_update', 'attendance_recorded', 'attendance_qr_*', 'attendance_session_*'],

    // The phone shows only that there is an alert, not what it says.
    'private_types' => ['security_alert', 'device_binding'],
];
