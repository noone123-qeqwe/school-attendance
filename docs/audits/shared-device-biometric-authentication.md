# Shared-device biometric authentication audit

**Decision** — A student can use a borrowed device for their own account. The student must sign out before handing it back. A successful device prompt alone cannot establish which student touched the sensor. The app now requires the selected account's password as well as its verified key for device sign-in, including on personal devices. A physical phone cannot reliably declare whether other people can unlock its keys.

## Results

Two independent student fixtures used isolated SQLite databases, Chrome 158 at 1440 × 920 and Edge 159 at 390 × 844. Each browser had a separate software WebAuthn authenticator. Edge served as the shared browser. The server verified actual public-key signatures. No production accounts, student images or physical biometric readers were used.

| Scenario | Observed result | Limit of the check |
| --- | --- | --- |
| A · Student 1 in Chrome | Password sign-in, key registration, logout and sign-in with the key and correct password succeeded as Student 1. | Software key only. |
| B · Student 1 in Student 2's Edge profile | Student 1 signed in and registered a second, distinct key. After logout, the account opened as Student 1. The original attendance binding stayed with the original device in the binding test. | Signing in does not authorize a change of attendance device. |
| C · Student 2 in Edge | Student 2 registered their own key and could sign in both before and after Student 1 used Edge. | The two keys coexist in one browser profile. |
| D · Both cross-account directions | A different account's signed credential was rejected. A correct key without a password or with the other account's password was also rejected. Neither cross-account face comparison reached the match threshold. | These checks cannot measure population-wide false acceptance or identify a particular finger. |
| E · Switch accounts | Explicit logout cleared pending sign-in state and browser hints. The next account saw only its own credentials and face preview. Old challenges failed. Both enrollments remained stored. | Existing authorized sessions on other devices remain independent. |

### What a fingerprint verifies

Android uses AndroidX BiometricPrompt with a strong biometric, a CryptoObject and an Android Keystore signing key. The native bridge restricts key selection to the account's allowed credentials. The server verifies the signed challenge, origin, relying party, ownership, presence, user verification and counter. A raw native success notification cannot sign anyone in. Web browsers may offer other local unlock methods. Neither flow gives the school a fingerprint image or a reliable identity for the individual who unlocked the key. See [Android biometric authentication](https://developer.android.com/identity/sign-in/biometric-auth) and [WebAuthn user verification](https://www.w3.org/TR/webauthn-3/#user-verification).

A person who knows another student's password and can use their key may satisfy both checks. A device prompt during attendance authorizes a key in an existing authenticated session. It cannot prove physical presence of the named student. Attendance still applies the existing bound-device, QR, location and anti-proxy rules. Use the camera flow or staff verification where the individual must be checked. Avoid registering a permanent key on a borrowed device. Logout preserves enrolled credentials. Remove a temporary key from settings when finished.

### Camera tests

The controlled portraits were the public test fixtures in the scikit-image 0.24.0 and Matplotlib 3.9.2 wheels. Each probe was a different crop of the same still used by the fixture. The locally deployed YuNet, SFace and anti-spoof MN3 models ran with the existing cosine threshold of 0.363 and presentation attack threshold of 0.90.

| Probe | Student 1 reference | Student 2 reference |
| --- | --- | --- |
| Portrait 1 | 0.9845 · match | 0.1856 · mismatch |
| Portrait 2 | 0.2187 · mismatch | 0.9767 · match |

These scores are component checks. An isolated Laravel run separately stored the two encrypted reference fixtures and exercised the actual matcher against them. Both three-frame still-image enrollment attempts and all four five-frame login combinations returned `LIVENESS_UNCERTAIN` with HTTP 422. No still authenticated. The split-upload negative control also failed liveness as expected. A single picture per person cannot establish accuracy on new live captures. Existing tests with controlled matcher responses check application behavior only.

## Defects and corrections

- A second browser could overwrite the first browser's face login ticket. Tickets now use the account and a random session binding. The submitted challenge must also match the session digest. QR checks include the logged-in session and scan token. The account verification lock remains in place.
- Rotating a session ID left pending setup or login state behind. New options replace unfinished attempts. Successful web login clears previous biometric, device and privileged state. A different account cannot silently replace the current authenticated user. Explicit logout invalidates the session and clears browser hints. Android now removes the saved identifier on an empty value.
- The app previously accepted a device key alone for sign-in. The additional account password check protects shared OS profiles. The login UI does not pass passwords to the native authenticator. Remembering password or biometric sign-in requires explicit opt-in. Browser key lookup now works after local hints have been cleared.
- An open session alone could start a face replacement or add a device key. Authenticated enrollment now checks the current account password. The server rejects supplied student or user IDs. Enrollment still checks consent, role, liveness and reference version. A failed replacement preserves the prior reference.
- Registration previously checked only active credential IDs. A revoked ID remains owned by the original account. Registration serializes each normalized ID through transaction commit, rejects conflicting ownership and restores active status only for same-owner re-enrollment. Ambiguous legacy records fail verification and should be reviewed individually.
- Adding a sign-in key could silently change the attendance device. Setup now uses the normal binding rules. A device switch still requires the separate authorized binding flow.

## Permissions and client compatibility

| Actor | Permitted operation | Denied operation |
| --- | --- | --- |
| Signed-out person | Begin a fresh sign-in, or set up a device with the target account password and consent. | Enroll a camera face or read account records. |
| Active student | Manage their own credentials, preview their own encrypted face and start password-confirmed registration. | Select another student's enrollment, reuse another session's scan or silently transfer an attendance binding. |
| Teacher or parent | Use their own device key with their account password. | Use student-only camera enrollment. |
| Administrator | Use their own credential with the password and existing admin second-factor requirements. Administrator photo review remains separately authorized. | Skip admin second-factor checks through device setup. |

No schema migration or re-enrollment is required for valid existing keys. Both application and client changes should ship together. Older device-login clients need to handle `requires_password` from login options and send `current_password` on the final login request. Authenticated device registration sends it on registration. Camera enrollment sends it only when requesting a challenge. Guest setup keeps its existing password check. The updated Android app is needed for native saved-identifier deletion. Clearing hints leaves the OS credentials and attendance device ID intact.

## Repeatable checks

An isolated export of the staged code passed the Vite production build, 339 PHP tests with 5,903 assertions, and 135 JavaScript tests. The additional real-model Laravel run passed 29 assertions. In the shared Edge profile, each account's valid key paired with the other account's password returned HTTP 401, followed by HTTP 200 with the correct password.

- Run `php vendor/bin/phpunit` after building frontend assets with `npm run build`. The focused cases are in `SharedDeviceBiometricTest`, `WebAuthnBiometricFlowTest`, `PasskeySignInTest`, `FrontalFaceEnrollmentTest`, `FaceLoginVerificationTest` and `StudentQrScanLifecycleSimulationTest`.
- Run `node --test tests/js/*.test.cjs` for browser, native bridge and camera UI tests.
- Run `python tests/python/benchmark_frontal_face.py MODEL_DIRECTORY SCIKIT_IMAGE_WHEEL MATPLOTLIB_WHEEL --runs 1` for the two-way comparison and static controls. Supply local wheel archives and the three ONNX files.
- Android debug compilation and the standalone readiness and prompt error checks passed. No physical phone was attached. Before claiming hardware validation, repeat A through E on two supported phones using consenting test participants. Include the real camera, a fingerprint enrolled by each participant in the same OS profile, a canceled prompt, an incorrect password, explicit logout and a fresh sign-in. Confirm that neither person's fingerprint alone grants account access. Record only outcomes and test account labels.
