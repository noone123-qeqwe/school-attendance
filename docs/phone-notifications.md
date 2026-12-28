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

- `notifications:send-to-phones` runs every minute and sends unsent alerts from the last 15 minutes
  (`notifications.pushed_at`). Several alerts for one person arrive as one notification.
- The text never names a student, class or reason, because anyone nearby can read a lock screen.
- Quiet types are listed in `config/phone_notifications.php`. People who switched alerts off get none.
- A phone belongs to one sign-in. Signing out, removing the device or signing in as someone else stops the alerts.

## Building the app

Sign releases with the same key as the published app, or phones refuse the update. Raise `versionCode`, build
`:app:assembleRelease`, copy the result to `public/downloads/SmartAttendance.apk` and run
`php scripts/sync-native-release.php --android`.
