# Sign-in devices

## How it works

Sign in normally, then open **Manage devices** from the account menu or the sign-in devices card in Settings. Students will find the card under **Attendance device**. On a private browser, select **Authorize this browser**, name it, and confirm your password. Authorization takes effect immediately. It does not keep the current session signed in. On subsequent sign-ins, enter the account identifier and check **Remember me** if desired.

Each browser profile and app WebView has separate storage. Authorize each one separately. Unrecognized browsers, blocked storage, unavailable Web Crypto, and cleared site data use temporary sign-in. On a borrowed phone, sign out of the owner's account first, use the temporary session, decline any browser password-manager prompts, and sign out before returning the phone.

**Revoke** removes one browser authorization for the current account. This signs out the current browser if selected, blocks the remote browser on its next server request, and prevents future automatic sign-in. Logging out alone keeps the authorization for next time. Biometric sign-in credentials and school check-in device bindings are separate. Registration or revocation here never moves a student's attendance binding, changes school anti-proxy rules, or enrolls a face or fingerprint.

## Implementation

- The shared login page starts with the temporary indicator. Web Crypto generates a non-exportable RSA signing key in IndexedDB only during explicit authorization. The key identifies a browser profile, not the physical phone. No account identifier or password is stored alongside it.
- The server verifies a one-use, session-scoped challenge and checks the account and public key together. A successful check returns a short-lived, single-use ticket. Password and biometric login recheck ownership against the authenticated account. Recovery and initial registration remain temporary. Neither a client-provided device ID nor a preference cookie grants trust.
- When explicitly checked, a separate encrypted HttpOnly cookie and a fresh signature are required to resume. The server checks a per-device validator, fixed expiry, account security changes and revocation, then rotates the secret. The login key is never sufficient by itself. Admin access still requires the existing IP and second-factor checks.
- The mobile token API starts temporary. A client promoting an API session must request a challenge from POST /api/device-usage/challenge and submit the current password, personal mode, challenge, Base64 SPKI public_key and Base64 signature to POST /api/device-usage. The signature uses RSASSA-PKCS1-v1_5 with SHA-256 over the ASCII challenge. The key must already be authorized for that account. Existing unsigned persistent grants cannot be reused.
- Login device management uses account-scoped queries, password confirmation, CSRF protection and throttling. Device names and last-used dates are visible only after sign-in. Each device supports one remembered web grant and one personal API token at a time.

## Operations

Run the included Laravel migration before serving requests, use HTTPS, and share the server session and cache stores across instances. A shared application key is required. Existing users will need to authorize their private browsers once. No prior cookie-only choice is upgraded automatically.

| Setting | Default |
| --- | --- |
| TEMPORARY_DEVICE_IDLE_MINUTES | 15 minutes |
| TEMPORARY_DEVICE_MAX_HOURS | 8 hours |
| PERSONAL_DEVICE_IDLE_MINUTES | 120 minutes for an unchecked session |
| PERSONAL_DEVICE_REMEMBER_DAYS | 30 days from explicit opt-in |

Run the PHP suites AuthorizedLoginDevicesTest, BorrowedDeviceLoginTest, SharedDeviceBiometricTest, WebAuthnBiometricFlowTest, and LoginPageUiTest. The Chrome regression in tests/browser/borrowed-device-login.mjs needs an isolated server, two disposable approved student accounts, DEVICE_TEST_URL, and DEVICE_TEST_USER_1, DEVICE_TEST_PASSWORD_1, DEVICE_TEST_USER_2, DEVICE_TEST_PASSWORD_2. It creates and revokes a test authorization and restarts a disposable browser profile. Set DEVICE_TEST_SCREENSHOTS only for disposable fixtures.
