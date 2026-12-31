package com.school.attendance;

import android.Manifest;
import android.annotation.SuppressLint;
import android.app.Activity;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageInfo;
import android.content.pm.PackageManager;
import android.content.pm.SigningInfo;
import android.content.res.Configuration;
import android.graphics.Bitmap;
import android.graphics.Color;
import android.graphics.Point;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.CancellationSignal;
import android.os.Handler;
import android.provider.Settings;
import android.security.keystore.KeyPermanentlyInvalidatedException;
import android.util.Base64;
import android.view.View;
import android.view.Window;
import android.view.WindowManager;
import android.webkit.GeolocationPermissions;
import android.webkit.PermissionRequest;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;

import androidx.activity.OnBackPressedCallback;
import androidx.annotation.NonNull;
import androidx.annotation.Nullable;
import androidx.appcompat.app.AlertDialog;
import androidx.appcompat.app.AppCompatActivity;
import androidx.core.app.ActivityCompat;
import androidx.core.content.ContextCompat;
import androidx.core.content.FileProvider;
import androidx.core.graphics.Insets;
import androidx.core.view.ViewCompat;
import androidx.core.view.WindowCompat;
import androidx.core.view.WindowInsetsCompat;
import androidx.core.view.WindowInsetsControllerCompat;
import androidx.biometric.BiometricManager;
import androidx.biometric.BiometricPrompt;
import androidx.webkit.JavaScriptReplyProxy;
import androidx.webkit.WebMessageCompat;
import androidx.webkit.WebSettingsCompat;
import androidx.webkit.WebViewCompat;
import androidx.webkit.WebViewFeature;

import com.school.attendance.biometrics.enrollment.AdaptiveFingerprintEnrollmentEngine;
import com.school.attendance.biometrics.enrollment.AndroidFingerprintCapabilities;
import com.school.attendance.biometrics.enrollment.AndroidFingerprintVerifier;
import com.school.attendance.biometrics.enrollment.AndroidBiometricKeyPolicy;
import com.school.attendance.biometrics.enrollment.FingerprintCapabilities;
import com.school.attendance.biometrics.enrollment.AndroidPublicBiometricSubsystem;
import com.school.attendance.biometrics.enrollment.BiometricSubsystemException;
import com.school.attendance.biometrics.enrollment.EnrollmentErrorCode;
import com.school.attendance.biometrics.enrollment.SensorCapabilityProfile;
import com.school.attendance.biometrics.face.AndroidFaceLivenessBridge;

import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;

import java.io.BufferedInputStream;
import java.io.BufferedReader;
import java.io.ByteArrayOutputStream;
import java.io.File;
import java.io.FileOutputStream;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.math.BigInteger;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.security.KeyPair;
import java.security.KeyStore;
import java.security.MessageDigest;
import java.security.PrivateKey;
import java.security.SecureRandom;
import java.security.Signature;
import java.security.interfaces.ECPublicKey;
import java.security.spec.ECPoint;
import java.util.ArrayList;
import java.util.Collections;
import java.util.List;

public class MainActivity extends AppCompatActivity {

    static final String APP_URL = "https://" + BuildConfig.ATTENDANCE_HOST;
    private static final boolean TUNNEL_BUILD = BuildConfig.ATTENDANCE_HOST.endsWith(".ngrok-free.dev");
    private static final Uri APP_ORIGIN = Uri.parse(APP_URL);
    private static final String SIGN_IN_URL = APP_URL + "/login";
    private static final String ALERTS_URL = APP_URL + "/phone-notifications/open";
    private static final String WEB_VIEW_ORIGIN_STATE = "attendance.webViewOrigin";
    private static final String KEYSTORE_PREFS = "app_passkey_keystore";
    private static final String KEYSTORE_ENTRIES_KEY = "entries_json";
    private static final String KEYSTORE_ALIAS_PREFIX = "att_passkey_";
    private static final int PERMISSION_REQUEST_CODE = 1001;
    private static final int CAMERA_PERMISSION_REQUEST_CODE = 1002;
    private static final int FILE_CHOOSER_REQUEST_CODE = 1003;

    private WebView webView;
    private ProgressBar progressBar;
    private View launchError;
    private ValueCallback<Uri[]> fileUploadCallback;
    private PermissionRequest pendingPermissionRequest;
    private CancellationSignal passkeyCancellation;
    private String passkeyRequestId;
    private BiometricPrompt activeBiometricPrompt;
    private CancellationSignal activeFingerprintCancellation;
    private volatile String lastFingerprintPromptState = "not-tested";
    private AppUpdateManager updateManager;
    // The JavaScript bridge reads these snapshots off the UI thread.
    private View rootContainer;
    private volatile Insets systemSafeInsets = Insets.NONE;
    private volatile int lastInsetOrientation = Configuration.ORIENTATION_UNDEFINED;
    private volatile boolean hasAuthoritativeInsets = false;
    private volatile boolean dockedKeyboardVisible;
    private volatile boolean activityResumed = false;
    private volatile boolean onAttendanceOrigin = false;
    private volatile boolean screenBrightnessOverrideActive = false;
    private final java.util.concurrent.atomic.AtomicInteger screenBrightnessGeneration = new java.util.concurrent.atomic.AtomicInteger(0);

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        configureEdgeToEdge();
        seedInitialSystemSafeInsets();
        setContentView(R.layout.activity_main);

        webView = findViewById(R.id.webView);
        progressBar = findViewById(R.id.progressBar);
        launchError = findViewById(R.id.launchError);
        findViewById(R.id.retryLaunch).setOnClickListener(view -> openSignIn());

        installViewportInsets(findViewById(R.id.rootContainer));

        updateManager = new AppUpdateManager(this, APP_URL, TUNNEL_BUILD, this::pushUpdateStateToWebView);
        updateManager.onStartupCleanup();

        setupWebView();
        checkAndRequestPermissions();
        webView.postDelayed(() -> {
            if (!isFinishing() && !isDestroyed() && updateManager != null) {
                updateManager.checkForUpdate(false);
            }
        }, 3000L);

        // Modern back button navigation handling
        getOnBackPressedDispatcher().addCallback(this, new OnBackPressedCallback(true) {
            @Override
            public void handleOnBackPressed() {
                if (webView.canGoBack()) {
                    webView.goBack();
                } else {
                    setEnabled(false);
                    getOnBackPressedDispatcher().onBackPressed();
                }
            }
        });

