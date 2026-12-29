# Phone notifications

New alerts are sent to phones with the installed Android app through Firebase Cloud Messaging.
Browsers and iPhones are not covered.

## Setup

1. In the [Firebase console](https://console.firebase.google.com) create a project. Analytics is not needed.
2. Add an Android app with the package name `com.school.attendance` and download `google-services.json`.
3. Project settings, Service accounts, Generate new private key. This file is a secret: never commit it.
4. On the server set two environment variables to the full text of the files (plain or base64):
   - `FIREBASE_ANDROID_CONFIG`: `google-services.json`
   - `FIREBASE_SERVICE_ACCOUNT`: the private key file
5. Each person updates the app, allows notifications, and signs in on a phone authorised as their own.
   The phone then shows "Notifications are on".

The app gets its Firebase settings from the website, so changing the project needs no new app version.

## How it works

- Saving an alert queues `SendNewPhoneAlerts`, which sends it within seconds. As a backup,
  `notifications:send-to-phones` runs every minute and sends unsent alerts from the last 15 minutes
  (`notifications.pushed_at`). Several alerts for one person arrive as one notification.
- The phone shows what the alert says, including names and classes. To hide that on the lock screen, people
  choose "Hide sensitive content" in the phone's settings. Types in `private_types` never show their text.
- The text passes through Google's servers on its way to the phone.
- Quiet types are listed in `config/phone_notifications.php`. People who switched alerts off get none.
- A phone belongs to one sign-in. Signing out, removing the device or signing in as someone else stops the alerts.

## Location check during class

- `ClassLocationService` in the app checks every 45 seconds while the app is in the background or the phone is
  locked. While the app is on screen, the page does it (`student-presence-guardian.blade.php`).
- It starts from the page after check-in, only when the session has a radius, and never without location and
  notification permission. It stops when the session ends, the student is marked Escaped or signs out.
- Leaving the area vibrates the phone, also on silent, and `LeftClassroomAlert` saves the alert that is pushed.

## Building the app

Sign releases with the same key as the published app, or phones refuse the update. Raise `versionCode`, build
`:app:assembleRelease`, copy the result to `public/downloads/SmartAttendance.apk` and run
`php scripts/sync-native-release.php --android`.
