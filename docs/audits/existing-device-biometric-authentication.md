# Can Device 2's existing biometrics open Account 1?

**No cross-account access was observed.** Device 2 held only Account 2's credential in the software checks. Selecting Account 1 stopped the native sign-in flow before a password or device prompt. The server also rejected a response signed by Account 2's key, even with Account 1's correct password. Physical fingerprint and native face prompts remain **unverified**.

This checks a different starting condition from the [shared-device enrollment audit](shared-device-biometric-authentication.md), which deliberately linked a second key to Account 1. In this audit no Account 1 key was added on Device 2, no OS biometrics were added and no successful biometric response was simulated.

## What each method proves

| Method | Evidence required | Limit |
| --- | --- | --- |
| Android fingerprint | Android accepts an eligible strong biometric and authorizes a specific signing operation. | No enrolled finger or person's identity is returned. |
| Android native face | A face sensor eligible for strong authentication may authorize the same operation. | A face unlock that only qualifies as weak cannot satisfy this prompt. The app cannot choose whose face Android accepts. |
| Account credential | A signature on the fresh server challenge using an active key allowed for the selected account. | On a shared Android profile another authorized person may be able to unlock that key. |
| Account password | Knowledge of the selected account's password. | Knowledge alone cannot complete the device-key flow. The existing password sign-in route is separately available. |
| Application camera | A live capture that passes quality, liveness and identity comparison against the selected account's encrypted reference. | Detecting a face or finding a similar still image is insufficient for login. |

**Important boundary.** If Account 1 already has a usable app key on Device 2, Android may allow User 2's existing strong fingerprint or eligible native face to unlock that key. The device route still requires Account 1's password. Someone with both factors could gain access without User 1 being physically present. The app cannot determine which person unlocked a device key. A phone with only Account 2's key lacks the required Account 1 credential. No device prompt alone identifies a student.

Android's [authentication result](https://developer.android.com/reference/androidx/biometric/BiometricPrompt.AuthenticationResult) exposes the authentication category and associated cryptographic operation. [Android biometric guidance](https://developer.android.com/identity/sign-in/biometric-auth) describes the strong authenticator class. [WebAuthn user verification](https://www.w3.org/TR/webauthn-3/#user-verification) explains the shared-authenticator limitation.

## Observed results

The isolated test database held two student fixtures and distinct public keys. The mobile Edge profile at 390 × 844 represented Device 2. Desktop Chrome at 1440 × 920 represented Device 1. Each profile used a read-only test bridge that could report only its owner's credential ID. It recorded any prompt request and could neither sign a challenge nor approve authentication. The login page, account lookups, password authentication, sessions, credential listings and logout ran through Laravel. A separate server test used real P-256 signatures from ephemeral fixture keys. No live school data or physical devices were accessed.

| Scenario | Observed outcome |
| --- | --- |
| A · Account 1 on Device 1 | The account key was eligible and the screen requested the password. Actual password sign-in returned Account 1's credential only. Biometric completion was left unverified. |
| B · Account 1 on Device 2, before any sign-in | Account 1's allow list contained no Device 2 match. The screen offered camera verification, password and optional setup. No OS prompt, signed login or registration was requested. Neither a fingerprint nor a native face could be tested physically. |
| C · Account 2 on Device 2 | Account 2's own key was eligible. Password sign-in returned only Account 2's credential. Biometric completion was left unverified. |
| D · Both directions | Each other-account key was rejected with HTTP 401 and no user or redirect. The unsigned legacy native endpoint returned HTTP 403 for both fingerprint and face requests. Neither key counter changed. |
| E · Account changes on Device 2 | Password sign-in and explicit logout alternated between accounts. Each account saw exactly one owned credential. Login hints cleared. Repeating B still found no Account 1 key. Session, challenge, preview and sample isolation tests passed. |

### Application camera results

Two public test portraits supplied independent encrypted reference fixtures. YuNet located faces, SFace compared identity and the anti-spoof model evaluated the still-image sequences. The thresholds remained 0.363 for comparison and 0.90 for presentation attack detection. No live enrollment was performed.

| Probe | Account 1 reference | Account 2 reference |
| --- | --- | --- |
| Portrait 1 | 0.9845, similar | 0.1856, mismatch |
| Portrait 2 | 0.2187, mismatch | 0.9767, similar |

The same-person scores used different crops of a single photograph and stayed the same across device contexts. Both other-person probes produced `BIOMETRIC_MISMATCH` in the comparison component. All six full sign-in attempts with stills returned HTTP 422 and `LIVENESS_UNCERTAIN`. These are negative controls. They do not establish live acceptance rates, accuracy on new captures or protection against every presentation attack.

## Implementation findings and corrections

- **Native check.** `MainActivity` uses AndroidX BiometricManager and BiometricPrompt, a per-operation CryptoObject signature and Android Keystore EC keys. It checks the relying party, local key metadata, secure hardware enforcement, per-use authorization and the returned signature object. New keys request invalidation on biometric enrollment changes. [Android KeyInfo](https://developer.android.com/reference/android/security/keystore/KeyInfo#isUserAuthenticationRequirementEnforcedBySecureHardware()) describes the enforcement flag. Hardware properties were inspected in code, without device attestation.
- **Confirmed availability defect.** The Android availability helper treated an empty account list as permission to search all local keys. The actual signing path already rejected an empty list. Account lookup now requires a nonempty list on the app origin. General capability detection remains separate. This was a misleading readiness result, with no demonstrated authorization bypass.
- **Confirmed login ordering defect.** With a key on another device, the page previously asked for the password before checking whether this Android profile had an eligible key. It now checks the selected account first, puts the app camera and password ahead of setup, and identifies the native prompt as unlocking a device key. The signing path checks the key again. Browser-only WebAuthn clients still use the server's credential list.
- **Server enforcement.** `WebAuthnController` and `WebauthnService` bind the account, challenge, allowed IDs, credential owner, signature and password. The generic native endpoint cannot establish a session. No change to these permissions, credentials, schema, attendance binding or thresholds was needed.
- **Enrollment and switching.** Existing protections checked in `SharedDeviceBiometricTest` include password confirmation, rejection of supplied foreign IDs, session-bound enrollment and login challenges, separate references and encrypted caches, and invalidation on logout or new sign-in. A password login on a borrowed phone neither provisions a device key nor authorizes changing an existing attendance binding.

## Verification scope

The Vite production build, Android debug Java compilation, standalone Android readiness checks, 17 targeted JavaScript tests and 14 targeted PHP tests with 280 assertions passed. The isolated Laravel run with the actual face models passed an additional 31 assertions. The UI checks used Edge 159 and Chrome 158. Both sign-in layouts fit the tested viewports without horizontal overflow.

The focused PHP checks include `test_borrowed_phone_with_only_its_owners_key_cannot_sign_in_to_the_selected_account` in `WebAuthnBiometricFlowTest` and the session and ownership cases in `SharedDeviceBiometricTest`. The browser regressions live in `tests/js/biometric-login.test.cjs` and `tests/js/device-passkey-capabilities.test.cjs`. The two-way camera comparison is reproducible with `tests/python/benchmark_frontal_face.py` and the local models and public fixtures listed in the earlier audit.

No physical phone was connected. To close the hardware gap, use two consenting test participants with already provisioned phones. Before the first attempt confirm Device 2 holds only Account 2's key. Test Account 1 there before any setup, then reverse the accounts. Record whether a prompt appears, which account opens and whether logout clears the session. Test fingerprint and eligible native face on appropriate hardware separately, and test app camera verification separately with live participants. Do not infer the specific biometric modality from a generic Android success event.
