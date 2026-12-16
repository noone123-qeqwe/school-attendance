# Mobile viewport stability audit

Reviewed on 16 December 2026 against `ffec6bd7`. This change ships through the web frontend. It leaves the Android binary, login methods, branding, colors, images and navigation gestures intact.

## What moved

In `2cd1ad0e-f55a-4c55-b0ce-d63ab98a2d57.mp4`, compare the resting layout at 1.74 s with the top bar at 2.03–2.70 s. The header and card move down, and the footer slips out of sight. Around 3.03 s the content scrolls back under the bar. In `84e9c10b-a16a-4f7f-8428-f357506864b5.mp4` the header clips as the foreground scrolls around 2.23–3.53 s. The scene returns around 4.2 s. The recordings show the symptom but do not identify a specific Android build or prove which resize events fired.

## Findings before implementation

* The Android wrapper already draws edge to edge, uses transient bars, consumes window insets at the decor view and keeps cutout padding separate from keyboard padding. Its earlier correction in `6a28add7` filters navigation-sized keyboard reports. The manifest uses `adjustNothing`. The PWA requests fullscreen and pages use `viewport-fit=cover`. No additional gesture suppression was needed. See [Android immersive mode](https://developer.android.com/develop/ui/views/layout/immersive).
* The prior height lock covered only some immersive surfaces. In an ordinary mobile browser the login body's minimum height could exceed the shrinking document, introducing a second scroll range. A scroll then moved the header, fields, and footer over the fixed background. In all four portals the fixed body still followed a changing percentage height outside immersive mode. The flexible main region passed that change through to the navigation bar.
* Login's tablet height breakpoints and viewport-relative spacing could change independently of the locked body. Vertical centering amplified changes in card size. A smaller viewport crossed the 820 px rule even when the native-style body stayed still.
* Seven page and portal keyboard handlers competed with the shared script. They used different baselines, focus tests and scroll adjustments. Dialogs, sheets, notification surfaces and the command palette could also read a changing viewport or inset independently. There was no evidence that the app was remounting or replaying its entrance animation.

## Implementation and tradeoffs

The shared script takes a baseline before first paint. It uses the larger of the native reading and the current layout height to cover fractional-density rounding. Static safe areas come from the native cutout bridge or a CSS probe. Same-width bar events, page restoration and foregrounding reuse the baseline. Width changes and substantial screen-size changes refresh it. Fullscreen and orientation events refresh after the transition settles. A real mode change can reflow the layout once. Desktop window resizing remains responsive.

The stable height controls the scene and portal frame. A separate `--oc-usable-h` constrains forms and dialogs when a keyboard takes space. A focused editable field and a reduction greater than the existing 120 CSS px tolerance at normal zoom indicate keyboard use. The code accounts for browsers that resize only the visual viewport and WebViews that resize both. It checks focused fields as the keyboard opens and avoids writing unchanged height and inset values. See [Chrome's viewport behavior](https://developer.chrome.com/blog/viewport-resize-behavior/).

Mobile form pages scroll inside one fixed body. Portals retain their existing header, scrollable main and bottom navigation. Student Assistant and settings inherit their role layouts. The scanner and standalone biometric flow keep their separate scrolling rules. The login card uses the size of its own container for compact spacing. Existing CSS fallback units remain available.

Using `100dvh` everywhere would follow browser controls. Using only `100svh` can leave space unused, while `100lvh` alone can put controls under visible browser chrome. The login photo can cover the large viewport independently of the form. Freezing a single pixel height indefinitely would break rotation, keyboard use and resizing. Resetting document scroll on every focus or resume would discard intentional scrolling. See [MDN viewport lengths](https://developer.mozilla.org/en-US/docs/Web/CSS/Reference/Values/length).

## Measurements

Chrome ran local Laravel views with local styles, images where applicable and the shared viewport script. The isolated layout runs excluded unrelated scripts and network requests. The comparison used the same viewport changes against the starting revision and staged code. Distances are CSS pixels.

| Scenario | Before | After |
| --- | --- | --- |
| Browser login, 384 × 854 to 384 × 765, then request 89 px of document scroll | Scroll 89, card top 107 → 18, background top 0 | Scroll 0, card top 107, background top 0 |
| Native-like login, 384 × 854 to 384 × 765 | Card top stayed 128 | Stayed 128 |
| Native-like tablet, 768 × 880 to 768 × 791 | Card top 135 → 177 | Stayed 135 |
| Browser tablet, 820 × 830 to 820 × 741 before scroll | Card top 126 → 131 | Stayed 126 |
| Four mobile browser portal fixtures, 854 to 765 high | Navigation bottom 854 → 765 | Stayed 854, header top 0, main scroll 250 |
| Desktop, 1440 × 900 to 1440 × 811 | Card top 109 → 122 | Same responsive change |

* **Android WebView** — Android 16 API 36 emulator, 720 × 1600 at 300 dpi with a simulated cutout. A temporary test harness loaded a local login fixture into the existing 9.1.20 app. Gesture and three-button runs each included top and bottom swipes and three notification shade expansion and collapse cycles. The sampled header, card, password and footer coordinates stayed constant within each run. Document scroll stayed zero. The gesture run preceded the fractional-density correction. The three-button run used the corrected 854 px baseline and retained card top 133.63 and footer top 791.95 after visiting Settings and returning. Transient Android controls can cover the edges while visible.
* **Browser and fullscreen** — The Fullscreen API entered at 854 px and returned to 765 px after exit. Across 45 rapid simulated height changes the header, card, password, footer, background and scroll readings stayed stable. Rotation, return to portrait, a 320 × 600 screen with an intentionally scrollable footer, and a simulated fullscreen PWA display mode at 360 × 810 were exercised.
* **Forms and dialogs** — Login, registration and password recovery held their positions through five height changes. With a simulated 480 px keyboard viewport the focused fields ended at about 358, 288 and 257 px respectively. In landscape the password field ended at about 111 px within a 190 px viewport. The biometric dialog remained at 590 px with a height of 252 px. Long modal cards in all four role fixtures retained their dimensions and positions. The role fixtures used the portal markup structure, real styles and long content. They did not exercise every authenticated workflow.
* **Regression coverage** — The viewport tests include 80 repeated resize and resume sequences without extra style writes, screen and fullscreen changes, keyboard animation, zoom, hardware-keyboard focus and safe areas. The palette tests cover shared and standalone operation. Existing test expectations were aligned with the original password-link order, device-specific passkey label, 256/72 px role sidebar widths and escaped student IDs in the live monitor. No production authentication, sidebar dimensions or ID rendering changed.

The full PHP suite passed 277 tests with 4,662 assertions using SQLite in memory. All 88 JavaScript tests passed. The Vite production build to a temporary directory, syntax checks on five scripts, release manifest check and Git whitespace check also passed.

## Files changed

| Directory | Files |
| --- | --- |
| `public/js/` | `viewport-lock.js`, `student-frontend.js`, `teacher-frontend.js`, `admin-frontend.js`, `parent-frontend.js` |
| `public/css/` shared | `osmena-tokens.css`, `design-tokens.css`, `pwa-ui.css`, `premium.css`, `mobile-enterprise.css`, `system-ui-modern.css`, `experience-refinements.css` |
| `public/css/` roles and identity | `student-frontend.css`, `teacher-frontend.css`, `admin-frontend.css`, `parent-frontend.css`, `auth-login.css`, `auth-register.css`, `biometric-flow.css` |
| `public/css/` components | `command-palette.css`, `live-attendance-monitor.css`, `qr-verify.css`, `settings-page.css`, `settings-polish.css`, `profile-photo-manager.css` |
| `resources/views/` shared and auth | `intro.blade.php`, `layouts/app.blade.php`, `auth/login.blade.php`, `auth/register.blade.php`, `components/command-palette.blade.php`, `components/modal.blade.php` |
| `resources/views/` portals | `admin/activity_logs.blade.php`, `admin/calendar.blade.php`, `mobile/peer-snap.blade.php`, `parent/guest-excuse.blade.php`, `parent/guest-excuse-result.blade.php`, `teacher/calendar.blade.php`, `teacher/partials/excuse-reviews-tab.blade.php` |
| `resources/views/` legal and errors | `legal/privacy.blade.php`, `legal/terms.blade.php`, `errors/403.blade.php`, `errors/404.blade.php`, `errors/419.blade.php`, `errors/500.blade.php`, `errors/503.blade.php` |
| `tests/Feature/` | `MobileViewportStabilityTest.php`, `LoginPageUiTest.php`, `SidebarBrandUnificationTest.php`, `FullStackFinalizationAuditTest.php` |
| `tests/js/` | `viewport-lock.test.cjs`, `command-palette.test.cjs` |

## Limits and release

No physical handset or installed PWA was available. On the emulator, Android reported input shown and field focus changed, but the final capture did not show a drawn software keyboard. Keyboard clearance measurements used controlled Chrome viewport changes. The Android run used a local fixture before final keyboard and dialog refinements. The final browser runs used staged login assets. Neither sampled coordinates nor screenshots can rule out every frame of flicker on other devices.

The browser cannot always distinguish a persistent same-width window resize from a toolbar change when the display metrics stay unchanged. A floating keyboard that reports no viewport reduction also supplies no usable height signal. Older engines without size container queries retain the base layout and scrolling.

The frontend changes need a working web deployment and a refresh. During verification the default Android host `school-attendance-oxk7.onrender.com` returned HTTP 404 with Render's `no-server` header for `/up`, `/login` and `/pwa/version`. Delivery to installed apps could not be verified. Routine web updates do not require an APK. A wrapper older than the Android inset correction can still move its own native window. A web update cannot replace that native code.
