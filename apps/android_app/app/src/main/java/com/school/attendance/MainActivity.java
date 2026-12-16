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
import android.provider.Settings;
import android.security.keystore.KeyGenParameterSpec;
import android.security.keystore.KeyPermanentlyInvalidatedException;
import android.security.keystore.KeyProperties;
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
import androidx.credentials.CreateCredentialResponse;
import androidx.credentials.CreatePublicKeyCredentialRequest;
import androidx.credentials.CreatePublicKeyCredentialResponse;
import androidx.credentials.CredentialManager;
import androidx.credentials.CredentialManagerCallback;
import androidx.credentials.GetCredentialRequest;
import androidx.credentials.GetCredentialResponse;
import androidx.credentials.GetPublicKeyCredentialOption;
import androidx.credentials.PublicKeyCredential;
import androidx.credentials.exceptions.CreateCredentialCancellationException;
import androidx.credentials.exceptions.CreateCredentialException;
import androidx.credentials.exceptions.GetCredentialCancellationException;
import androidx.credentials.exceptions.GetCredentialException;
import androidx.credentials.exceptions.GetCredentialProviderConfigurationException;
import androidx.credentials.exceptions.GetCredentialUnsupportedException;
import androidx.credentials.exceptions.NoCredentialException;
import androidx.webkit.JavaScriptReplyProxy;
import androidx.webkit.WebMessageCompat;
import androidx.webkit.WebSettingsCompat;
import androidx.webkit.WebViewCompat;
import androidx.webkit.WebViewFeature;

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
import java.security.KeyPairGenerator;
import java.security.KeyStore;
import java.security.MessageDigest;
import java.security.PrivateKey;
import java.security.SecureRandom;
import java.security.Signature;
import java.security.interfaces.ECPublicKey;
import java.security.spec.ECGenParameterSpec;
import java.security.spec.ECPoint;
import java.util.ArrayList;
import java.util.Collections;
import java.util.Iterator;
import java.util.List;
import java.util.concurrent.Executor;

public class MainActivity extends AppCompatActivity {

    private static final String APP_URL = "https://" + BuildConfig.ATTENDANCE_HOST;
    private static final boolean TUNNEL_BUILD = BuildConfig.ATTENDANCE_HOST.endsWith(".ngrok-free.dev");
    private static final Uri APP_ORIGIN = Uri.parse(APP_URL);
    private static final String SIGN_IN_URL = APP_URL + "/login";
    private static final String WEB_VIEW_ORIGIN_STATE = "attendance.webViewOrigin";
    private static final String KEYSTORE_PREFS = "app_passkey_keystore";
    private static final String KEYSTORE_ENTRIES_KEY = "entries_json";
    private static final String KEYSTORE_ALIAS_PREFIX = "att_passkey_";
    private static final int PERMISSION_REQUEST_CODE = 1001;
    private static final int CAMERA_PERMISSION_REQUEST_CODE = 1002;
    private static final int FILE_CHOOSER_REQUEST_CODE = 1003;
    private static final int INSTALL_UNKNOWN_APPS_REQUEST_CODE = 1004;

    private WebView webView;
    private ProgressBar progressBar;
    private View launchError;
    private ValueCallback<Uri[]> fileUploadCallback;
    private PermissionRequest pendingPermissionRequest;
    private CancellationSignal passkeyCancellation;
    private String passkeyRequestId;
    private BiometricPrompt activeBiometricPrompt;
    private volatile boolean apkUpdateCheckInFlight = false;
    private volatile boolean apkDownloadInFlight = false;
    private long lastAutoApkCheckAtMs = 0L;
    private long dismissedApkVersionCode = -1L;
    private File pendingUpdateApkFile;
    private AlertDialog activeUpdateDialog;
    // The JavaScript bridge reads these snapshots off the UI thread.
    private View rootContainer;
    private volatile Insets systemSafeInsets = Insets.NONE;
    private volatile int lastInsetOrientation = Configuration.ORIENTATION_UNDEFINED;
    private volatile boolean hasAuthoritativeInsets = false;
    private volatile boolean dockedKeyboardVisible;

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

        setupWebView();
        checkAndRequestPermissions();
        maybeAutoCheckForApkUpdate();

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
        if (savedInstanceState == null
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

        // WebView disables WebAuthn by default. Enable its Credential Manager
        // integration so the login page can show Android's biometric/passkey UI.
        if (WebViewFeature.isFeatureSupported(WebViewFeature.WEB_AUTHENTICATION)) {
            WebSettingsCompat.setWebAuthenticationSupport(
                    settings,
                    WebSettingsCompat.WEB_AUTHENTICATION_SUPPORT_FOR_APP
            );
        }

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P
                && WebViewFeature.isFeatureSupported(WebViewFeature.WEB_MESSAGE_LISTENER)) {
            WebViewCompat.addWebMessageListener(webView, "AttendancePasskey",
                    Collections.singleton(APP_URL), this::onPasskeyMessage);
        }

        // Native Device Binding Bridge: exposes stable hardware/app installation UUID
        webView.addJavascriptInterface(new AndroidDeviceBridge(this), "AndroidDeviceBridge");