        // Saved history from an app pointed at a previous host must never drive startup.
        if (savedInstanceState == null && openedFromAlert(getIntent())) {
            webView.loadUrl(ALERTS_URL);
        } else if (savedInstanceState == null
                || !APP_URL.equals(savedInstanceState.getString(WEB_VIEW_ORIGIN_STATE))
                || webView.restoreState(savedInstanceState) == null) {
            openSignIn();
        }
    }

    @SuppressLint({"DiscouragedApi", "InternalInsetResource"})
    private int readSystemDimenPx(String name) {
        int resId = getResources().getIdentifier(name, "dimen", "android");
        return resId > 0 ? Math.max(0, getResources().getDimensionPixelSize(resId)) : 0;
    }

    private void seedInitialSystemSafeInsets() {
        lastInsetOrientation = getResources().getConfiguration().orientation;
        hasAuthoritativeInsets = false;

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            try {
                android.graphics.Insets sysInsets = getWindowManager()
                        .getCurrentWindowMetrics()
                        .getWindowInsets()
                        .getInsetsIgnoringVisibility(
                                android.view.WindowInsets.Type.systemBars()
                                        | android.view.WindowInsets.Type.displayCutout()
                        );
                systemSafeInsets = Insets.of(sysInsets.left, sysInsets.top, sysInsets.right, sysInsets.bottom);
                return;
            } catch (Exception ignored) {
            }
        }

        int statusPx = readSystemDimenPx("status_bar_height");
        int navPx = readSystemDimenPx("navigation_bar_height");
        if (lastInsetOrientation == Configuration.ORIENTATION_LANDSCAPE) {
            systemSafeInsets = Insets.of(0, statusPx, navPx, 0);
        } else {
            systemSafeInsets = Insets.of(0, statusPx, 0, navPx);
        }
    }

    private void installViewportInsets(View root) {
        this.rootContainer = root;
        // Attach the inset listener to our content root rather than DecorView so Android
        // system bar drawing and overlay animation on DecorView are never suppressed.
        ViewCompat.setOnApplyWindowInsetsListener(root, (view, insets) -> {
            Insets stable = insets.getInsetsIgnoringVisibility(
                    WindowInsetsCompat.Type.systemBars() | WindowInsetsCompat.Type.displayCutout());
            int orientation = getResources().getConfiguration().orientation;
            boolean sameOrientation = lastInsetOrientation == orientation;
            Insets prev = systemSafeInsets;
            Insets next = stable;

            if (sameOrientation && hasAuthoritativeInsets) {
                // Guard against transient 0-inset reports on notification shade / bar swipes
                // within the same orientation while preserving real non-zero changes (3-button <-> gesture).
                next = Insets.of(
                        (prev.left > 0 && stable.left == 0) ? prev.left : stable.left,
                        (prev.top > 0 && stable.top == 0) ? prev.top : stable.top,
                        (prev.right > 0 && stable.right == 0) ? prev.right : stable.right,
                        (prev.bottom > 0 && stable.bottom == 0) ? prev.bottom : stable.bottom
                );
            }

            boolean firstAuthoritative = !hasAuthoritativeInsets;
            boolean changed = !next.equals(prev) || !sameOrientation;
            lastInsetOrientation = orientation;
            hasAuthoritativeInsets = true;
            systemSafeInsets = next;
            if (changed) {
                pushSafeAreaInsetsToWebView(!sameOrientation || firstAuthoritative);
            }

            float density = Math.max(1.0f, getResources().getDisplayMetrics().density);
            int ime = WindowInsetsCompat.Type.ime();
            // Some devices report the navigation strip as an IME inset on swipe.
            // A real docked keyboard covers substantially more than the navigation strip.
            int navBottom = insets.getInsetsIgnoringVisibility(WindowInsetsCompat.Type.navigationBars()).bottom;
            int imeBottom = insets.getInsets(ime).bottom;
            int minKeyboardDeltaPx = Math.round(64f * density);
            dockedKeyboardVisible = insets.isVisible(ime) && imeBottom > (navBottom + minKeyboardDeltaPx);
            int keyboard = dockedKeyboardVisible ? imeBottom : 0;
            if (root.getPaddingBottom() != keyboard) {
                root.setPadding(0, 0, 0, keyboard);
            }

            return WindowInsetsCompat.CONSUMED;
        });

        ViewCompat.requestApplyInsets(root);
    }

    private void pushSafeAreaInsetsToWebView() {
        pushSafeAreaInsetsToWebView(false);
    }

    private void pushSafeAreaInsetsToWebView(boolean forceReset) {
        if (webView == null) return;
        float density = Math.max(1.0f, getResources().getDisplayMetrics().density);
        Insets safe = systemSafeInsets;
        int topDp = Math.round(safe.top / density);
        int rightDp = Math.round(safe.right / density);
        int bottomDp = Math.round(safe.bottom / density);
        int leftDp = Math.round(safe.left / density);
        String js = "window.__ocViewportLock&&window.__ocViewportLock.applyNativeInsets({"
                + "top:" + topDp + ",right:" + rightDp + ",bottom:" + bottomDp + ",left:" + leftDp
                + ",force:" + forceReset + "});";
        webView.post(() -> {
            if (webView != null) {
                webView.evaluateJavascript(js, null);
            }
        });
    }

    @Override
    protected void onNewIntent(@NonNull Intent intent) {
        super.onNewIntent(intent);
        setIntent(intent);
        if (openedFromAlert(intent)) {
            webView.loadUrl(ALERTS_URL);
        }
    }

    /** Another app could add this extra, so it only ever opens our own alerts page. */
    private static boolean openedFromAlert(@Nullable Intent intent) {
        return intent != null && intent.hasExtra(PhoneNotifications.OPENED_FROM_ALERT);
    }

    private void openSignIn() {
        launchError.setVisibility(View.GONE);
        webView.setVisibility(View.VISIBLE);
        if (TUNNEL_BUILD) {
            webView.loadUrl(SIGN_IN_URL, Collections.singletonMap("ngrok-skip-browser-warning", "1"));
        } else {
            webView.loadUrl(SIGN_IN_URL);
        }
    }

    private static boolean isAttendanceUrl(Uri url) {
        return "https".equalsIgnoreCase(url.getScheme())
                && APP_ORIGIN.getHost().equalsIgnoreCase(url.getHost())
                && (url.getPort() == -1 || url.getPort() == 443);
    }

    private static boolean isAttendanceOriginUrl(@Nullable String currentUrl) {
        if (currentUrl == null) return false;
        Uri url = Uri.parse(currentUrl);
        return isAttendanceUrl(url);
    }

    private static boolean isAttendanceLoginUrl(@Nullable String currentUrl) {
        if (currentUrl == null) return false;
        Uri url = Uri.parse(currentUrl);
        // Guest QR scans also redirect here, with the attendance token in the query.
        return isAttendanceUrl(url) && "/login".equals(url.getEncodedPath());
    }

    private static boolean isAttendanceEntryRequest(WebResourceRequest request) {
        Uri url = request.getUrl();
        if (!request.isForMainFrame() || !"GET".equals(request.getMethod()) || !isAttendanceUrl(url)) {
            return false;
        }
        String path = url.getPath();
        return path == null || path.isEmpty() || "/".equals(path) || "/login".equals(path)
                || "/home".equals(path);
    }

    private void showLaunchError() {
        progressBar.setVisibility(View.GONE);
        webView.setVisibility(View.INVISIBLE);
        launchError.setVisibility(View.VISIBLE);
    }

    @SuppressWarnings("deprecation")
    private void configureEdgeToEdge() {
        Window window = getWindow();
        WindowCompat.setDecorFitsSystemWindows(window, false);
        window.addFlags(WindowManager.LayoutParams.FLAG_DRAWS_SYSTEM_BAR_BACKGROUNDS);
        window.clearFlags(WindowManager.LayoutParams.FLAG_TRANSLUCENT_STATUS
                | WindowManager.LayoutParams.FLAG_TRANSLUCENT_NAVIGATION
                | WindowManager.LayoutParams.FLAG_FULLSCREEN);
        window.setStatusBarColor(Color.TRANSPARENT);
        window.setNavigationBarColor(Color.TRANSPARENT);
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
            window.setNavigationBarDividerColor(Color.TRANSPARENT);
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            window.setStatusBarContrastEnforced(false);
            window.setNavigationBarContrastEnforced(false);
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
            WindowManager.LayoutParams lp = window.getAttributes();
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                // Keep the window bounds full-screen edge-to-edge regardless of system bar state.
                lp.setFitInsetsTypes(0);
            }
            lp.layoutInDisplayCutoutMode = Build.VERSION.SDK_INT >= Build.VERSION_CODES.R
                    ? WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_ALWAYS
                    : WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_SHORT_EDGES;
            window.setAttributes(lp);
        }

        // Set appearance once. Focus, page loads and IME transitions must not
        // issue new show/hide requests or rewrite the window layout flags.
        WindowInsetsControllerCompat controller = WindowCompat.getInsetsController(
                window, window.getDecorView());
        controller.setAppearanceLightStatusBars(false);
        controller.setAppearanceLightNavigationBars(false);
        controller.setSystemBarsBehavior(WindowInsetsControllerCompat.BEHAVIOR_DEFAULT);
        controller.show(WindowInsetsCompat.Type.systemBars());

        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.R) {
            window.getDecorView().setSystemUiVisibility(
                    View.SYSTEM_UI_FLAG_LAYOUT_STABLE
                            | View.SYSTEM_UI_FLAG_LAYOUT_FULLSCREEN
                            | View.SYSTEM_UI_FLAG_LAYOUT_HIDE_NAVIGATION
            );
        }
    }

    @SuppressLint("SetJavaScriptEnabled")
    private void setupWebView() {
        // Keep WebView canvas transparent during load so edge-to-edge dark root shows seamlessly
        webView.setBackgroundColor(Color.TRANSPARENT);
        // Prevent system overscroll effects from triggering reload or interfering with smooth scrolling
        webView.setOverScrollMode(View.OVER_SCROLL_NEVER);
        webView.setVerticalScrollBarEnabled(true);
        webView.setHorizontalScrollBarEnabled(false);
        webView.setScrollBarStyle(View.SCROLLBARS_INSIDE_OVERLAY);

        WebSettings settings = webView.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setDatabaseEnabled(true);
        settings.setAllowFileAccess(true);
        settings.setAllowContentAccess(true);
        settings.setMediaPlaybackRequiresUserGesture(false);
        settings.setGeolocationEnabled(true);
        settings.setSupportZoom(true);
        settings.setBuiltInZoomControls(false);
        settings.setUseWideViewPort(true);
        // Keep the responsive page at its declared scale. Overview mode recalculates
        // the WebView scale whenever Android reports a transient system-bar inset.
        settings.setLoadWithOverviewMode(false);
        settings.setCacheMode(WebSettings.LOAD_DEFAULT);
        settings.setSupportMultipleWindows(false);
        settings.setJavaScriptCanOpenWindowsAutomatically(true);

        // Permit the website's WebAuthn flow as a fallback when the native
        // biometric key provider is unavailable. FOR_APP requires Digital
        // Asset Links for this package and its signing certificate.
        if (WebViewFeature.isFeatureSupported(WebViewFeature.WEB_AUTHENTICATION)) {
            WebSettingsCompat.setWebAuthenticationSupport(settings,
                    WebSettingsCompat.WEB_AUTHENTICATION_SUPPORT_FOR_APP);
        }

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P
                && WebViewFeature.isFeatureSupported(WebViewFeature.WEB_MESSAGE_LISTENER)) {
            WebViewCompat.addWebMessageListener(webView, "AttendancePasskey",
                    Collections.singleton(APP_URL), this::onPasskeyMessage);
        }

        // Native Device Binding Bridge: exposes stable hardware/app installation UUID
        webView.addJavascriptInterface(new AndroidDeviceBridge(this), "AndroidDeviceBridge");

        // Origin-checked Native Face Liveness SDK & Camera2 Bridge (FaceTec / AWS Rekognition)
        webView.addJavascriptInterface(
                new AndroidFaceLivenessBridge(this, () -> onAttendanceOrigin),
                "AndroidFaceBiometricBridge"
        );

        // Customize User Agent so server knows it's the official Android app wrapper
        String defaultUa = settings.getUserAgentString();
        settings.setUserAgentString(defaultUa + " SmartAttendanceApp/" + BuildConfig.VERSION_NAME + " (Android Native)");

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public void onPageStarted(WebView view, String url, Bitmap favicon) {
                onAttendanceOrigin = isAttendanceOriginUrl(url);
                clearWindowScreenBrightness();
                cancelPasskeyRequest();
                launchError.setVisibility(View.GONE);
                view.setVisibility(View.VISIBLE);
                progressBar.setVisibility(View.VISIBLE);
                super.onPageStarted(view, url, favicon);
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                onAttendanceOrigin = isAttendanceOriginUrl(url);
                progressBar.setVisibility(View.GONE);
                super.onPageFinished(view, url);
                pushSafeAreaInsetsToWebView();
                if (launchError.getVisibility() == View.VISIBLE) {
                    return;
                }
                if (isAttendanceLoginUrl(url)) {
                    // Signed-in people are sent on from this page, so nobody is signed in.
                    PhoneNotifications.disable(MainActivity.this);
                    ClassLocationService.stop(MainActivity.this);
                }
                if (updateManager != null && isAttendanceOriginUrl(url)) {
                    pushUpdateStateToWebView(updateManager.getStateJson());
                }

                // Auto-detect Render cold-start / waking-up screen and automatically retry until live
                String pageTitle = view != null ? view.getTitle() : null;
                if (pageTitle != null && (pageTitle.equalsIgnoreCase("Application Loading") 
                        || pageTitle.toLowerCase().contains("render") 
                        || pageTitle.toLowerCase().contains("waking up"))) {
                    view.postDelayed(() -> {
                        if (url.equals(view.getUrl()) && launchError.getVisibility() != View.VISIBLE) {
                            view.reload();
                        }
                    }, 4000);
                }
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request.isForMainFrame()) {
                    progressBar.setVisibility(View.GONE);
                }
                if (isAttendanceEntryRequest(request)) {
                    showLaunchError();
                }
                super.onReceivedError(view, request, error);
            }

            @Override
            public void onReceivedHttpError(WebView view, WebResourceRequest request,
                                            WebResourceResponse response) {
                if (isAttendanceEntryRequest(request)
                        && (response.getStatusCode() == 404 || response.getStatusCode() >= 500)) {
                    showLaunchError();
                }
                super.onReceivedHttpError(view, request, response);
            }

            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                String url = request.getUrl().toString();
                if (url.startsWith("tel:") || url.startsWith("mailto:") || url.startsWith("sms:")) {
                    Intent intent = new Intent(Intent.ACTION_VIEW, Uri.parse(url));
                    startActivity(intent);
                    return true;
                }
                return false;
            }
        });

        webView.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onProgressChanged(WebView view, int newProgress) {
                progressBar.setProgress(newProgress);
                if (newProgress == 100 || launchError.getVisibility() == View.VISIBLE) {
                    progressBar.setVisibility(View.GONE);
                } else {
                    progressBar.setVisibility(View.VISIBLE);
                }
                super.onProgressChanged(view, newProgress);
            }

            // Grants camera permission for live face verification & HTML5 QR scanning strictly on the attendance origin
            @Override
            public void onPermissionRequest(final PermissionRequest request) {
                runOnUiThread(() -> {
                    Uri origin = request.getOrigin();
                    if (origin == null || !isAttendanceUrl(origin)) {
                        request.deny();
                        return;
                    }
                    String[] resources = request.getResources();
                    for (String r : resources) {
                        if (PermissionRequest.RESOURCE_VIDEO_CAPTURE.equals(r)) {
                            // Check if Android camera permission is granted
                            if (ContextCompat.checkSelfPermission(MainActivity.this, Manifest.permission.CAMERA)
                                    == PackageManager.PERMISSION_GRANTED) {
                                // Permission already granted, allow WebView to access camera
                                request.grant(new String[]{PermissionRequest.RESOURCE_VIDEO_CAPTURE});
                            } else {
                                // Permission not granted, request it from user
                                pendingPermissionRequest = request;
                                ActivityCompat.requestPermissions(MainActivity.this,
                                        new String[]{Manifest.permission.CAMERA}, CAMERA_PERMISSION_REQUEST_CODE);
                            }
                            return;
                        }
                    }
                    // For other resources (audio, protected media, etc.), grant directly
                    request.grant(resources);
                });
            }

            // Grants Geolocation for GPS attendance check-in
            @Override
            public void onGeolocationPermissionsShowPrompt(String origin, GeolocationPermissions.Callback callback) {
                if (ContextCompat.checkSelfPermission(MainActivity.this, Manifest.permission.ACCESS_FINE_LOCATION)
                        == PackageManager.PERMISSION_GRANTED) {
                    callback.invoke(origin, true, false);
                } else {
                    ActivityCompat.requestPermissions(MainActivity.this,
                            new String[]{Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION},
                            PERMISSION_REQUEST_CODE);
                    callback.invoke(origin, true, false);
                }
            }

            // Handles file uploads (profile picture, excuse letter attachments)
            @Override
            public boolean onShowFileChooser(WebView webView, ValueCallback<Uri[]> filePathCallback,
                                             FileChooserParams fileChooserParams) {
                if (fileUploadCallback != null) {
                    fileUploadCallback.onReceiveValue(null);
                }
                fileUploadCallback = filePathCallback;

                Intent intent = fileChooserParams.createIntent();
                try {
                    startActivityForResult(intent, FILE_CHOOSER_REQUEST_CODE);
                } catch (Exception e) {
                    fileUploadCallback = null;
                    Toast.makeText(MainActivity.this, "Cannot open file chooser", Toast.LENGTH_SHORT).show();
                    return false;
                }
                return true;
            }
        });
    }

    private void checkAndRequestPermissions() {
        List<String> permissions = new ArrayList<>();
        if (ContextCompat.checkSelfPermission(this, Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
            permissions.add(Manifest.permission.CAMERA);
        }
        if (ContextCompat.checkSelfPermission(this, Manifest.permission.ACCESS_FINE_LOCATION) != PackageManager.PERMISSION_GRANTED) {
            permissions.add(Manifest.permission.ACCESS_FINE_LOCATION);
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            if (ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
                permissions.add(Manifest.permission.POST_NOTIFICATIONS);
            }
        }

        if (!permissions.isEmpty()) {
            ActivityCompat.requestPermissions(this, permissions.toArray(new String[0]), PERMISSION_REQUEST_CODE);
        }
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, @NonNull String[] permissions, @NonNull int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        
        if (requestCode == CAMERA_PERMISSION_REQUEST_CODE) {
            // Handle camera permission result for WebView
            if (grantResults.length > 0 && grantResults[0] == PackageManager.PERMISSION_GRANTED) {
                // Permission granted, now grant it to WebView
                if (pendingPermissionRequest != null) {
                    pendingPermissionRequest.grant(new String[]{PermissionRequest.RESOURCE_VIDEO_CAPTURE});
                    pendingPermissionRequest = null;
                    Toast.makeText(this, "Camera access granted", Toast.LENGTH_SHORT).show();
                }
            } else {
                // Permission denied
                if (pendingPermissionRequest != null) {
                    pendingPermissionRequest.deny();
                    pendingPermissionRequest = null;
                    Toast.makeText(this, "Camera permission is required to scan QR codes", Toast.LENGTH_LONG).show();
                }
            }
        }
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, @Nullable Intent data) {
        if (requestCode == FILE_CHOOSER_REQUEST_CODE) {
            if (fileUploadCallback != null) {
                Uri[] results = null;
                if (resultCode == Activity.RESULT_OK && data != null) {
                    if (data.getData() != null) {
                        results = new Uri[]{data.getData()};
                    } else if (data.getClipData() != null) {
                        int count = data.getClipData().getItemCount();
                        results = new Uri[count];
                        for (int i = 0; i < count; i++) {
                            results[i] = data.getClipData().getItemAt(i).getUri();
                        }
                    }
                }
                fileUploadCallback.onReceiveValue(results);
                fileUploadCallback = null;
            }
        } else if (requestCode == AppUpdateManager.INSTALL_UNKNOWN_APPS_REQUEST_CODE) {
            if (updateManager != null) {
                updateManager.onInstallPermissionResult(this);
            }
        } else {
            super.onActivityResult(requestCode, resultCode, data);
        }
    }

    @Override
    protected void onStart() {
        super.onStart();
        ClassLocationService.appVisible = true;
    }

    @Override
    protected void onStop() {
        ClassLocationService.appVisible = false;
        super.onStop();
    }

    @Override
    protected void onResume() {
        super.onResume();
        activityResumed = true;
        View root = rootContainer != null ? rootContainer : getWindow().getDecorView();
        ViewCompat.requestApplyInsets(root);
        if (webView != null) {
            root.post(() -> {
                if (webView != null) {
                    webView.evaluateJavascript(
                            "window.__ocViewportLock&&window.__ocViewportLock.refreshAfterResume()",
                            null
                    );
                }
            });
        }
        if (updateManager != null) {
            updateManager.checkForUpdate(false);
        }
    }

    @Override
    protected void onPause() {
        activityResumed = false;
        clearWindowScreenBrightness();
        if (webView != null) {
            webView.evaluateJavascript(
                    "window.__ocFaceLifecycle&&window.__ocFaceLifecycle.onAppPaused();",
                    null
            );
        }
        super.onPause();
    }

    @Override
    public void onConfigurationChanged(@NonNull Configuration newConfig) {
        super.onConfigurationChanged(newConfig);
        if (newConfig.orientation != lastInsetOrientation) {
            seedInitialSystemSafeInsets();
            pushSafeAreaInsetsToWebView(true);
        }
        if (rootContainer != null) {
            ViewCompat.requestApplyInsets(rootContainer);
        }
    }

    @Override
    protected void onDestroy() {
        activityResumed = false;
        clearWindowScreenBrightness();
        cancelPasskeyRequest();
        if (updateManager != null) {
            updateManager.shutdown();
        }
        super.onDestroy();
    }

    private void onPasskeyMessage(@NonNull WebView view, @NonNull WebMessageCompat message,
                                  @NonNull Uri sourceOrigin, boolean isMainFrame,
                                  @NonNull JavaScriptReplyProxy reply) {
        if (!isMainFrame || !isAttendanceUrl(sourceOrigin) || !isAttendanceOriginUrl(view.getUrl())) {
            return;
        }

        JSONObject request;
        try {
            String data = message.getData();
            if (data == null) return;
            request = new JSONObject(data);
        } catch (JSONException | IllegalStateException invalidMessage) {
            return;
        }

        Object requestId = request.opt("id");
        if (!(requestId instanceof String)) return;
        String id = (String) requestId;
        if (id.isEmpty() || id.length() > 128) return;

        String type = request.optString("type");
        if ("cancel".equals(type) && id.equals(passkeyRequestId)) {
            cancelPasskeyRequest();
            sendPasskeyReply(reply, id, null, "AbortError");
            return;
        }
        if ("enroll".equals(type)) {
            // Use the origin-checked, main-frame message channel for actions outside WebView.
            try {
                boolean opened = false;
                if (activityResumed && passkeyCancellation == null && !isFinishing() && !isDestroyed()) {
                    Intent intent = AndroidPublicBiometricSubsystem.createSystemEnrollmentIntent(biometricProfile());
                    if (intent != null) {
                        try {
                            startActivity(intent);
                            opened = true;
                        } catch (android.content.ActivityNotFoundException | SecurityException ignored) {
                            // A device policy or custom settings app may block this action.
                        }
                    }
                }
                reply.postMessage(new JSONObject().put("id", id).put("opened", opened).toString());
            } catch (JSONException ignored) {
            }
            return;
        }
        if ("capabilities".equals(type)) {
            try {
                JSONObject caps = new JSONObject()
                        .put("strongBiometric", biometricProfile().getBiometricStrength() == SensorCapabilityProfile.BiometricStrength.STRONG_CLASS_3)
                        .put("hasLocalKeystorePasskey", hasLocalKeystorePasskey(APP_ORIGIN.getHost(), null));
                JSONObject payload = new JSONObject().put("id", id).put("capabilities", caps);
                reply.postMessage(payload.toString());
            } catch (JSONException ignored) {
            }
            return;
        }

        if ("create".equals(type)) {
            handlePasskeyCreate(reply, id, request.optJSONObject("publicKey"),
                    "fingerprint".equals(request.optString("authenticationMethod")));
            return;
        }
        if ("get".equals(type)) {
            handlePasskeyGet(reply, id, request.optJSONObject("publicKey"),
                    "fingerprint".equals(request.optString("authenticationMethod")));
        }
    }

    private void handlePasskeyCreate(@NonNull JavaScriptReplyProxy reply, @NonNull String id,
                                     @Nullable JSONObject options, boolean fingerprintOnly) {
        String rpHost = APP_ORIGIN.getHost();
        String optionRpId = "";
        if (options != null) {
            JSONObject rpObj = options.optJSONObject("rp");
            optionRpId = rpObj != null ? rpObj.optString("id", "") : options.optString("rpId", "");
        }
        if (options == null || rpHost == null || !rpHost.equalsIgnoreCase(optionRpId)
                || options.optString("challenge", "").isEmpty()) {
            sendPasskeyReply(reply, id, null, "UnknownError");
            return;
        }
        if (passkeyCancellation != null) {
            sendPasskeyReply(reply, id, null, "AbortError");
            return;
        }

        startBiometricRequest(reply, id, options, rpHost, true, fingerprintOnly);
    }

    private void handlePasskeyGet(@NonNull JavaScriptReplyProxy reply, @NonNull String id,
                                  @Nullable JSONObject options, boolean fingerprintOnly) {
        String rpHost = APP_ORIGIN.getHost();
        if (options == null || rpHost == null || !rpHost.equalsIgnoreCase(options.optString("rpId"))
                || options.optString("challenge", "").isEmpty()
                || !"required".equals(options.optString("userVerification"))) {
            sendPasskeyReply(reply, id, null, "UnknownError");
            return;
        }
        if (passkeyCancellation != null) {
            sendPasskeyReply(reply, id, null, "AbortError");
            return;
        }

        startBiometricRequest(reply, id, options, rpHost, false, fingerprintOnly);
    }

    private AdaptiveFingerprintEnrollmentEngine biometricEngine() {
        return new AdaptiveFingerprintEnrollmentEngine(new AndroidPublicBiometricSubsystem(this));
    }

    private SensorCapabilityProfile biometricProfile() {
        return biometricEngine().inspectDeviceCapabilities().getProfile();
    }

    private void startBiometricRequest(JavaScriptReplyProxy reply, String id, JSONObject options,
                                       String rpId, boolean registering, boolean fingerprintOnly) {
        CancellationSignal cancellation = new CancellationSignal();
        passkeyCancellation = cancellation;
        passkeyRequestId = id;
        if (fingerprintOnly) {
            EnrollmentErrorCode readinessError = fingerprintReadinessError();
            if (readinessError != null) {
                finishBiometricError(cancellation, reply, id, readinessError);
                return;
            }
            continueBiometricRequest(cancellation, reply, id, options, rpId, registering,
                    true, "Touch your fingerprint sensor to unlock this account’s security key.");
            return;
        }
        try {
            biometricEngine().beginVerification((subsystem, profile, guidance) -> {
                continueBiometricRequest(cancellation, reply, id, options, rpId, registering,
                        false, guidance);
            });
        } catch (BiometricSubsystemException e) {
            finishBiometricError(cancellation, reply, id, e.getErrorCode());
        }
    }

    private EnrollmentErrorCode fingerprintReadinessError() {
        FingerprintCapabilities c = FingerprintCapabilities.inspect(new AndroidFingerprintCapabilities(this));
        if ("not-enrolled".equals(c.enrollment)) return EnrollmentErrorCode.FINGERPRINT_NOT_ENROLLED;
        if ("unavailable".equals(c.hardware)) return EnrollmentErrorCode.FINGERPRINT_NO_HARDWARE;
        if ("integration-error".equals(c.authentication) || "error".equals(c.hardware)
                || "error".equals(c.enrollment)) return EnrollmentErrorCode.SENSOR_INITIALIZATION_FAILED;
        if ("temporarily-unavailable".equals(c.authentication)) return EnrollmentErrorCode.HARDWARE_UNAVAILABLE;
        if (!"available".equals(c.authentication) || !"fingerprint-only".equals(c.mode))
            return EnrollmentErrorCode.FINGERPRINT_AUTHENTICATION_UNSUPPORTED;
        return null;
    }

    private void continueBiometricRequest(CancellationSignal cancellation, JavaScriptReplyProxy reply,
                                         String id, JSONObject options, String rpId, boolean registering,
                                         boolean fingerprintOnly, String guidance) {
        JSONArray descriptors = options.optJSONArray(registering ? "excludeCredentials" : "allowCredentials");
        PreparedPasskey entry;
        try {
            entry = descriptors == null ? null : preparePasskey(rpId, descriptors);
        } catch (Exception unavailable) {
            // Don't create duplicates during a transient Keystore failure.
            finishBiometricError(cancellation, reply, id, EnrollmentErrorCode.SENSOR_INITIALIZATION_FAILED);
            return;
        }
        if (registering && entry != null) {
            finishPasskeyRequest(cancellation, reply, id, null, "InvalidStateError");
        } else if (registering) {
            createWithAndroidKeystoreBiometric(cancellation, reply, id, options, rpId, guidance, fingerprintOnly);
        } else if (entry == null) {
            finishPasskeyRequest(cancellation, reply, id, null, "NotFoundError");
        } else {
            getWithAndroidKeystoreBiometric(cancellation, reply, id, options, rpId, entry, guidance,
                    fingerprintOnly);
        }
    }

    private void finishBiometricError(CancellationSignal cancellation, JavaScriptReplyProxy reply,
                                      String id, EnrollmentErrorCode code) {
        String name;
        switch (code) {
            case ENROLLMENT_INTERRUPTED:
                name = "NotAllowedError";
                break;
            case TIMEOUT:
                name = "TimeoutError";
                break;
            case NO_HARDWARE:
            case FINGERPRINT_NO_HARDWARE:
            case FINGERPRINT_AUTHENTICATION_UNSUPPORTED:
            case STRONG_BIOMETRIC_REQUIRED:
            case FINGERPRINT_STRONG_BIOMETRIC_REQUIRED:
            case BIOMETRICS_NOT_ENROLLED:
            case FINGERPRINT_NOT_ENROLLED:
            case SECURITY_UPDATE_REQUIRED:
                name = "NotSupportedError";
                break;
            default:
                name = "NotReadableError";
        }
        finishPasskeyRequest(cancellation, reply, id, null, name, code.name());
    }

    @FunctionalInterface
    private interface SignedResponse {
        JSONObject build(byte[] signature) throws Exception;
    }

    private static boolean isBiometricKey(PrivateKey key) throws Exception {
        return AndroidBiometricKeyPolicy.accepts(key);
    }

    /** Both registration and verification must use the signature unlocked by this prompt. */
    private void authorizeSignature(CancellationSignal cancellation, JavaScriptReplyProxy reply, String id,
                                    Signature signature, byte[] authData, byte[] clientData, String guidance,
                                    @Nullable String newAlias, boolean fingerprintOnly,
                                    SignedResponse response) {
        if (fingerprintOnly) {
            authorizeFingerprintSignature(cancellation, reply, id, signature, authData, clientData,
                    newAlias, response);
            return;
        }
        BiometricPrompt prompt = new BiometricPrompt(this, ContextCompat.getMainExecutor(this),
                new BiometricPrompt.AuthenticationCallback() {
            @Override
            public void onAuthenticationSucceeded(@NonNull BiometricPrompt.AuthenticationResult result) {
                if (passkeyCancellation != cancellation || cancellation.isCanceled()) {
                    if (newAlias != null) deleteKeystoreAlias(newAlias);
                    return;
                }
                try {
                    BiometricPrompt.CryptoObject crypto = result.getCryptoObject();
                    if (crypto == null || crypto.getSignature() != signature) {
                        throw new SecurityException("Missing authorized signature");
                    }
                    completeAuthorizedSignature(cancellation, reply, id, signature, authData,
                            clientData, newAlias, false, response);
                } catch (Exception ex) {
                    if (newAlias != null) deleteKeystoreAlias(newAlias);
                    finishBiometricError(cancellation, reply, id, EnrollmentErrorCode.SENSOR_COMMUNICATION_FAILED);
                }
            }

            @Override
            public void onAuthenticationError(int errorCode, @NonNull CharSequence ignored) {
                if (newAlias != null) deleteKeystoreAlias(newAlias);
                finishBiometricError(cancellation, reply, id,
                        AndroidPublicBiometricSubsystem.mapBiometricPromptError(errorCode));
            }

            @Override
            public void onAuthenticationFailed() {
                // A mismatch is nonterminal. Android shows retry feedback and enforces lockouts.
            }
        });
        activeBiometricPrompt = prompt;
        BiometricPrompt.PromptInfo info = new BiometricPrompt.PromptInfo.Builder()
                .setTitle(newAlias == null ? "Unlock device key" : "Enable device biometric sign-in")
                .setSubtitle(guidance)
                .setAllowedAuthenticators(BiometricManager.Authenticators.BIOMETRIC_STRONG)
                .setNegativeButtonText("Cancel")
                .build();
        prompt.authenticate(info, new BiometricPrompt.CryptoObject(signature));
    }

    private void authorizeFingerprintSignature(CancellationSignal cancellation, JavaScriptReplyProxy reply,
                                               String id, Signature signature, byte[] authData,
                                               byte[] clientData, @Nullable String newAlias,
                                               SignedResponse response) {
        CancellationSignal fingerprintCancellation = new CancellationSignal();
        activeFingerprintCancellation = fingerprintCancellation;
        lastFingerprintPromptState = "started";
        AndroidFingerprintVerifier.authenticate(this, signature, fingerprintCancellation,
                new AndroidFingerprintVerifier.Callback() {
            @Override public void onVerified(Signature authorized) {
                if (passkeyCancellation != cancellation || cancellation.isCanceled()) return;
                try {
                    lastFingerprintPromptState = "fingerprint-matched";
                    completeAuthorizedSignature(cancellation, reply, id, authorized, authData,
                            clientData, newAlias, true, response);
                } catch (Exception ex) {
                    if (newAlias != null) deleteKeystoreAlias(newAlias);
                    finishBiometricError(cancellation, reply, id, EnrollmentErrorCode.SENSOR_COMMUNICATION_FAILED);
                }
            }
            @Override public void onNotRecognized() {
                if (passkeyCancellation != cancellation) return;
                lastFingerprintPromptState = "not-recognized";
                Toast.makeText(MainActivity.this, "Fingerprint not recognized. Try again.", Toast.LENGTH_SHORT).show();
            }
            @Override public void onError(EnrollmentErrorCode error) {
                if (newAlias != null) deleteKeystoreAlias(newAlias);
                if (passkeyCancellation != cancellation) return;
                lastFingerprintPromptState = error == EnrollmentErrorCode.LOCKOUT || error == EnrollmentErrorCode.LOCKOUT_PERMANENT
                        ? "locked-out" : error == EnrollmentErrorCode.TIMEOUT ? "timeout"
                        : error == EnrollmentErrorCode.ENROLLMENT_INTERRUPTED ? "cancelled" : "error";
                finishBiometricError(cancellation, reply, id, error);
            }
        });
    }

    private void completeAuthorizedSignature(CancellationSignal cancellation, JavaScriptReplyProxy reply,
                                             String id, Signature signature, byte[] authData,
                                             byte[] clientData, @Nullable String newAlias,
                                             boolean fingerprintOnly,
                                             SignedResponse response) throws Exception {
        try {
            signature.update(authData);
            signature.update(MessageDigest.getInstance("SHA-256").digest(clientData));
            byte[] signed = signature.sign();
            if (fingerprintOnly) lastFingerprintPromptState = "key-authorized";
            JSONObject payload = response.build(signed);
            finishPasskeyRequest(cancellation, reply, id, payload, null);
        } catch (android.security.keystore.UserNotAuthenticatedException notAuthorized) {
            if (fingerprintOnly) lastFingerprintPromptState = "key-authorization-failed";
            if (newAlias != null) deleteKeystoreAlias(newAlias);
            finishBiometricError(cancellation, reply, id, fingerprintOnly
                    ? EnrollmentErrorCode.FINGERPRINT_STRONG_BIOMETRIC_REQUIRED
                    : EnrollmentErrorCode.STRONG_BIOMETRIC_REQUIRED);
        }
    }

    private void createWithAndroidKeystoreBiometric(CancellationSignal cancellation, JavaScriptReplyProxy reply,
                                                     String id, JSONObject options, String rpId, String guidance, boolean fingerprintOnly) {
        byte[] credentialId = new byte[32];
        new SecureRandom().nextBytes(credentialId);
        String encodedId = base64UrlEncode(credentialId);
        String alias = KEYSTORE_ALIAS_PREFIX + encodedId;
        try {
            String userHandle = options.getJSONObject("user").getString("id");
            if (userHandle.isEmpty()) throw new JSONException("Missing user handle");
            KeyPair pair = AndroidBiometricKeyPolicy.generate(alias);
            if (!isBiometricKey(pair.getPrivate())) {
                deleteKeystoreAlias(alias);
                finishBiometricError(cancellation, reply, id, EnrollmentErrorCode.STRONG_BIOMETRIC_REQUIRED);
                return;
            }
            ECPoint point = ((ECPublicKey) pair.getPublic()).getW();
            byte[] cose = buildCoseEc2PublicKey(toFixed32UnsignedBytes(point.getAffineX()),
                    toFixed32UnsignedBytes(point.getAffineY()));
            byte[] authData = buildAttestedAuthData(rpId, credentialId, cose);
            byte[] clientData = buildClientDataJson("webauthn.create", options.getString("challenge"));
            Signature signature = Signature.getInstance("SHA256withECDSA");
            signature.initSign(pair.getPrivate());
            authorizeSignature(cancellation, reply, id, signature, authData, clientData, guidance, alias,
                    fingerprintOnly, proof -> {
                // WebAuthn requests attestation "none". Verify possession locally before linking the key.
                Signature verifier = Signature.getInstance("SHA256withECDSA");
                verifier.initVerify(pair.getPublic());
                verifier.update(authData);
                verifier.update(MessageDigest.getInstance("SHA-256").digest(clientData));
                if (!verifier.verify(proof)) throw new SecurityException("Key verification failed");
                JSONObject response = new JSONObject()
                        .put("clientDataJSON", base64UrlEncode(clientData))
                        .put("attestationObject", base64UrlEncode(buildAttestationObject(authData)))
                        .put("transports", new JSONArray().put("internal"));
                JSONObject payload = credentialPayload(encodedId, response);
                saveKeystoreEntry(encodedId, alias, rpId, userHandle, 1);
                return payload;
            });
        } catch (Exception e) {
            deleteKeystoreAlias(alias);
            finishBiometricError(cancellation, reply, id, EnrollmentErrorCode.SENSOR_INITIALIZATION_FAILED);
        }
    }

    private void getWithAndroidKeystoreBiometric(CancellationSignal cancellation, JavaScriptReplyProxy reply,
                                                  String id, JSONObject options, String rpId, PreparedPasskey prepared,
                                                  String guidance, boolean fingerprintOnly) {
        JSONObject entry = prepared.entry;
        String encodedId = entry.optString("credentialId");
        String alias = entry.optString("alias");
        String userHandle = entry.optString("userHandle");
        long nextCount = Math.max(1L, entry.optLong("signCount", 1L)) + 1L;
        try {
            byte[] clientData = buildClientDataJson("webauthn.get", options.getString("challenge"));
            byte[] authData = buildAssertionAuthData(rpId, nextCount);
            authorizeSignature(cancellation, reply, id, prepared.signature, authData, clientData, guidance, null,
                    fingerprintOnly, signed -> {
                JSONObject response = new JSONObject()
                        .put("clientDataJSON", base64UrlEncode(clientData))
                        .put("authenticatorData", base64UrlEncode(authData))
                        .put("signature", base64UrlEncode(signed));
                if (!userHandle.isEmpty()) response.put("userHandle", userHandle);
                JSONObject payload = credentialPayload(encodedId, response);
                saveKeystoreEntry(encodedId, alias, rpId, userHandle, nextCount);
                return payload;
            });
        } catch (Exception e) {
            finishBiometricError(cancellation, reply, id, EnrollmentErrorCode.SENSOR_INITIALIZATION_FAILED);
        }
    }

    private static JSONObject credentialPayload(String id, JSONObject response) throws JSONException {
        return new JSONObject().put("id", id).put("rawId", id).put("type", "public-key").put("response", response);
    }

    private JSONObject readKeystoreEntries() {
        try {
            SharedPreferences prefs = getSharedPreferences(KEYSTORE_PREFS, MODE_PRIVATE);
            String raw = prefs.getString(KEYSTORE_ENTRIES_KEY, "{}");
            return new JSONObject(raw != null ? raw : "{}");
        } catch (JSONException ignored) {
            return new JSONObject();
        }
    }

    private void writeKeystoreEntries(JSONObject entries) {
        SharedPreferences prefs = getSharedPreferences(KEYSTORE_PREFS, MODE_PRIVATE);
        prefs.edit().putString(KEYSTORE_ENTRIES_KEY, entries.toString()).apply();
    }

    private synchronized void saveKeystoreEntry(String credIdB64, String alias, String rpId, String userHandle, long signCount) {
        try {
            JSONObject entries = readKeystoreEntries();
            JSONObject existing = entries.optJSONObject(credIdB64);
            long createdAt = existing != null ? existing.optLong("createdAt", System.currentTimeMillis()) : System.currentTimeMillis();
            JSONObject entry = new JSONObject()
                    .put("credentialId", credIdB64)
                    .put("alias", alias)
                    .put("rpId", rpId)
                    .put("userHandle", userHandle)
                    .put("signCount", signCount)
                    .put("strong", true)
                    .put("createdAt", createdAt);
            entries.put(credIdB64, entry);
            writeKeystoreEntries(entries);
        } catch (JSONException ignored) {
        }
    }

    private void deleteKeystoreAlias(String alias) {
        try {
            KeyStore ks = KeyStore.getInstance("AndroidKeyStore");
            ks.load(null);
            if (ks.containsAlias(alias)) ks.deleteEntry(alias);
        } catch (Exception ignored) {
        }
    }

    private static final class PreparedPasskey {
        final JSONObject entry;
        final Signature signature;

        PreparedPasskey(JSONObject entry, Signature signature) {
            this.entry = entry;
            this.signature = signature;
        }
    }

    // Only local availability checks may omit the server allow-list. An empty list matches nothing.
    @Nullable
    private synchronized PreparedPasskey preparePasskey(String rpId, @Nullable JSONArray allowed)
            throws Exception {
        JSONObject entries = readKeystoreEntries();
        JSONArray candidates = allowed == null ? entries.names() : allowed;
        if (candidates == null || candidates.length() == 0) return null;
        KeyStore store = KeyStore.getInstance("AndroidKeyStore");
        store.load(null);
        boolean dirty = false;
        try {
            for (int i = 0; i < candidates.length(); i++) {
                JSONObject descriptor = candidates.optJSONObject(i);
                String id = allowed == null ? candidates.optString(i)
                        : descriptor == null ? "" : normalizeBase64Url(descriptor.optString("id", ""));
                JSONObject entry = entries.optJSONObject(id);
                if (entry == null || !rpId.equalsIgnoreCase(entry.optString("rpId", ""))
                        || !entry.optBoolean("strong", true)) continue;
                String alias = entry.optString("alias", "");
                if (!alias.equals(KEYSTORE_ALIAS_PREFIX + id) || !id.equals(entry.optString("credentialId"))) continue;

                try {
                    PrivateKey key = (PrivateKey) store.getKey(alias, null);
                    if (key != null && isBiometricKey(key)) {
                        // An invalidated key may still have an alias. Initialization checks it
                        // without signing anything or bypassing the biometric prompt.
                        Signature signature = Signature.getInstance("SHA256withECDSA");
                        signature.initSign(key);
                        return new PreparedPasskey(entry, signature);
                    }
                    if (key == null && store.containsAlias(alias)) {
                        throw new java.security.KeyStoreException("Device key temporarily unavailable");
                    }
                } catch (Exception error) {
                    // Some providers wrap invalidation in an UnrecoverableKeyException.
                    if (!(error instanceof KeyPermanentlyInvalidatedException)
                            && !(error.getCause() instanceof KeyPermanentlyInvalidatedException)) throw error;
                    deleteKeystoreAlias(alias);
                }
                entries.remove(id);
                dirty = true;
            }
            return null;
        } finally {
            if (dirty) writeKeystoreEntries(entries);
        }
    }

    private boolean hasLocalKeystorePasskey(String rpId, @Nullable JSONArray allowed) {
        try {
            return preparePasskey(rpId, allowed) != null;
        } catch (Exception unavailable) {
            // A transient Keystore failure must never erase a credential.
            return false;
        }
    }

    private byte[] buildClientDataJson(String type, String challenge) throws JSONException {
        JSONObject clientData = new JSONObject()
                .put("type", type)
                .put("challenge", challenge)
                .put("origin", getWebAuthnOrigin())
                .put("crossOrigin", false);
        return clientData.toString().getBytes(StandardCharsets.UTF_8);
    }

    private String getWebAuthnOrigin() {
        byte[] cert = getSigningCertificateBytes();
        if (cert != null) {
            try {
                byte[] digest = MessageDigest.getInstance("SHA-256").digest(cert);
                return "android:apk-key-hash:" + base64UrlEncode(digest);
            } catch (Exception ignored) {
            }
        }
        return APP_URL;
    }

    @Nullable
    private byte[] getSigningCertificateBytes() {
        try {
            PackageManager pm = getPackageManager();
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                PackageInfo info = pm.getPackageInfo(getPackageName(), PackageManager.GET_SIGNING_CERTIFICATES);
                SigningInfo signingInfo = info.signingInfo;
                if (signingInfo != null) {
                    android.content.pm.Signature[] sigs = signingInfo.hasMultipleSigners()
                            ? signingInfo.getApkContentsSigners()
                            : signingInfo.getSigningCertificateHistory();
                    if (sigs != null && sigs.length > 0) {
                        return sigs[0].toByteArray();
                    }
                }
            } else {
                @SuppressWarnings("deprecation")
                PackageInfo info = pm.getPackageInfo(getPackageName(), PackageManager.GET_SIGNATURES);
                if (info.signatures != null && info.signatures.length > 0) {
                    return info.signatures[0].toByteArray();
                }
            }
        } catch (Exception ignored) {
        }
        return null;
    }

    private static byte[] toFixed32UnsignedBytes(BigInteger value) {
        byte[] raw = value.toByteArray();
        byte[] out = new byte[32];
        if (raw.length == 32) {
            return raw;
        } else if (raw.length > 32) {
            System.arraycopy(raw, raw.length - 32, out, 0, 32);
        } else {
            System.arraycopy(raw, 0, out, 32 - raw.length, raw.length);
        }
        return out;
    }

    private static byte[] buildCoseEc2PublicKey(byte[] x32, byte[] y32) {
        ByteArrayOutputStream out = new ByteArrayOutputStream(80);
        // Map(5): {1: 2, 3: -7, -1: 1, -2: bstr(32), -3: bstr(32)}
        out.write(0xa5);
        out.write(0x01); out.write(0x02); // kty: EC2
        out.write(0x03); out.write(0x26); // alg: ES256 (-7 -> 0x20 | 6)
        out.write(0x20); out.write(0x01); // crv: P-256 (-1 -> 0x20 | 0)
        out.write(0x21); writeCborBytes(out, x32); // x (-2 -> 0x20 | 1)
        out.write(0x22); writeCborBytes(out, y32); // y (-3 -> 0x20 | 2)
        return out.toByteArray();
    }

    private static byte[] buildAttestedAuthData(String rpId, byte[] credId, byte[] cosePublicKey) throws Exception {
        byte[] rpIdHash = MessageDigest.getInstance("SHA-256").digest(rpId.getBytes(StandardCharsets.UTF_8));
        ByteArrayOutputStream out = new ByteArrayOutputStream(64 + credId.length + cosePublicKey.length);
        out.write(rpIdHash);
        out.write(0x45); // UP (0x01) | UV (0x04) | AT (0x40)
        out.write(0x00); out.write(0x00); out.write(0x00); out.write(0x01); // signCount = 1
        out.write(new byte[16]); // AAGUID (zeroes for software/Keystore)
        out.write((credId.length >> 8) & 0xff);
        out.write(credId.length & 0xff);
        out.write(credId);
        out.write(cosePublicKey);
        return out.toByteArray();
    }

    private static byte[] buildAssertionAuthData(String rpId, long signCount) throws Exception {
        byte[] rpIdHash = MessageDigest.getInstance("SHA-256").digest(rpId.getBytes(StandardCharsets.UTF_8));
        ByteArrayOutputStream out = new ByteArrayOutputStream(37);
        out.write(rpIdHash);
        out.write(0x05); // UP (0x01) | UV (0x04)
        out.write((int) ((signCount >>> 24) & 0xff));
        out.write((int) ((signCount >>> 16) & 0xff));
        out.write((int) ((signCount >>> 8) & 0xff));
        out.write((int) (signCount & 0xff));
        return out.toByteArray();
    }

    private static byte[] buildAttestationObject(byte[] authData) {
        ByteArrayOutputStream out = new ByteArrayOutputStream(authData.length + 32);
        out.write(0xa3); // Map(3)
        writeCborText(out, "fmt");
        writeCborText(out, "none");
        writeCborText(out, "attStmt");
        out.write(0xa0); // Empty map {}
        writeCborText(out, "authData");
        writeCborBytes(out, authData);
        return out.toByteArray();
    }

    private static void writeCborHeader(ByteArrayOutputStream out, int majorType, int length) {
        int base = majorType << 5;
        if (length < 24) {
            out.write(base | length);
        } else if (length < 256) {
            out.write(base | 24);
            out.write(length);
        } else {
            out.write(base | 25);
            out.write((length >> 8) & 0xff);
            out.write(length & 0xff);
        }
    }

    private static void writeCborBytes(ByteArrayOutputStream out, byte[] data) {
        writeCborHeader(out, 2, data.length);
        out.write(data, 0, data.length);
    }

    private static void writeCborText(ByteArrayOutputStream out, String text) {
        byte[] utf8 = text.getBytes(StandardCharsets.UTF_8);
        writeCborHeader(out, 3, utf8.length);
        out.write(utf8, 0, utf8.length);
    }

    private static String base64UrlEncode(byte[] bytes) {
        return Base64.encodeToString(bytes, Base64.URL_SAFE | Base64.NO_PADDING | Base64.NO_WRAP);
    }

    private static String normalizeBase64Url(String input) {
        if (input == null || input.isEmpty()) return "";
        try {
            byte[] decoded = Base64.decode(input, Base64.URL_SAFE | Base64.NO_PADDING | Base64.NO_WRAP);
            return base64UrlEncode(decoded);
        } catch (IllegalArgumentException ignored) {
            return input.replace('+', '-').replace('/', '_').replaceAll("=+$", "");
        }
    }

    private void finishPasskeyRequest(CancellationSignal cancellation, JavaScriptReplyProxy reply,
                                      String id, @Nullable JSONObject assertion, @Nullable String error) {
        finishPasskeyRequest(cancellation, reply, id, assertion, error, null);
    }

    private void finishPasskeyRequest(CancellationSignal cancellation, JavaScriptReplyProxy reply,
                                      String id, @Nullable JSONObject assertion, @Nullable String error,
                                      @Nullable String nativeErrorCode) {
        if (passkeyCancellation != cancellation) return;
        passkeyCancellation = null;
        passkeyRequestId = null;
        activeBiometricPrompt = null;
        activeFingerprintCancellation = null;
        if (isAttendanceOriginUrl(webView.getUrl())) {
            sendPasskeyReply(reply, id, assertion, error, nativeErrorCode);
        }
    }

    private void cancelPasskeyRequest() {
        CancellationSignal cancellation = passkeyCancellation;
        BiometricPrompt prompt = activeBiometricPrompt;
        CancellationSignal fingerprintCancellation = activeFingerprintCancellation;
        passkeyCancellation = null;
        passkeyRequestId = null;
        activeBiometricPrompt = null;
        activeFingerprintCancellation = null;
        if (prompt != null) {
            try {
                prompt.cancelAuthentication();
            } catch (Exception ignored) {
            }
        }
        if (fingerprintCancellation != null) {
            lastFingerprintPromptState = "cancelled";
            fingerprintCancellation.cancel();
        }
        if (cancellation != null) cancellation.cancel();
    }

    // ── IN-APP APK UPDATER BRIDGE ─────────────────────────────────────────────

    private void pushUpdateStateToWebView(@NonNull String stateJson) {
        if (webView == null) return;
        webView.post(() -> {
            if (webView == null || isFinishing() || isDestroyed()) return;
            if (!isAttendanceOriginUrl(webView.getUrl())) return;
            String js = "window.AppUpdater&&window.AppUpdater.onNativeState(" + JSONObject.quote(stateJson) + ");";
            webView.evaluateJavascript(js, null);
        });
    }

    private static void sendPasskeyReply(JavaScriptReplyProxy reply, String id,
                                         @Nullable JSONObject assertion, @Nullable String error) {
        sendPasskeyReply(reply, id, assertion, error, null);
    }

    private static void sendPasskeyReply(JavaScriptReplyProxy reply, String id,
                                         @Nullable JSONObject assertion, @Nullable String error,
                                         @Nullable String nativeErrorCode) {
        try {
            JSONObject response = new JSONObject().put("id", id);
            if (assertion != null) {
                response.put("assertion", assertion);
                response.put("credential", assertion);
            } else {
                response.put("error", error);
                if (nativeErrorCode != null) response.put("nativeErrorCode", nativeErrorCode);
            }
            reply.postMessage(response.toString());
        } catch (JSONException ignored) {
            // All reply data is non-sensitive protocol metadata.
        }
    }

    @Override
    protected void onSaveInstanceState(@NonNull Bundle outState) {
        super.onSaveInstanceState(outState);
        String url = webView.getUrl();
        if (launchError.getVisibility() != View.VISIBLE && url != null && isAttendanceUrl(Uri.parse(url))) {
            outState.putString(WEB_VIEW_ORIGIN_STATE, APP_URL);
            webView.saveState(outState);
        }
    }

    /**
     * JavaScript Interface that exposes hardware/installation stable device binding metadata.
     */
    public class AndroidDeviceBridge {
        private final android.content.Context mContext;

        public AndroidDeviceBridge(android.content.Context context) {
            this.mContext = context;
        }

        @android.webkit.JavascriptInterface
        public String getNativeDeviceId() {
            android.content.SharedPreferences prefs = mContext.getSharedPreferences("app_device_binding", android.content.Context.MODE_PRIVATE);
            String id = prefs.getString("native_device_id", null);
            if (id == null || id.trim().isEmpty()) {
                id = "and_" + java.util.UUID.randomUUID().toString().replace("-", "");
                prefs.edit().putString("native_device_id", id).apply();
            }
            return id;
        }

        @android.webkit.JavascriptInterface
        public String getNativeDeviceModel() {
            String manufacturer = Build.MANUFACTURER != null ? Build.MANUFACTURER : "";
            String model = Build.MODEL != null ? Build.MODEL : "Android Device";
            if (model.toLowerCase().startsWith(manufacturer.toLowerCase())) {
                return model;
            }
            return (manufacturer + " " + model).trim();
        }

        @android.webkit.JavascriptInterface
        public boolean isNativeApp() {
            return true;
        }

        @android.webkit.JavascriptInterface
        public void enablePhoneNotifications(String firebase) {
            if (!onAttendanceOrigin) {
                return;
            }
            PhoneNotifications.enable(getApplicationContext(), firebase, token -> runOnUiThread(() -> {
                if (webView != null && !isDestroyed() && isAttendanceOriginUrl(webView.getUrl())) {
                    webView.evaluateJavascript("window.__ocPhoneNotificationToken&&window.__ocPhoneNotificationToken("
                            + JSONObject.quote(token) + ");", null);
                }
            }));
        }

        /** Goes on with the location check while the phone is locked, until the class session ends. */
        @android.webkit.JavascriptInterface
        public void startClassLocation(String details) {
            runOnUiThread(() -> {
                if (onAttendanceOrigin && ClassLocationService.appVisible && webView != null) {
                    ClassLocationService.start(getApplicationContext(), details, webView.getSettings().getUserAgentString());
                }
            });
        }

        @android.webkit.JavascriptInterface
        public boolean isLocationMocked() {
            return onAttendanceOrigin && ClassLocationService.isMocked(getApplicationContext());
        }

        @android.webkit.JavascriptInterface
        public void stopClassLocation() {
            if (onAttendanceOrigin) {
                ClassLocationService.stop(getApplicationContext());
            }
        }

        @android.webkit.JavascriptInterface
        public void vibrateAlert() {
            if (onAttendanceOrigin && activityResumed) {
                ClassLocationService.vibrate(getApplicationContext());
            }
        }

        @android.webkit.JavascriptInterface
        public String getLastIdentifier() {
            try {
                android.content.SharedPreferences prefs = mContext.getSharedPreferences("app_device_binding", android.content.Context.MODE_PRIVATE);
                return prefs.getString("last_user_identifier", "");
            } catch (Exception e) {
                return "";
            }
        }

        @android.webkit.JavascriptInterface
        public void setLastIdentifier(String identifier) {
            try {
                android.content.SharedPreferences prefs = mContext.getSharedPreferences("app_device_binding", android.content.Context.MODE_PRIVATE);
                if (identifier == null || identifier.trim().isEmpty()) {
                    prefs.edit().remove("last_user_identifier").apply();
                } else {
                    prefs.edit().putString("last_user_identifier", identifier.trim()).apply();
                }
            } catch (Exception e) {}
        }

        @android.webkit.JavascriptInterface
        public boolean isBiometricAvailable() {
            SensorCapabilityProfile profile = biometricProfile();
            return profile.hasEnrolledBiometrics() && profile.getAvailabilityError() == null;
        }

        @android.webkit.JavascriptInterface
        public boolean isStrongBiometricAvailable() {
            return biometricProfile().getBiometricStrength() == SensorCapabilityProfile.BiometricStrength.STRONG_CLASS_3;
        }

        @android.webkit.JavascriptInterface
        public String getBiometricCapabilities() {
            if (!onAttendanceOrigin) return "{}";
            return biometricProfile().toJsonString();
        }

        @android.webkit.JavascriptInterface
        public boolean isStrictFingerprintOnlySupported() {
            if (!onAttendanceOrigin) return false;
            return FingerprintCapabilities.inspect(new AndroidFingerprintCapabilities(MainActivity.this))
                    .isStrictFingerprintOnlyAvailable();
        }

        @android.webkit.JavascriptInterface
        public String getFingerprintDiagnostics() {
            if (!onAttendanceOrigin) return "{}";
            try {
                JSONObject diagnostic = AndroidFingerprintCapabilities.diagnostic(MainActivity.this);
                diagnostic.getJSONObject("fingerprint").getJSONObject("authentication")
                        .put("prompt", lastFingerprintPromptState);
                return diagnostic.toString();
            } catch (JSONException | RuntimeException error) {
                return "{}";
            }
        }

        @android.webkit.JavascriptInterface
        public String getFingerprintSensorCapabilities() {
            return getBiometricCapabilities();
        }

        @android.webkit.JavascriptInterface
        public String getFacePerformanceCapabilities() {
            if (!onAttendanceOrigin) return "{}";
            try {
                JSONObject result = new JSONObject();
                result.put("androidApi", Build.VERSION.SDK_INT);
                android.app.ActivityManager manager = (android.app.ActivityManager)
                        mContext.getSystemService(android.content.Context.ACTIVITY_SERVICE);
                if (manager != null) {
                    android.app.ActivityManager.MemoryInfo memory = new android.app.ActivityManager.MemoryInfo();
                    manager.getMemoryInfo(memory);
                    result.put("lowRamDevice", manager.isLowRamDevice());
                    result.put("memoryPressure", memory.lowMemory);
                }
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                    android.os.PowerManager power = (android.os.PowerManager)
                            mContext.getSystemService(android.content.Context.POWER_SERVICE);
                    if (power != null) result.put("thermalStatus", power.getCurrentThermalStatus());
                }
                return result.toString();
            } catch (RuntimeException | JSONException error) {
                return "{}";
            }
        }

        @android.webkit.JavascriptInterface
        public boolean hasLocalPasskey() {
            String host = APP_ORIGIN.getHost();
            return onAttendanceOrigin && host != null && hasLocalKeystorePasskey(host, null);
        }

        /** Only a capability check may search every key. Account checks require an explicit list. */
        @android.webkit.JavascriptInterface
        public boolean matchesLocalPasskey(String allowCredentialsJson) {
            String host = APP_ORIGIN.getHost();
            if (!onAttendanceOrigin || host == null || allowCredentialsJson == null) return false;
            try {
                JSONArray allow = new JSONArray(allowCredentialsJson);
                return allow.length() > 0 && hasLocalKeystorePasskey(host, allow);
            } catch (JSONException ex) {
                return false;
            }
        }

        @android.webkit.JavascriptInterface
        public int getAppVersionCode() {
            return updateManager != null ? (int) updateManager.getInstalledVersionCode() : BuildConfig.VERSION_CODE;
        }

        @android.webkit.JavascriptInterface
        public String getAppVersionName() {
            return updateManager != null ? updateManager.getInstalledVersionName() : BuildConfig.VERSION_NAME;
        }

        @android.webkit.JavascriptInterface
        public String getUpdateState() {
            return updateManager != null ? updateManager.getStateJson() : "{}";
        }

        @android.webkit.JavascriptInterface
        public void checkForAppUpdate() {
            if (updateManager != null) {
                updateManager.checkForUpdate(true);
            }
        }

        @android.webkit.JavascriptInterface
        public void installAppUpdate() {
            if (updateManager != null) {
                runOnUiThread(() -> updateManager.installStagedUpdate(MainActivity.this));
            }
        }

        @android.webkit.JavascriptInterface
        public void dismissAppUpdate(int versionCode) {
            if (updateManager != null) {
                updateManager.dismissVersion(versionCode);
            }
        }

        @android.webkit.JavascriptInterface
        public String getStaticSafeAreaInsets() {
            try {
                float density = Math.max(1.0f, getResources().getDisplayMetrics().density);
                Insets safe = systemSafeInsets;
                JSONObject json = new JSONObject();
                json.put("top", Math.round(safe.top / density));
                json.put("right", Math.round(safe.right / density));
                json.put("bottom", Math.round(safe.bottom / density));
                json.put("left", Math.round(safe.left / density));
                return json.toString();
            } catch (Exception ex) {
                return "{\"top\":0,\"right\":0,\"bottom\":0,\"left\":0}";
            }
        }

        @android.webkit.JavascriptInterface
        public boolean isDockedKeyboardVisible() {
            return dockedKeyboardVisible;
        }

        @android.webkit.JavascriptInterface
        public int getStableViewportHeight() {
            float density = Math.max(1.0f, getResources().getDisplayMetrics().density);
            return Math.round(getStableWindowHeightPx() / density);
        }

        @android.webkit.JavascriptInterface
        public boolean setScreenBrightness(float level) {
            if (!activityResumed || !onAttendanceOrigin
                    || Float.isNaN(level) || Float.isInfinite(level)
                    || level < 0.05f || level > 1.0f) {
                return false;
            }
            applyWindowScreenBrightness(level);
            return true;
        }

        @android.webkit.JavascriptInterface
        public void clearScreenBrightness() {
            clearWindowScreenBrightness();
        }
    }

    private void applyWindowScreenBrightness(float requested) {
        if (Float.isNaN(requested) || Float.isInfinite(requested)) return;
        final float clamped = Math.max(0.05f, Math.min(1.0f, requested));
        final int generation = screenBrightnessGeneration.incrementAndGet();
        runOnUiThread(() -> {
            if (generation != screenBrightnessGeneration.get()
                    || !activityResumed || isFinishing() || isDestroyed()
                    || webView == null || !isAttendanceOriginUrl(webView.getUrl())) {
                return;
            }
            android.view.Window window = getWindow();
            if (window == null) return;
            float effective = clamped;
            try {
                int current = android.provider.Settings.System.getInt(
                        getContentResolver(),
                        android.provider.Settings.System.SCREEN_BRIGHTNESS,
                        -1
                );
                if (current >= 0 && current <= 255) {
                    float currentRatio = Math.max(0.05f, Math.min(1.0f, current / 255.0f));
                    if (effective < currentRatio) {
                        effective = currentRatio;
                    }
                }
            } catch (Exception ignored) {
                // Keep the clamped requested brightness when the system value cannot be read.
            }
            WindowManager.LayoutParams lp = window.getAttributes();
            if (screenBrightnessOverrideActive && Math.abs(lp.screenBrightness - effective) < 0.01f) {
                return;
            }
            lp.screenBrightness = effective;
            window.setAttributes(lp);
            screenBrightnessOverrideActive = true;
        });
    }

    private void clearWindowScreenBrightness() {
        screenBrightnessGeneration.incrementAndGet();
        if (!screenBrightnessOverrideActive) return;
        screenBrightnessOverrideActive = false;
        runOnUiThread(() -> {
            android.view.Window window = getWindow();
            if (window == null) return;
            WindowManager.LayoutParams lp = window.getAttributes();
            if (lp.screenBrightness != WindowManager.LayoutParams.BRIGHTNESS_OVERRIDE_NONE) {
                lp.screenBrightness = WindowManager.LayoutParams.BRIGHTNESS_OVERRIDE_NONE;
                window.setAttributes(lp);
            }
        });
    }

    @SuppressWarnings("deprecation")
    private int getStableWindowHeightPx() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            // WindowMetrics bounds include the status and navigation bar areas. Unlike the
            // DecorView's laid-out height, they remain constant while those bars overlay the app.
            return getWindowManager().getCurrentWindowMetrics().getBounds().height();
        }

        // On older Android versions, use the display's real bounds instead of the decor frame,
        // which can be resized by system UI transitions. It updates naturally after rotation.
        Point displaySize = new Point();
        getWindowManager().getDefaultDisplay().getRealSize(displaySize);
        return displaySize.y;
    }
}
