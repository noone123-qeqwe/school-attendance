using System;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Text.Json;
using System.Threading.Tasks;
using System.Windows.Forms;
using Microsoft.Web.WebView2.Core;
using Microsoft.Web.WebView2.WinForms;

namespace SmartAttendance;

public partial class Form1 : Form
{
    private const string AppUrl = "https://school-attendance-j2h9.onrender.com";
    private WebView2? webView;
    private Panel? splashPanel;
    private Label? statusLabel;
    private ProgressBar? splashProgress;
    private DesktopUpdateManager? updateManager;
    private System.Threading.Timer? periodicUpdateTimer;
    private bool isFullscreen = false;
    private bool applyingUpdateOnRestart = false;
    private FormWindowState previousWindowState = FormWindowState.Normal;
    private FormBorderStyle previousBorderStyle = FormBorderStyle.Sizable;

    public Form1()
    {
        InitializeComponent();
        ConfigureFormAppearance();
        BuildSplashUI();

        updateManager = new DesktopUpdateManager(AppUrl);
        updateManager.StateChanged += OnDesktopUpdateStateChanged;

        this.Shown += async (s, e) => await InitializeWebViewAsync();
        this.FormClosing += Form1_FormClosing;
        this.FormClosed += (s, e) =>
        {
            periodicUpdateTimer?.Dispose();
            updateManager?.Dispose();
        };
    }