        // Customize User Agent so server knows it's the official Android app wrapper
        String defaultUa = settings.getUserAgentString();
        settings.setUserAgentString(defaultUa + " SmartAttendanceApp/1.0 (Android Native)");

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public void onPageStarted(WebView view, String url, Bitmap favicon) {
                cancelPasskeyRequest();
                launchError.setVisibility(View.GONE);
                view.setVisibility(View.VISIBLE);
                progressBar.setVisibility(View.VISIBLE);
                super.onPageStarted(view, url, favicon);
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                progressBar.setVisibility(View.GONE);
                super.onPageFinished(view, url);
                pushSafeAreaInsetsToWebView();
                if (launchError.getVisibility() == View.VISIBLE) {
                    return;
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

            // Grants camera permission for HTML5 QR Code scanning
            @Override
            public void onPermissionRequest(final PermissionRequest request) {
                runOnUiThread(() -> {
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
        } else if (requestCode == INSTALL_UNKNOWN_APPS_REQUEST_CODE) {
            File apk = pendingUpdateApkFile;
            pendingUpdateApkFile = null;
            if (apk != null && apk.exists()) {
                if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O || getPackageManager().canRequestPackageInstalls()) {
                    launchApkInstallerIntent(apk);
                } else {
                    Toast.makeText(this, "Enable \"Allow from this source\" to install the update.", Toast.LENGTH_LONG).show();
                }
            }
        } else {
            super.onActivityResult(requestCode, resultCode, data);
        }
    }

    @Override
    protected void onResume() {
        super.onResume();
        ViewCompat.requestApplyInsets(rootContainer != null ? rootContainer : getWindow().getDecorView());
        maybeAutoCheckForApkUpdate();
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

    private void maybeAutoCheckForApkUpdate() {
        long now = android.os.SystemClock.elapsedRealtime();
        if (lastAutoApkCheckAtMs > 0L && (now - lastAutoApkCheckAtMs) < 15000L) {
            return;
        }
        lastAutoApkCheckAtMs = now;
        checkForApkUpdate(false);
    }

    @Override
    protected void onDestroy() {
        cancelPasskeyRequest();
        if (activeUpdateDialog != null && activeUpdateDialog.isShowing()) {
            activeUpdateDialog.dismiss();
            activeUpdateDialog = null;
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
        if ("capabilities".equals(type)) {
            try {
                JSONObject caps = new JSONObject()
                        .put("strongBiometric", canUseStrongBiometricPrompt())
                        .put("hasLocalKeystorePasskey", findLatestKeystoreEntry(APP_ORIGIN.getHost()) != null);
                JSONObject payload = new JSONObject().put("id", id).put("capabilities", caps);
                reply.postMessage(payload.toString());
            } catch (JSONException ignored) {
            }
            return;
        }

        if ("create".equals(type)) {
            handlePasskeyCreate(reply, id, request.optJSONObject("publicKey"));
            return;
        }
        if ("get".equals(type)) {
            handlePasskeyGet(reply, id, request.optJSONObject("publicKey"));
        }
    }

    private void handlePasskeyCreate(@NonNull JavaScriptReplyProxy reply, @NonNull String id,
                                     @Nullable JSONObject options) {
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

        JSONObject normalized = normalizeCreateOptionsForAndroid(options, rpHost);
        CancellationSignal cancellation = new CancellationSignal();
        passkeyCancellation = cancellation;
        passkeyRequestId = id;

        if (canUseBiometricPrompt()) {
            createWithAndroidKeystoreBiometric(cancellation, reply, id, normalized, rpHost);
            return;
        }

        try {
            CreatePublicKeyCredentialRequest createRequest = new CreatePublicKeyCredentialRequest(normalized.toString());
            CredentialManager.create(this).createCredentialAsync(this, createRequest, cancellation,
                    ContextCompat.getMainExecutor(this),
                    new CredentialManagerCallback<CreateCredentialResponse, CreateCredentialException>() {
                        @Override
                        public void onResult(@NonNull CreateCredentialResponse response) {
                            if (passkeyCancellation != cancellation) return;
                            if (response instanceof CreatePublicKeyCredentialResponse) {
                                String rawJson = ((CreatePublicKeyCredentialResponse) response).getRegistrationResponseJson();
                                try {
                                    JSONObject credentialJson = new JSONObject(rawJson);
                                    finishPasskeyRequest(cancellation, reply, id, credentialJson, null);
                                    return;
                                } catch (JSONException ignored) {
                                }
                            }
                            if (canUseBiometricPrompt()) {
                                createWithAndroidKeystoreBiometric(cancellation, reply, id, normalized, rpHost);
                            } else {
                                finishPasskeyRequest(cancellation, reply, id, null, "UnknownError");
                            }
                        }

                        @Override
                        public void onError(@NonNull CreateCredentialException error) {
                            if (passkeyCancellation != cancellation) return;
                            if (error instanceof CreateCredentialCancellationException) {
                                finishPasskeyRequest(cancellation, reply, id, null, "NotAllowedError");
                                return;
                            }
                            if (canUseBiometricPrompt()) {
                                createWithAndroidKeystoreBiometric(cancellation, reply, id, normalized, rpHost);
                                return;
                            }
                            finishPasskeyRequest(cancellation, reply, id, null, "NotSupportedError");
                        }
                    });
        } catch (RuntimeException ex) {
            if (passkeyCancellation != cancellation) return;
            if (canUseBiometricPrompt()) {
                createWithAndroidKeystoreBiometric(cancellation, reply, id, normalized, rpHost);
            } else {
                finishPasskeyRequest(cancellation, reply, id, null,
                        ex instanceof UnsupportedOperationException ? "NotSupportedError" : "UnknownError");
            }
        }
    }

    private void handlePasskeyGet(@NonNull JavaScriptReplyProxy reply, @NonNull String id,
                                  @Nullable JSONObject options) {
        String rpHost = APP_ORIGIN.getHost();
        if (options == null || rpHost == null || !rpHost.equalsIgnoreCase(options.optString("rpId"))
                || !"required".equals(options.optString("userVerification"))) {
            sendPasskeyReply(reply, id, null, "UnknownError");
            return;
        }
        if (passkeyCancellation != null) {
            sendPasskeyReply(reply, id, null, "AbortError");
            return;
        }

        CancellationSignal cancellation = new CancellationSignal();
        passkeyCancellation = cancellation;
        passkeyRequestId = id;

        JSONArray allowCredentials = options.optJSONArray("allowCredentials");
        boolean emptyAllowList = allowCredentials == null || allowCredentials.length() == 0;
        JSONObject matchedKeystore = findMatchingKeystoreEntry(rpHost, allowCredentials);
        if (matchedKeystore == null && emptyAllowList) {
            matchedKeystore = findLatestKeystoreEntry(rpHost);
        }
        if (matchedKeystore != null && canUseBiometricPrompt()) {
            getWithAndroidKeystoreBiometric(cancellation, reply, id, options, rpHost, matchedKeystore);
            return;
        }

        JSONObject localOptions = normalizeGetOptionsForLocalDevice(options);
        try {
            GetCredentialRequest credentialRequest = new GetCredentialRequest.Builder()
                    .addCredentialOption(new GetPublicKeyCredentialOption(localOptions.toString()))
                    .setPreferImmediatelyAvailableCredentials(true)
                    .build();
            CredentialManager.create(this).getCredentialAsync(this, credentialRequest, cancellation,
                    ContextCompat.getMainExecutor(this),
                    new CredentialManagerCallback<GetCredentialResponse, GetCredentialException>() {
                        @Override
                        public void onResult(@NonNull GetCredentialResponse response) {
                            if (passkeyCancellation != cancellation) return;
                            if (response.getCredential() instanceof PublicKeyCredential) {
                                PublicKeyCredential credential = (PublicKeyCredential) response.getCredential();
                                try {
                                    JSONObject assertion = new JSONObject(credential.getAuthenticationResponseJson());
                                    finishPasskeyRequest(cancellation, reply, id, assertion, null);
                                    return;
                                } catch (JSONException invalidResponse) {
                                    // Credential providers must return a WebAuthn assertion as JSON.
                                }
                            }
                            finishPasskeyRequest(cancellation, reply, id, null, "UnknownError");
                        }

                        @Override
                        public void onError(@NonNull GetCredentialException error) {
                            if (passkeyCancellation != cancellation) return;
                            if (error instanceof GetCredentialCancellationException) {
                                finishPasskeyRequest(cancellation, reply, id, null, "NotAllowedError");
                                return;
                            }
                            JSONObject fallbackEntry = emptyAllowList ? findLatestKeystoreEntry(rpHost) : null;
                            if (fallbackEntry != null && canUseBiometricPrompt()) {
                                getWithAndroidKeystoreBiometric(cancellation, reply, id, options, rpHost, fallbackEntry);
                                return;
                            }

                            String name = "UnknownError";
                            if (error instanceof NoCredentialException) {
                                name = "NotFoundError";
                            } else if (error instanceof GetCredentialUnsupportedException
                                    || error instanceof GetCredentialProviderConfigurationException) {
                                // When the database returned specific credential IDs for this account
                                // and this device has a working fingerprint sensor but neither local
                                // KeyStore nor Credential Manager holds a matching passkey, report
                                // NotFoundError so the user gets clear per-device registration guidance.
                                name = (!emptyAllowList && canUseBiometricPrompt())
                                        ? "NotFoundError"
                                        : "NotSupportedError";
                            }
                            finishPasskeyRequest(cancellation, reply, id, null, name);
                        }
                    });
        } catch (RuntimeException ex) {
            if (passkeyCancellation != cancellation) return;
            JSONObject fallbackEntry = emptyAllowList ? findLatestKeystoreEntry(rpHost) : null;
            if (fallbackEntry != null && canUseBiometricPrompt()) {
                getWithAndroidKeystoreBiometric(cancellation, reply, id, options, rpHost, fallbackEntry);
            } else if (!emptyAllowList && canUseBiometricPrompt()) {
                finishPasskeyRequest(cancellation, reply, id, null, "NotFoundError");
            } else {
                finishPasskeyRequest(cancellation, reply, id, null,
                        ex instanceof UnsupportedOperationException ? "NotSupportedError" : "UnknownError");
            }
        }
    }

    private JSONObject normalizeGetOptionsForLocalDevice(JSONObject source) {
        try {
            JSONObject copy = new JSONObject(source.toString());
            copy.put("hints", new JSONArray().put("client-device"));
            JSONArray allow = copy.optJSONArray("allowCredentials");
            if (allow != null) {
                JSONArray internalOnly = new JSONArray();
                for (int i = 0; i < allow.length(); i++) {
                    JSONObject item = allow.optJSONObject(i);
                    if (item == null) continue;
                    JSONObject normalizedItem = new JSONObject(item.toString());
                    normalizedItem.put("transports", new JSONArray().put("internal"));
                    internalOnly.put(normalizedItem);
                }
                copy.put("allowCredentials", internalOnly);
            }
            return copy;
        } catch (JSONException ignored) {
            return source;
        }
    }

    private JSONObject normalizeCreateOptionsForAndroid(JSONObject source, String rpHost) {
        try {
            JSONObject copy = new JSONObject(source.toString());
            JSONObject rp = copy.optJSONObject("rp");
            if (rp == null) rp = new JSONObject();
            rp.put("id", rpHost);
            if (!rp.has("name")) rp.put("name", "School Attendance");
            copy.put("rp", rp);

            JSONObject selection = copy.optJSONObject("authenticatorSelection");
            if (selection == null) selection = new JSONObject();
            selection.put("authenticatorAttachment", "platform");
            selection.put("userVerification", "required");
            if (!selection.has("residentKey")) selection.put("residentKey", "required");
            copy.put("authenticatorSelection", selection);

            if (!copy.has("pubKeyCredParams")) {
                JSONArray params = new JSONArray();
                params.put(new JSONObject().put("type", "public-key").put("alg", -7));
                params.put(new JSONObject().put("type", "public-key").put("alg", -257));
                copy.put("pubKeyCredParams", params);
            }
            if (!copy.has("attestation")) copy.put("attestation", "none");
            if (!copy.has("excludeCredentials")) copy.put("excludeCredentials", new JSONArray());
            return copy;
        } catch (JSONException ignored) {
            return source;
        }
    }

    private boolean canUseStrongBiometricPrompt() {
        try {
            return BiometricManager.from(this)
                    .canAuthenticate(BiometricManager.Authenticators.BIOMETRIC_STRONG) == BiometricManager.BIOMETRIC_SUCCESS;
        } catch (Exception ignored) {
            return false;
        }
    }

    /**
     * True when the device can show a fingerprint prompt at all. Many phones rate their
     * fingerprint sensor as "weak" (Class 2) and canUseStrongBiometricPrompt() is false for
     * them, which previously made the app skip the fingerprint prompt entirely.
     */
    private boolean canUseBiometricPrompt() {
        try {
            BiometricManager manager = BiometricManager.from(this);
            int strong = manager.canAuthenticate(BiometricManager.Authenticators.BIOMETRIC_STRONG);
            int weak = manager.canAuthenticate(BiometricManager.Authenticators.BIOMETRIC_WEAK);
            if (strong == BiometricManager.BIOMETRIC_SUCCESS || weak == BiometricManager.BIOMETRIC_SUCCESS) {
                return true;
            }
            // Only refuse when we know there is no usable fingerprint. Odd/unknown statuses
            // (e.g. STATUS_UNKNOWN on Android 9-10, UNSUPPORTED, security update pending)
            // are let through so BiometricPrompt itself decides and reports a real error.
            return !isDefinitelyNoBiometric(strong) || !isDefinitelyNoBiometric(weak);
        } catch (Exception ignored) {
            return false;
        }
    }

    private static boolean isDefinitelyNoBiometric(int status) {
        return status == BiometricManager.BIOMETRIC_ERROR_NO_HARDWARE
                || status == BiometricManager.BIOMETRIC_ERROR_NONE_ENROLLED
                || status == BiometricManager.BIOMETRIC_ERROR_HW_UNAVAILABLE;
    }
    private void createWithAndroidKeystoreBiometric(@NonNull CancellationSignal cancellation,
                                                     @NonNull JavaScriptReplyProxy reply,
                                                     @NonNull String id,
                                                     @NonNull JSONObject options,
                                                     @NonNull String rpId) {
        runOnUiThread(() -> {
            if (passkeyCancellation != cancellation || cancellation.isCanceled()) return;
            String alias = null;
            try {
                byte[] credIdBytes = new byte[32];
                new SecureRandom().nextBytes(credIdBytes);
                String credIdB64 = base64UrlEncode(credIdBytes);
                alias = KEYSTORE_ALIAS_PREFIX + credIdB64;

                // Strong sensors bind the key to the fingerprint (crypto-backed). Weak (Class 2)
                // sensors cannot unlock crypto-bound keys, so the key is gated by an app-level
                // BiometricPrompt instead.
                final boolean strongKey = canUseStrongBiometricPrompt();
                KeyGenParameterSpec.Builder specBuilder = new KeyGenParameterSpec.Builder(
                        alias, KeyProperties.PURPOSE_SIGN)
                        .setAlgorithmParameterSpec(new ECGenParameterSpec("secp256r1"))
                        .setDigests(KeyProperties.DIGEST_SHA256);
                if (strongKey) {
                    specBuilder.setUserAuthenticationRequired(true)
                            .setInvalidatedByBiometricEnrollment(true);
                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                        specBuilder.setUserAuthenticationParameters(0, KeyProperties.AUTH_BIOMETRIC_STRONG);
                    } else {
                        @SuppressWarnings("deprecation")
                        KeyGenParameterSpec.Builder ignored = specBuilder.setUserAuthenticationValidityDurationSeconds(-1);
                    }
                } else {
                    specBuilder.setUserAuthenticationRequired(false);
                }

                KeyPairGenerator kpg = KeyPairGenerator.getInstance(KeyProperties.KEY_ALGORITHM_EC, "AndroidKeyStore");
                kpg.initialize(specBuilder.build());
                KeyPair keyPair = kpg.generateKeyPair();

                ECPublicKey ecPub = (ECPublicKey) keyPair.getPublic();
                ECPoint point = ecPub.getW();
                byte[] xBytes = toFixed32UnsignedBytes(point.getAffineX());
                byte[] yBytes = toFixed32UnsignedBytes(point.getAffineY());

                Signature signature = Signature.getInstance("SHA256withECDSA");
                signature.initSign(keyPair.getPrivate());

                String challenge = options.optString("challenge", "");
                JSONObject userObj = options.optJSONObject("user");
                String userHandle = userObj != null ? userObj.optString("id", "") : "";
                String finalAlias = alias;

                Executor executor = ContextCompat.getMainExecutor(this);
                BiometricPrompt prompt = new BiometricPrompt(this, executor, new BiometricPrompt.AuthenticationCallback() {
                    @Override
                    public void onAuthenticationSucceeded(@NonNull BiometricPrompt.AuthenticationResult result) {
                        activeBiometricPrompt = null;
                        if (passkeyCancellation != cancellation) {
                            deleteKeystoreAlias(finalAlias);
                            return;
                        }
                        try {
                            byte[] coseKey = buildCoseEc2PublicKey(xBytes, yBytes);
                            byte[] authData = buildAttestedAuthData(rpId, credIdBytes, coseKey);
                            byte[] attestationObject = buildAttestationObject(authData);
                            byte[] clientDataBytes = buildClientDataJson("webauthn.create", challenge);

                            saveKeystoreEntry(credIdB64, finalAlias, rpId, userHandle, 1, strongKey);

                            JSONArray transports = new JSONArray().put("internal");
                            JSONObject responseObj = new JSONObject()
                                    .put("clientDataJSON", base64UrlEncode(clientDataBytes))
                                    .put("attestationObject", base64UrlEncode(attestationObject))
                                    .put("transports", transports);
                            JSONObject credentialPayload = new JSONObject()
                                    .put("id", credIdB64)
                                    .put("rawId", credIdB64)
                                    .put("type", "public-key")
                                    .put("response", responseObj);

                            finishPasskeyRequest(cancellation, reply, id, credentialPayload, null);
                        } catch (Exception ex) {
                            deleteKeystoreAlias(finalAlias);
                            finishPasskeyRequest(cancellation, reply, id, null, "UnknownError");
                        }
                    }

                    @Override
                    public void onAuthenticationError(int errorCode, @NonNull CharSequence errString) {
                        activeBiometricPrompt = null;
                        deleteKeystoreAlias(finalAlias);
                        boolean cancelled = errorCode == BiometricPrompt.ERROR_USER_CANCELED
                                || errorCode == BiometricPrompt.ERROR_NEGATIVE_BUTTON
                                || errorCode == BiometricPrompt.ERROR_CANCELED;
                        finishPasskeyRequest(cancellation, reply, id, null, cancelled ? "NotAllowedError" : "UnknownError");
                    }

                    @Override
                    public void onAuthenticationFailed() {
                        // BiometricPrompt continues waiting for a valid fingerprint scan.
                    }
                });

                activeBiometricPrompt = prompt;
                BiometricPrompt.PromptInfo promptInfo = new BiometricPrompt.PromptInfo.Builder()
                        .setTitle("Enable Fingerprint Sign-In")
                        .setSubtitle("Touch the fingerprint sensor to register this device")
                        .setAllowedAuthenticators(strongKey
                                ? BiometricManager.Authenticators.BIOMETRIC_STRONG
                                : BiometricManager.Authenticators.BIOMETRIC_WEAK)
                        .setNegativeButtonText("Cancel")
                        .build();
                if (strongKey) {
                    prompt.authenticate(promptInfo, new BiometricPrompt.CryptoObject(signature));
                } else {
                    prompt.authenticate(promptInfo);
                }
            } catch (Exception ex) {
                activeBiometricPrompt = null;
                if (alias != null) deleteKeystoreAlias(alias);
                finishPasskeyRequest(cancellation, reply, id, null, "NotSupportedError");
            }
        });
    }

    private void getWithAndroidKeystoreBiometric(@NonNull CancellationSignal cancellation,
                                                  @NonNull JavaScriptReplyProxy reply,
                                                  @NonNull String id,
                                                  @NonNull JSONObject options,
                                                  @NonNull String rpId,
                                                  @NonNull JSONObject entry) {
        runOnUiThread(() -> {
            if (passkeyCancellation != cancellation || cancellation.isCanceled()) return;
            String credIdB64 = entry.optString("credentialId", "");
            String alias = entry.optString("alias", "");
            String userHandle = entry.optString("userHandle", "");
            final boolean strongEntry = entry.optBoolean("strong", true);
            long nextSignCount = Math.max(1L, entry.optLong("signCount", 1L)) + 1L;
            String challenge = options.optString("challenge", "");

            try {
                KeyStore keyStore = KeyStore.getInstance("AndroidKeyStore");
                keyStore.load(null);
                PrivateKey privateKey = (PrivateKey) keyStore.getKey(alias, null);
                if (privateKey == null) {
                    removeKeystoreEntry(credIdB64);
                    finishPasskeyRequest(cancellation, reply, id, null, "NotFoundError");
                    return;
                }

                byte[] clientDataBytes = buildClientDataJson("webauthn.get", challenge);
                byte[] authenticatorData = buildAssertionAuthData(rpId, nextSignCount);
                byte[] clientDataHash = MessageDigest.getInstance("SHA-256").digest(clientDataBytes);
                ByteArrayOutputStream signedOut = new ByteArrayOutputStream(authenticatorData.length + clientDataHash.length);
                signedOut.write(authenticatorData);
                signedOut.write(clientDataHash);
                byte[] signedData = signedOut.toByteArray();

                Signature signature = Signature.getInstance("SHA256withECDSA");
                try {
                    signature.initSign(privateKey);
                } catch (KeyPermanentlyInvalidatedException invalidated) {
                    deleteKeystoreAlias(alias);
                    removeKeystoreEntry(credIdB64);
                    finishPasskeyRequest(cancellation, reply, id, null, "NotFoundError");
                    return;
                }

                Executor executor = ContextCompat.getMainExecutor(this);
                BiometricPrompt prompt = new BiometricPrompt(this, executor, new BiometricPrompt.AuthenticationCallback() {
                    @Override
                    public void onAuthenticationSucceeded(@NonNull BiometricPrompt.AuthenticationResult result) {
                        activeBiometricPrompt = null;
                        if (passkeyCancellation != cancellation) return;
                        try {
                            BiometricPrompt.CryptoObject crypto = result.getCryptoObject();
                            Signature authedSig = crypto != null ? crypto.getSignature() : (strongEntry ? null : signature);
                            if (authedSig == null) {
                                finishPasskeyRequest(cancellation, reply, id, null, "UnknownError");
                                return;
                            }
                            authedSig.update(signedData);
                            byte[] sigBytes = authedSig.sign();

                            saveKeystoreEntry(credIdB64, alias, rpId, userHandle, nextSignCount);

                            JSONObject responseObj = new JSONObject()
                                    .put("clientDataJSON", base64UrlEncode(clientDataBytes))
                                    .put("authenticatorData", base64UrlEncode(authenticatorData))
                                    .put("signature", base64UrlEncode(sigBytes));
                            if (!userHandle.isEmpty()) {
                                responseObj.put("userHandle", userHandle);
                            }
                            JSONObject assertion = new JSONObject()
                                    .put("id", credIdB64)
                                    .put("rawId", credIdB64)
                                    .put("type", "public-key")
                                    .put("response", responseObj);

                            finishPasskeyRequest(cancellation, reply, id, assertion, null);
                        } catch (Exception ex) {
                            finishPasskeyRequest(cancellation, reply, id, null, "UnknownError");
                        }
                    }

                    @Override
                    public void onAuthenticationError(int errorCode, @NonNull CharSequence errString) {
                        activeBiometricPrompt = null;
                        boolean cancelled = errorCode == BiometricPrompt.ERROR_USER_CANCELED
                                || errorCode == BiometricPrompt.ERROR_NEGATIVE_BUTTON
                                || errorCode == BiometricPrompt.ERROR_CANCELED;
                        finishPasskeyRequest(cancellation, reply, id, null, cancelled ? "NotAllowedError" : "UnknownError");
                    }

                    @Override
                    public void onAuthenticationFailed() {
                        // BiometricPrompt continues listening for a matching fingerprint.
                    }
                });

                activeBiometricPrompt = prompt;
                BiometricPrompt.PromptInfo promptInfo = new BiometricPrompt.PromptInfo.Builder()
                        .setTitle("Verify Your Fingerprint")
                        .setSubtitle("Touch the fingerprint sensor to sign in")
                        .setAllowedAuthenticators(strongEntry
                                ? BiometricManager.Authenticators.BIOMETRIC_STRONG
                                : BiometricManager.Authenticators.BIOMETRIC_WEAK)
                        .setNegativeButtonText("Cancel")
                        .build();
                if (strongEntry) {
                    prompt.authenticate(promptInfo, new BiometricPrompt.CryptoObject(signature));
                } else {
                    prompt.authenticate(promptInfo);
                }
            } catch (Exception ex) {
                activeBiometricPrompt = null;
                finishPasskeyRequest(cancellation, reply, id, null, "UnknownError");
            }
        });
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

    private void saveKeystoreEntry(String credIdB64, String alias, String rpId, String userHandle, long signCount) {
        JSONObject existing = readKeystoreEntries().optJSONObject(credIdB64);
        saveKeystoreEntry(credIdB64, alias, rpId, userHandle, signCount,
                existing == null || existing.optBoolean("strong", true));
    }

    private void saveKeystoreEntry(String credIdB64, String alias, String rpId, String userHandle,
                                   long signCount, boolean strong) {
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
                    .put("strong", strong)
                    .put("createdAt", createdAt);
            entries.put(credIdB64, entry);
            writeKeystoreEntries(entries);
        } catch (JSONException ignored) {
        }
    }

    private void removeKeystoreEntry(String credIdB64) {
        JSONObject entries = readKeystoreEntries();
        entries.remove(credIdB64);
        writeKeystoreEntries(entries);
    }

    private boolean keystoreAliasExists(String alias) {
        try {
            KeyStore ks = KeyStore.getInstance("AndroidKeyStore");
            ks.load(null);
            return ks.containsAlias(alias);
        } catch (Exception ignored) {
            return false;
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

    @Nullable
    private JSONObject findMatchingKeystoreEntry(String rpId, @Nullable JSONArray allowCredentials) {
        if (allowCredentials == null || allowCredentials.length() == 0) return null;
        JSONObject entries = readKeystoreEntries();
        boolean dirty = false;
        JSONObject match = null;

        for (int i = 0; i < allowCredentials.length(); i++) {
            JSONObject descriptor = allowCredentials.optJSONObject(i);
            if (descriptor == null) continue;
            String normalizedId = normalizeBase64Url(descriptor.optString("id", ""));
            if (normalizedId.isEmpty()) continue;
            JSONObject entry = entries.optJSONObject(normalizedId);
            if (entry == null) continue;
            if (!rpId.equalsIgnoreCase(entry.optString("rpId", ""))) continue;
            if (!keystoreAliasExists(entry.optString("alias", ""))) {
                entries.remove(normalizedId);
                dirty = true;
                continue;
            }
            match = entry;
            break;
        }
        if (dirty) writeKeystoreEntries(entries);
        return match;
    }

    @Nullable
    private JSONObject findLatestKeystoreEntry(String rpId) {
        JSONObject entries = readKeystoreEntries();
        Iterator<String> keys = entries.keys();
        JSONObject best = null;
        long bestCreated = -1L;
        List<String> stale = new ArrayList<>();

        while (keys.hasNext()) {
            String key = keys.next();
            JSONObject entry = entries.optJSONObject(key);
            if (entry == null || !rpId.equalsIgnoreCase(entry.optString("rpId", ""))) continue;
            if (!keystoreAliasExists(entry.optString("alias", ""))) {
                stale.add(key);
                continue;
            }
            long createdAt = entry.optLong("createdAt", 0L);
            if (createdAt >= bestCreated) {
                bestCreated = createdAt;
                best = entry;
            }
        }
        if (!stale.isEmpty()) {
            for (String s : stale) entries.remove(s);
            writeKeystoreEntries(entries);
        }
        return best;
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
        if (passkeyCancellation != cancellation) return;
        passkeyCancellation = null;
        passkeyRequestId = null;
        activeBiometricPrompt = null;
        if (isAttendanceOriginUrl(webView.getUrl())) {
            sendPasskeyReply(reply, id, assertion, error);
        }
    }

    private void cancelPasskeyRequest() {
        CancellationSignal cancellation = passkeyCancellation;
        BiometricPrompt prompt = activeBiometricPrompt;
        passkeyCancellation = null;
        passkeyRequestId = null;
        activeBiometricPrompt = null;
        if (prompt != null) {
            try {
                prompt.cancelAuthentication();
            } catch (Exception ignored) {
            }
        }
        if (cancellation != null) cancellation.cancel();
    }

    // ── IN-APP APK UPDATER ────────────────────────────────────────────────────

    private long getInstalledVersionCode() {
        try {
            PackageInfo info = getPackageManager().getPackageInfo(getPackageName(), 0);
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                return info.getLongVersionCode();
            }
            @SuppressWarnings("deprecation")
            long legacy = info.versionCode;
            return legacy;
        } catch (Exception ignored) {
            return 20930L;
        }
    }

    private void cleanupCachedApkUpdates() {
        try {
            File dir = new File(getCacheDir(), "updates");
            if (!dir.exists()) return;
            File[] files = dir.listFiles();
            if (files == null) return;
            for (File f : files) {
                //noinspection ResultOfMethodCallIgnored
                f.delete();
            }
        } catch (Exception ignored) {
        }
    }

    private void checkForApkUpdate(boolean userInitiated) {
        if (apkUpdateCheckInFlight || apkDownloadInFlight) return;
        apkUpdateCheckInFlight = true;

        new Thread(() -> {
            HttpURLConnection conn = null;
            try {
                URL url = new URL(APP_URL + "/pwa/version?_apk_check=" + System.currentTimeMillis());
                conn = (HttpURLConnection) url.openConnection();
                conn.setConnectTimeout(8000);
                conn.setReadTimeout(8000);
                conn.setRequestProperty("Accept", "application/json");
                if (TUNNEL_BUILD) conn.setRequestProperty("ngrok-skip-browser-warning", "1");
                conn.setUseCaches(false);

                if (conn.getResponseCode() != HttpURLConnection.HTTP_OK) return;

                StringBuilder sb = new StringBuilder();
                try (BufferedReader reader = new BufferedReader(
                        new InputStreamReader(conn.getInputStream(), StandardCharsets.UTF_8))) {
                    String line;
                    while ((line = reader.readLine()) != null) {
                        sb.append(line);
                    }
                }

                JSONObject json = new JSONObject(sb.toString());
                long remoteCode = json.optLong("apk_version_code", -1L);
                String remoteName = json.optString("apk_version_name", "");
                String downloadUrl = json.optString("apk_download_url", "");
                if (downloadUrl.isEmpty()) {
                    downloadUrl = APP_URL + "/download/apk";
                }

                long installedCode = getInstalledVersionCode();
                if (remoteCode <= installedCode) {
                    cleanupCachedApkUpdates();
                    if (userInitiated) {
                        runOnUiThread(() -> {
                            if (!isFinishing() && !isDestroyed()) {
                                Toast.makeText(MainActivity.this, "Smart Attendance is up to date.", Toast.LENGTH_SHORT).show();
                            }
                        });
                    }
                    return;
                }

                if (!isAttendanceUrl(Uri.parse(downloadUrl))) return;
                if (!userInitiated && dismissedApkVersionCode == remoteCode) return;

                final String finalDownloadUrl = downloadUrl;
                final String versionLabel = remoteName.isEmpty() ? ("build " + remoteCode) : ("v" + remoteName);
                runOnUiThread(() -> promptApkUpdate(finalDownloadUrl, remoteCode, versionLabel));
            } catch (Exception ignored) {
                if (userInitiated) {
                    runOnUiThread(() -> {
                        if (!isFinishing() && !isDestroyed()) {
                            Toast.makeText(MainActivity.this, "Couldn't check for updates right now.", Toast.LENGTH_SHORT).show();
                        }
                    });
                }
            } finally {
                if (conn != null) conn.disconnect();
                apkUpdateCheckInFlight = false;
            }
        }, "apk-update-check").start();
    }

    private void promptApkUpdate(@NonNull String downloadUrl, long remoteVersionCode, @NonNull String versionLabel) {
        if (isFinishing() || isDestroyed() || apkDownloadInFlight) return;
        if (activeUpdateDialog != null && activeUpdateDialog.isShowing()) return;

        activeUpdateDialog = new AlertDialog.Builder(this)
                .setTitle("App Update Available")
                .setMessage("Smart Attendance " + versionLabel + " is ready. Update in-place now — your saved login and fingerprint will be kept.")
                .setCancelable(true)
                .setPositiveButton("Update now", (dialog, which) -> startInAppApkUpdate(downloadUrl))
                .setNegativeButton("Later", (dialog, which) -> dismissedApkVersionCode = remoteVersionCode)
                .show();
    }

    private void startInAppApkUpdate(@NonNull String downloadUrl) {
        if (apkDownloadInFlight || isFinishing() || isDestroyed()) return;
        apkDownloadInFlight = true;

        int pad = Math.round(20 * getResources().getDisplayMetrics().density);
        LinearLayout container = new LinearLayout(this);
        container.setOrientation(LinearLayout.VERTICAL);
        container.setPadding(pad, pad, pad, pad / 2);

        TextView statusText = new TextView(this);
        statusText.setText("Downloading update…");
        container.addView(statusText);

        ProgressBar bar = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        bar.setIndeterminate(true);
        bar.setMax(100);
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT);
        lp.topMargin = pad / 2;
        container.addView(bar, lp);

        if (activeUpdateDialog != null && activeUpdateDialog.isShowing()) {
            activeUpdateDialog.dismiss();
        }
        AlertDialog progressDialog = new AlertDialog.Builder(this)
                .setTitle("Updating Smart Attendance")
                .setView(container)
                .setCancelable(false)
                .show();
        activeUpdateDialog = progressDialog;

        new Thread(() -> {
            HttpURLConnection conn = null;
            File tmpFile = null;
            try {
                File updatesDir = new File(getCacheDir(), "updates");
                if (!updatesDir.exists() && !updatesDir.mkdirs()) {
                    throw new IllegalStateException("Unable to create update cache directory");
                }
                tmpFile = new File(updatesDir, "SmartAttendance-update.apk.tmp");
                File finalFile = new File(updatesDir, "SmartAttendance-update.apk");
                if (tmpFile.exists()) //noinspection ResultOfMethodCallIgnored
                    tmpFile.delete();

                URL url = new URL(downloadUrl);
                conn = (HttpURLConnection) url.openConnection();
                if (TUNNEL_BUILD) conn.setRequestProperty("ngrok-skip-browser-warning", "1");
                conn.setInstanceFollowRedirects(true);
                conn.setConnectTimeout(15000);
                conn.setReadTimeout(60000);
                conn.connect();

                if (conn.getResponseCode() != HttpURLConnection.HTTP_OK) {
                    throw new IllegalStateException("HTTP " + conn.getResponseCode());
                }

                long totalBytes = conn.getContentLengthLong();
                byte[] buffer = new byte[16384];
                long downloaded = 0L;
                int lastPct = -1;

                try (InputStream in = new BufferedInputStream(conn.getInputStream());
                     FileOutputStream out = new FileOutputStream(tmpFile)) {
                    int read;
                    while ((read = in.read(buffer)) != -1) {
                        out.write(buffer, 0, read);
                        downloaded += read;
                        if (totalBytes > 0) {
                            int pct = (int) Math.min(100L, (downloaded * 100L) / totalBytes);
                            if (pct != lastPct) {
                                lastPct = pct;
                                final int displayPct = pct;
                                runOnUiThread(() -> {
                                    bar.setIndeterminate(false);
                                    bar.setProgress(displayPct);
                                    statusText.setText("Downloading update… " + displayPct + "%");
                                });
                            }
                        }
                    }
                    out.flush();
                }

                if (downloaded <= 0) {
                    throw new IllegalStateException("Empty APK download");
                }
                if (finalFile.exists()) //noinspection ResultOfMethodCallIgnored
                    finalFile.delete();
                if (!tmpFile.renameTo(finalFile)) {
                    throw new IllegalStateException("Could not finalize update file");
                }

                final File readyApk = finalFile;
                runOnUiThread(() -> {
                    if (progressDialog.isShowing()) progressDialog.dismiss();
                    if (activeUpdateDialog == progressDialog) activeUpdateDialog = null;
                    installDownloadedApk(readyApk);
                });
            } catch (Exception ex) {
                if (tmpFile != null && tmpFile.exists()) //noinspection ResultOfMethodCallIgnored
                    tmpFile.delete();
                runOnUiThread(() -> {
                    if (progressDialog.isShowing()) progressDialog.dismiss();
                    if (activeUpdateDialog == progressDialog) activeUpdateDialog = null;
                    if (!isFinishing() && !isDestroyed()) {
                        Toast.makeText(MainActivity.this, "Update download failed. Please try again later.", Toast.LENGTH_LONG).show();
                    }
                });
            } finally {
                if (conn != null) conn.disconnect();
                apkDownloadInFlight = false;
            }
        }, "apk-update-download").start();
    }

    private void installDownloadedApk(@NonNull File apkFile) {
        if (isFinishing() || isDestroyed() || !apkFile.exists()) return;

        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O && !getPackageManager().canRequestPackageInstalls()) {
            pendingUpdateApkFile = apkFile;
            activeUpdateDialog = new AlertDialog.Builder(this)
                    .setTitle("Allow App Updates")
                    .setMessage("To install updates directly inside Smart Attendance, allow \"Install unknown apps\" for Smart Attendance on the next screen.")
                    .setPositiveButton("Open settings", (dialog, which) -> {
                        Intent intent = new Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                                Uri.parse("package:" + getPackageName()));
                        @SuppressWarnings("deprecation")
                        int reqCode = INSTALL_UNKNOWN_APPS_REQUEST_CODE;
                        startActivityForResult(intent, reqCode);
                    })
                    .setNegativeButton("Cancel", (dialog, which) -> pendingUpdateApkFile = null)
                    .show();
            return;
        }

        launchApkInstallerIntent(apkFile);
    }

    private void launchApkInstallerIntent(@NonNull File apkFile) {
        try {
            Uri contentUri = FileProvider.getUriForFile(
                    this, getPackageName() + ".fileprovider", apkFile);
            Intent installIntent = new Intent(Intent.ACTION_VIEW);
            installIntent.setDataAndType(contentUri, "application/vnd.android.package-archive");
            installIntent.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
            installIntent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
            startActivity(installIntent);
        } catch (Exception ex) {
            Toast.makeText(this, "Could not open installer. Please try again.", Toast.LENGTH_LONG).show();
        }
    }

    private static void sendPasskeyReply(JavaScriptReplyProxy reply, String id,
                                         @Nullable JSONObject assertion, @Nullable String error) {
        try {
            JSONObject response = new JSONObject().put("id", id);
            if (assertion != null) {
                response.put("assertion", assertion);
                response.put("credential", assertion);
            } else {
                response.put("error", error);
            }
            reply.postMessage(response.toString());
        } catch (JSONException ignored) {
            // Reply values are strings and the JSON returned by Credential Manager.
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
                if (identifier != null && !identifier.trim().isEmpty()) {
                    android.content.SharedPreferences prefs = mContext.getSharedPreferences("app_device_binding", android.content.Context.MODE_PRIVATE);
                    prefs.edit().putString("last_user_identifier", identifier.trim()).apply();
                }
            } catch (Exception e) {}
        }

        @android.webkit.JavascriptInterface
        public boolean isBiometricAvailable() {
            try {
                BiometricManager bm = BiometricManager.from(MainActivity.this);
                return canUseBiometricPrompt();
            } catch (Exception e) {
                return false;
            }
        }

        @android.webkit.JavascriptInterface
        public boolean isStrongBiometricAvailable() {
            return canUseStrongBiometricPrompt();
        }

        @android.webkit.JavascriptInterface
        public boolean hasLocalPasskey() {
            String host = APP_ORIGIN.getHost();
            return host != null && findLatestKeystoreEntry(host) != null;
        }

        /**
         * True when this phone holds a fingerprint passkey that the server will accept for the
         * given allowCredentials list (JSON array of {"id": "..."}). An empty list means the
         * server accepts any discoverable passkey, so any local passkey matches.
         */
        @android.webkit.JavascriptInterface
        public boolean matchesLocalPasskey(String allowCredentialsJson) {
            String host = APP_ORIGIN.getHost();
            if (host == null) return false;
            try {
                JSONArray allow = (allowCredentialsJson == null || allowCredentialsJson.isEmpty())
                        ? new JSONArray() : new JSONArray(allowCredentialsJson);
                if (allow.length() == 0) return findLatestKeystoreEntry(host) != null;
                return findMatchingKeystoreEntry(host, allow) != null;
            } catch (JSONException ex) {
                return false;
            }
        }

        @android.webkit.JavascriptInterface
        public int getAppVersionCode() {
            return (int) getInstalledVersionCode();
        }

        @android.webkit.JavascriptInterface
        public void checkForAppUpdate() {
            checkForApkUpdate(true);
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