    private void ConfigureFormAppearance()
    {
        this.Text = "Smart Attendance";
        this.BackColor = Color.FromArgb(17, 10, 10);
        this.ForeColor = Color.FromArgb(243, 231, 205);
        this.KeyPreview = true;
        this.KeyDown += Form1_KeyDown;

        string iconPath = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "app.ico");
        if (File.Exists(iconPath))
        {
            try
            {
                this.Icon = new Icon(iconPath);
            }
            catch { }
        }
    }

    private void BuildSplashUI()
    {
        splashPanel = new Panel
        {
            Dock = DockStyle.Fill,
            BackColor = Color.FromArgb(17, 10, 10)
        };

        var container = new Panel
        {
            Width = 360,
            Height = 220,
            BackColor = Color.Transparent
        };
        container.Location = new Point(
            (this.ClientSize.Width - container.Width) / 2,
            (this.ClientSize.Height - container.Height) / 2
        );
        container.Anchor = AnchorStyles.None;

        var titleLabel = new Label
        {
            Text = "Smart Classroom Attendance",
            ForeColor = Color.FromArgb(243, 231, 205),
            Font = new Font("Segoe UI", 16F, FontStyle.Bold),
            TextAlign = ContentAlignment.MiddleCenter,
            Dock = DockStyle.Top,
            Height = 40
        };

        var subtitleLabel = new Label
        {
            Text = "Real-time School Attendance, QR & Biometrics",
            ForeColor = Color.FromArgb(179, 155, 130),
            Font = new Font("Segoe UI", 9.5F, FontStyle.Regular),
            TextAlign = ContentAlignment.MiddleCenter,
            Dock = DockStyle.Top,
            Height = 30
        };

        splashProgress = new ProgressBar
        {
            Style = ProgressBarStyle.Marquee,
            MarqueeAnimationSpeed = 30,
            Dock = DockStyle.Top,
            Height = 4
        };

        statusLabel = new Label
        {
            Text = "Launching application...",
            ForeColor = Color.FromArgb(207, 164, 111),
            Font = new Font("Segoe UI", 9F, FontStyle.Regular),
            TextAlign = ContentAlignment.MiddleCenter,
            Dock = DockStyle.Top,
            Height = 35
        };

        container.Controls.Add(statusLabel);
        container.Controls.Add(splashProgress);
        container.Controls.Add(subtitleLabel);
        container.Controls.Add(titleLabel);

        splashPanel.Controls.Add(container);
        this.Controls.Add(splashPanel);

        this.Resize += (s, e) =>
        {
            if (splashPanel != null && container != null)
            {
                container.Location = new Point(
                    Math.Max(0, (splashPanel.ClientSize.Width - container.Width) / 2),
                    Math.Max(0, (splashPanel.ClientSize.Height - container.Height) / 2)
                );
            }
        };
    }

    private async Task InitializeWebViewAsync()
    {
        try
        {
            if (statusLabel != null) statusLabel.Text = "Initializing application engine...";

            string userDataFolder = Path.Combine(
                Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
                "SmartAttendance",
                "DesktopCache"
            );
            Directory.CreateDirectory(userDataFolder);

            var env = await CoreWebView2Environment.CreateAsync(null, userDataFolder);

            webView = new WebView2
            {
                Dock = DockStyle.Fill,
                Visible = false
            };
            this.Controls.Add(webView);
            this.Controls.SetChildIndex(webView, 0);

            await webView.EnsureCoreWebView2Async(env);

            await ConfigureCoreWebView2Async();

            if (statusLabel != null) statusLabel.Text = "Connecting to Smart Attendance...";
            webView.Source = new Uri(AppUrl);

            _ = Task.Run(async () =>
            {
                await Task.Delay(5000);
                if (updateManager != null && !IsDisposed)
                {
                    await updateManager.CheckForUpdateAsync(false);
                }
            });
            periodicUpdateTimer = new System.Threading.Timer(_ =>
            {
                if (updateManager != null && !IsDisposed)
                {
                    _ = updateManager.CheckForUpdateAsync(false);
                }
            }, null, TimeSpan.FromHours(6), TimeSpan.FromHours(6));
        }
        catch (Exception ex)
        {
            if (statusLabel != null)
            {
                statusLabel.Text = "Initialization error: " + ex.Message;
                statusLabel.ForeColor = Color.Red;
            }
        }
    }

    private async Task ConfigureCoreWebView2Async()
    {
        if (webView == null || webView.CoreWebView2 == null) return;

        var settings = webView.CoreWebView2.Settings;
        settings.IsScriptEnabled = true;
        settings.AreDefaultScriptDialogsEnabled = true;
        settings.IsWebMessageEnabled = true;
        settings.AreDevToolsEnabled = false;
        settings.IsStatusBarEnabled = false;
        settings.AreDefaultContextMenusEnabled = true;
        settings.IsZoomControlEnabled = false;

        // Customize User Agent to denote official Windows native desktop application
        string defaultUa = settings.UserAgent;
        settings.UserAgent = defaultUa + $" SmartAttendanceApp/{DesktopUpdateManager.GetInstalledVersion()} (Windows Native Desktop)";

        // Inject lightweight update bridge strictly on the official app origin
        await webView.CoreWebView2.AddScriptToExecuteOnDocumentCreatedAsync(BuildDesktopBridgeScript());
        webView.CoreWebView2.WebMessageReceived += CoreWebView2_WebMessageReceived;

        // Handle permissions for camera (QR scanning), geolocation (GPS clock-in), and notifications
        webView.CoreWebView2.PermissionRequested += CoreWebView2_PermissionRequested;

        // Keep all links within the application window
        webView.CoreWebView2.NewWindowRequested += CoreWebView2_NewWindowRequested;

        // Update application window title with page title
        webView.CoreWebView2.DocumentTitleChanged += (s, e) =>
        {
            string title = webView.CoreWebView2.DocumentTitle;
            if (string.IsNullOrWhiteSpace(title) || title.Contains("http", StringComparison.OrdinalIgnoreCase))
            {
                this.Text = "Smart Attendance";
            }
            else
            {
                this.Text = title.Contains("Smart Attendance", StringComparison.OrdinalIgnoreCase)
                    ? title
                    : $"{title} - Smart Attendance";
            }
        };

        // Navigation handlers
        webView.NavigationStarting += (s, e) =>
        {
            string uri = e.Uri;
            if (uri.StartsWith("tel:") || uri.StartsWith("mailto:") || uri.StartsWith("sms:"))
            {
                e.Cancel = true;
                try
                {
                    Process.Start(new ProcessStartInfo(uri) { UseShellExecute = true });
                }
                catch { }
            }
        };

        webView.NavigationCompleted += async (s, e) =>
        {
            if (e.IsSuccess)
            {
                // Auto-detect Render free tier cold-start screen and refresh automatically
                string pageTitle = webView.CoreWebView2.DocumentTitle ?? "";
                if (pageTitle.Contains("Application Loading", StringComparison.OrdinalIgnoreCase) ||
                    pageTitle.Contains("waking up", StringComparison.OrdinalIgnoreCase))
                {
                    if (statusLabel != null) statusLabel.Text = "Server waking up, retrying shortly...";
                    await Task.Delay(4000);
                    if (!IsDisposed && IsHandleCreated)
                    {
                        webView?.Reload();
                    }
                    return;
                }

                // Show WebView and hide splash once loaded
                if (splashPanel != null)
                {
                    splashPanel.Visible = false;
                }
                webView.Visible = true;

                if (updateManager != null)
                {
                    PushUpdateStateToWebView(updateManager.GetStateJson());
                }
            }
            else
            {
                if (statusLabel != null)
                {
                    statusLabel.Text = "Loading failed: " + e.WebErrorStatus.ToString() + ". Retrying...";
                }
                await Task.Delay(3000);
                if (!IsDisposed && IsHandleCreated)
                {
                    webView?.Reload();
                }
            }
        };
    }

    private string BuildDesktopBridgeScript()
    {
        return $$"""
        (function() {
            if (window.location.origin !== '{{AppUrl}}') return;
            if (window.DesktopUpdateBridge) return;
            var _latestState = '{}';
            window.DesktopUpdateBridge = {
                isDesktopApp: function() { return true; },
                getAppVersion: function() { return '{{DesktopUpdateManager.GetInstalledVersion()}}'; },
                getUpdateState: function() { return _latestState; },
                checkForUpdate: function() { window.chrome.webview.postMessage({ type: 'check_update' }); },
                installUpdate: function() { window.chrome.webview.postMessage({ type: 'install_update' }); },
                dismissUpdate: function(ver) { window.chrome.webview.postMessage({ type: 'dismiss_update', version: ver || '' }); }
            };
            window.chrome.webview.addEventListener('message', function(ev) {
                var msg = ev.data;
                if (msg && msg.type === 'desktop_update_state' && msg.state) {
                    _latestState = typeof msg.state === 'string' ? msg.state : JSON.stringify(msg.state);
                    if (window.AppUpdater && typeof window.AppUpdater.onNativeState === 'function') {
                        window.AppUpdater.onNativeState(_latestState);
                    }
                }
            });
        })();
        """;
    }

    private void CoreWebView2_WebMessageReceived(object? sender, CoreWebView2WebMessageReceivedEventArgs e)
    {
        if (!IsAttendanceOrigin(e.Source) || updateManager == null) return;
        try
        {
            using var doc = JsonDocument.Parse(e.WebMessageAsJson);
            if (!doc.RootElement.TryGetProperty("type", out var typeProp)) return;
            string? msgType = typeProp.GetString();

            switch (msgType)
            {
                case "check_update":
                    _ = Task.Run(() => updateManager.CheckForUpdateAsync(true));
                    break;
                case "install_update":
                    if (updateManager.TryApplyStagedUpdate(true, out string? applyErr))
                    {
                        applyingUpdateOnRestart = true;
                        Application.Exit();
                    }
                    else if (!string.IsNullOrWhiteSpace(applyErr))
                    {
                        MessageBox.Show(this, applyErr, "Update Smart Attendance", MessageBoxButtons.OK, MessageBoxIcon.Warning);
                    }
                    break;
                case "dismiss_update":
                    string? ver = doc.RootElement.TryGetProperty("version", out var vp) ? vp.GetString() : null;
                    updateManager.DismissVersion(ver);
                    break;
            }
        }
        catch { }
    }

    private void OnDesktopUpdateStateChanged(string stateJson)
    {
        if (IsDisposed || !IsHandleCreated) return;
        try
        {
            BeginInvoke(new Action(() => PushUpdateStateToWebView(stateJson)));
        }
        catch { }
    }

    private void PushUpdateStateToWebView(string stateJson)
    {
        if (webView?.CoreWebView2 == null) return;
        string currentSource = webView.CoreWebView2.Source;
        if (!IsAttendanceOrigin(currentSource)) return;

        try
        {
            string envelope = JsonSerializer.Serialize(new
            {
                type = "desktop_update_state",
                state = stateJson
            });
            webView.CoreWebView2.PostWebMessageAsJson(envelope);
        }
        catch { }
    }

    private static bool IsAttendanceOrigin(string? uriString)
    {
        if (string.IsNullOrWhiteSpace(uriString)) return false;
        if (!Uri.TryCreate(uriString, UriKind.Absolute, out var uri)) return false;
        var origin = new Uri(AppUrl);
        return string.Equals(uri.Scheme, origin.Scheme, StringComparison.OrdinalIgnoreCase)
            && string.Equals(uri.Host, origin.Host, StringComparison.OrdinalIgnoreCase)
            && uri.Port == origin.Port;
    }

    private void Form1_FormClosing(object? sender, FormClosingEventArgs e)
    {
        if (!applyingUpdateOnRestart && updateManager != null && updateManager.HasStagedUpdateForExit())
        {
            updateManager.TryApplyStagedUpdate(false, out _);
        }
    }

    private void CoreWebView2_PermissionRequested(object? sender, CoreWebView2PermissionRequestedEventArgs e)
    {
        switch (e.PermissionKind)
        {
            case CoreWebView2PermissionKind.Camera:
            case CoreWebView2PermissionKind.Microphone:
            case CoreWebView2PermissionKind.Geolocation:
            case CoreWebView2PermissionKind.Notifications:
                e.State = CoreWebView2PermissionState.Allow;
                e.Handled = true;
                break;
            default:
                break;
        }
    }

    private void CoreWebView2_NewWindowRequested(object? sender, CoreWebView2NewWindowRequestedEventArgs e)
    {
        e.Handled = true;
        string targetUri = e.Uri;

        if (targetUri.StartsWith("http://", StringComparison.OrdinalIgnoreCase) ||
            targetUri.StartsWith("https://", StringComparison.OrdinalIgnoreCase))
        {
            // Navigate inside the current standalone app window instead of opening a browser!
            webView?.CoreWebView2.Navigate(targetUri);
        }
        else
        {
            try
            {
                Process.Start(new ProcessStartInfo(targetUri) { UseShellExecute = true });
            }
            catch { }
        }
    }

    private void Form1_KeyDown(object? sender, KeyEventArgs e)
    {
        if (e.KeyCode == Keys.F11)
        {
            ToggleFullscreen();
            e.Handled = true;
        }
        else if (e.KeyCode == Keys.F5 || (e.Control && e.KeyCode == Keys.R))
        {
            webView?.Reload();
            e.Handled = true;
        }
        else if (e.Alt && e.KeyCode == Keys.Left)
        {
            if (webView != null && webView.CanGoBack)
            {
                webView.GoBack();
                e.Handled = true;
            }
        }
    }

    private void ToggleFullscreen()
    {
        if (!isFullscreen)
        {
            previousWindowState = this.WindowState;
            previousBorderStyle = this.FormBorderStyle;

            this.FormBorderStyle = FormBorderStyle.None;
            this.WindowState = FormWindowState.Normal;
            this.WindowState = FormWindowState.Maximized;
            isFullscreen = true;
        }
        else
        {
            this.FormBorderStyle = previousBorderStyle;
            this.WindowState = previousWindowState;
            isFullscreen = false;
        }
    }
}
