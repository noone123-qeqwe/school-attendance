using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.IO.Compression;
using System.Net;
using System.Net.Http;
using System.Net.Http.Headers;
using System.Reflection;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;

namespace SmartAttendance;

public sealed class DesktopUpdateManager : IDisposable
{
    private static readonly TimeSpan AutoCheckInterval = TimeSpan.FromHours(6);
    private const long MaxPackageBytes = 250L * 1024L * 1024L;
    private const int MaxRedirects = 4;
    private const int MaxDownloadRetries = 3;

    private static readonly HashSet<string> AllowedDownloadHosts = new(StringComparer.OrdinalIgnoreCase)
    {
        "github.com",
        "objects.githubusercontent.com",
        "releases.githubusercontent.com",
        "release-assets.githubusercontent.com",
    };

    private readonly string _appUrl;
    private readonly Uri _appOrigin;
    private readonly string _dataRoot;
    private readonly string _updatesRoot;
    private readonly string _stateFilePath;
    private readonly string _pendingVerificationPath;
    private readonly HttpClient _http;
    private readonly SemaphoreSlim _checkGate = new(1, 1);

    private PersistedDesktopState _persisted = new();
    private string _status = "idle";
    private string _latestVersion = "";
    private string _priority = "minor";
    private int? _downloadProgress;
    private string _reason = "";
    private string _error = "";
    private List<string> _releaseNotes = new();
    private bool _requiresNativeUpdate;
    private bool _stagedReady;
    private bool _justUpdated;
    private string? _stagedVersion;
    private string? _stagedDirectory;
    private DateTimeOffset _nextRetryAt = DateTimeOffset.MinValue;
    private int _failureCount;

    public event Action<string>? StateChanged;

    public DesktopUpdateManager(string appUrl)
    {
        _appUrl = appUrl.TrimEnd('/');
        _appOrigin = new Uri(_appUrl);
        _dataRoot = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
            "SmartAttendance"
        );
        _updatesRoot = Path.Combine(_dataRoot, "Updates");
        _stateFilePath = Path.Combine(_dataRoot, "update-state.json");
        _pendingVerificationPath = Path.Combine(_updatesRoot, "pending-verification.json");

        Directory.CreateDirectory(_updatesRoot);

        var handler = new HttpClientHandler
        {
            AllowAutoRedirect = false,
            AutomaticDecompression = DecompressionMethods.GZip | DecompressionMethods.Deflate,
        };
        _http = new HttpClient(handler)
        {
            Timeout = TimeSpan.FromSeconds(60),
        };
        _http.DefaultRequestHeaders.UserAgent.ParseAdd($"SmartAttendanceDesktop/{GetInstalledVersion()}");

        LoadPersistedState();
        ConfirmPostUpdateHealth();
    }

    public static string GetInstalledVersion()
    {
        var ver = Assembly.GetExecutingAssembly().GetName().Version;
        if (ver == null) return "2.4.0";
        return $"{ver.Major}.{ver.Minor}.{Math.Max(0, ver.Build)}";
    }

    public bool HasStagedUpdateForExit()
    {
        return _stagedReady
            && !string.IsNullOrWhiteSpace(_stagedDirectory)
            && Directory.Exists(_stagedDirectory)
            && File.Exists(Path.Combine(_stagedDirectory, "SmartAttendance.exe"))
            && _priority != "critical";
    }

    public string GetStateJson()
    {
        var payload = new
        {
            platform = "desktop",
            status = _status,
            installedVersion = GetInstalledVersion(),
            latestVersion = string.IsNullOrWhiteSpace(_latestVersion) ? GetInstalledVersion() : _latestVersion,
            priority = _priority,
            downloadProgress = _downloadProgress,
            lastCheckedAt = _persisted.LastCheckedAtMs,
            lastUpdatedAt = _persisted.LastUpdatedAtMs,
            lastUpdatedVersion = _persisted.LastUpdatedVersion ?? "",
            releaseNotes = _releaseNotes,
            reason = _reason,
            error = _error,
            stagedReady = _stagedReady,
            requiresNativeUpdate = _requiresNativeUpdate,
            justUpdated = _justUpdated,
            canInstall = _stagedReady,
        };
        return JsonSerializer.Serialize(payload);
    }

    public void DismissVersion(string? version)
    {
        if (!string.IsNullOrWhiteSpace(version))
        {
            _persisted.DismissedVersion = version.Trim();
            SavePersistedState();
        }
    }

    public async Task CheckForUpdateAsync(bool manual)
    {
        if (!await _checkGate.WaitAsync(0)) return;

        try
        {
            var now = DateTimeOffset.UtcNow;
            if (!manual)
            {
                if (now < _nextRetryAt) return;
                if (_persisted.LastCheckedAtMs.HasValue)
                {
                    var elapsed = now - DateTimeOffset.FromUnixTimeMilliseconds(_persisted.LastCheckedAtMs.Value);
                    if (elapsed < AutoCheckInterval) return;
                }
            }

            _status = "checking";
            _error = "";
            NotifyStateChanged();

            string installedVer = GetInstalledVersion();
            string manifestUrl = $"{_appUrl}/pwa/version?platform=desktop&cv={Uri.EscapeDataString(installedVer)}&_t={now.ToUnixTimeMilliseconds()}";
            using var req = new HttpRequestMessage(HttpMethod.Get, manifestUrl);
            req.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
            if (!manual && !string.IsNullOrWhiteSpace(_persisted.ManifestEtag)
                && EntityTagHeaderValue.TryParse(_persisted.ManifestEtag, out var parsedEtag))
            {
                req.Headers.IfNoneMatch.Add(parsedEtag);
            }

            using var res = await _http.SendAsync(req);
            if (res.StatusCode == HttpStatusCode.NotModified)
            {
                _persisted.LastCheckedAtMs = DateTimeOffset.UtcNow.ToUnixTimeMilliseconds();
                _failureCount = 0;
                _nextRetryAt = DateTimeOffset.MinValue;
                SavePersistedState();
                HydrateStagedFromDisk();
                if (!_stagedReady)
                {
                    _status = "up_to_date";
                }
                NotifyStateChanged();
                return;
            }

            if (!res.IsSuccessStatusCode)
            {
                throw new HttpRequestException($"Manifest request failed with {(int)res.StatusCode}");
            }

            string body = await res.Content.ReadAsStringAsync();
            using var doc = JsonDocument.Parse(body);
            var root = doc.RootElement;

            if (res.Headers.ETag != null)
            {
                _persisted.ManifestEtag = res.Headers.ETag.ToString();
            }
            _persisted.LastCheckedAtMs = DateTimeOffset.UtcNow.ToUnixTimeMilliseconds();
            _failureCount = 0;
            _nextRetryAt = DateTimeOffset.MinValue;
            SavePersistedState();

            if (!root.TryGetProperty("platforms", out var platforms) || !platforms.TryGetProperty("desktop", out var desktop))
            {
                _status = "up_to_date";
                NotifyStateChanged();
                return;
            }

            string remoteVer = ReadString(desktop, "version");
            string minVer = ReadString(desktop, "min_supported_version");
            string downloadUrl = ReadString(desktop, "download_url");
            string expectedSha = ReadString(desktop, "sha256");
            long expectedSize = ReadLong(desktop, "size_bytes");
            string packageType = ReadString(desktop, "package_type", "zip");
            string remotePriority = NormalizePriority(ReadString(desktop, "priority", "minor"));
            string updateReason = root.TryGetProperty("update", out var upd) ? ReadString(upd, "reason") : "";
            var notes = ReadStringList(desktop, "release_notes");
            if (notes.Count == 0)
            {
                notes = ReadStringList(root, "release_notes");
            }

            if (!string.IsNullOrWhiteSpace(minVer) && CompareSemver(installedVer, minVer) < 0)
            {
                remotePriority = "critical";
            }

            if (string.IsNullOrWhiteSpace(remoteVer) || CompareSemver(remoteVer, installedVer) <= 0)
            {
                CleanupStagingDirectories(null);
                _persisted.StagedVersion = null;
                _persisted.StagedDirectory = null;
                SavePersistedState();
                _latestVersion = installedVer;
                _requiresNativeUpdate = false;
                _stagedReady = false;
                _priority = "minor";
                _status = "up_to_date";
                NotifyStateChanged();
                return;
            }

            _latestVersion = remoteVer;
            _priority = remotePriority;
            _reason = updateReason;
            _releaseNotes = notes;
            _requiresNativeUpdate = true;

            if (string.IsNullOrWhiteSpace(downloadUrl) || string.IsNullOrWhiteSpace(expectedSha))
            {
                _stagedReady = false;
                _status = "available";
                NotifyStateChanged();
                return;
            }

            if (downloadUrl.StartsWith('/'))
            {
                downloadUrl = _appUrl + downloadUrl;
            }
            if (!IsAllowedDownloadUrl(downloadUrl))
            {
                throw new InvalidOperationException("Desktop update URL is outside allowed distribution origins.");
            }

            string targetStageDir = Path.Combine(_updatesRoot, "staging", SanitizePathSegment(remoteVer));
            string targetExe = Path.Combine(targetStageDir, "SmartAttendance.exe");
            if (File.Exists(targetExe) && string.Equals(_persisted.StagedVersion, remoteVer, StringComparison.OrdinalIgnoreCase)
                && VerifyStagedBinaryMatchesSignature(targetExe))
            {
                _stagedVersion = remoteVer;
                _stagedDirectory = targetStageDir;
                _stagedReady = true;
                _downloadProgress = 100;
                _status = "ready";
                NotifyStateChanged();
                return;
            }

            await DownloadAndStagePackageAsync(downloadUrl, remoteVer, expectedSha, expectedSize, packageType);
        }
        catch (Exception ex)
        {
            _failureCount++;
            double backoffMinutes = Math.Min(15, Math.Pow(2, _failureCount - 1));
            _nextRetryAt = DateTimeOffset.UtcNow.AddMinutes(backoffMinutes);
            _status = "error";
            _error = ex.Message;
            NotifyStateChanged();
        }
        finally
        {
            _checkGate.Release();
        }
    }

    private async Task DownloadAndStagePackageAsync(
        string downloadUrl,
        string remoteVer,
        string expectedSha256,
        long expectedSize,
        string packageType)
    {
        string stageBase = Path.Combine(_updatesRoot, "staging");
        Directory.CreateDirectory(stageBase);
        string safeVer = SanitizePathSegment(remoteVer);
        string partFile = Path.Combine(_updatesRoot, $"SmartAttendance-{safeVer}.{packageType}.part");
        string stageDir = Path.Combine(stageBase, safeVer);

        _status = "downloading";
        _downloadProgress = 0;
        NotifyStateChanged();

        Exception? lastErr = null;
        for (int attempt = 0; attempt < MaxDownloadRetries; attempt++)
        {
            if (attempt > 0)
            {
                int delayMs = attempt == 1 ? 2000 : (attempt == 2 ? 6000 : 15000);
                await Task.Delay(delayMs);
            }

            try
            {
                await DownloadWithResumeAsync(downloadUrl, partFile, expectedSize);

                if (expectedSize > 0 && new FileInfo(partFile).Length != expectedSize)
                {
                    File.Delete(partFile);
                    throw new InvalidDataException("Downloaded update size mismatch.");
                }

                string actualSha = await ComputeSha256Async(partFile);
                if (!string.Equals(actualSha, expectedSha256.Trim(), StringComparison.OrdinalIgnoreCase))
                {
                    File.Delete(partFile);
                    throw new InvalidDataException("Downloaded update SHA-256 verification failed.");
                }

                if (Directory.Exists(stageDir))
                {
                    Directory.Delete(stageDir, recursive: true);
                }
                Directory.CreateDirectory(stageDir);

                if (string.Equals(packageType, "zip", StringComparison.OrdinalIgnoreCase))
                {
                    ExtractZipSafely(partFile, stageDir);
                }
                else
                {
                    File.Copy(partFile, Path.Combine(stageDir, "SmartAttendance.exe"), overwrite: true);
                }

                string stagedExe = Path.Combine(stageDir, "SmartAttendance.exe");
                if (!File.Exists(stagedExe) || !VerifyStagedBinaryMatchesSignature(stagedExe))
                {
                    Directory.Delete(stageDir, recursive: true);
                    throw new InvalidDataException("Staged application failed executable or signature verification.");
                }

                File.Delete(partFile);
                CleanupStagingDirectories(stageDir);

                _stagedVersion = remoteVer;
                _stagedDirectory = stageDir;
                _stagedReady = true;
                _downloadProgress = 100;
                _status = "ready";
                _error = "";

                _persisted.StagedVersion = remoteVer;
                _persisted.StagedDirectory = stageDir;
                SavePersistedState();

                NotifyStateChanged();
                return;
            }
            catch (Exception ex)
            {
                lastErr = ex;
                if (ex is InvalidDataException) break;
            }
        }

        throw lastErr ?? new InvalidOperationException("Desktop update download failed.");
    }

    private async Task DownloadWithResumeAsync(string downloadUrl, string partFile, long expectedSize)
    {
        long existingBytes = File.Exists(partFile) ? new FileInfo(partFile).Length : 0L;
        if (expectedSize > 0 && existingBytes > expectedSize)
        {
            File.Delete(partFile);
            existingBytes = 0L;
        }

        using var response = await SendWithValidatedRedirectsAsync(downloadUrl, existingBytes);
        if (response.StatusCode == HttpStatusCode.RequestedRangeNotSatisfiable)
        {
            File.Delete(partFile);
            using var freshResponse = await SendWithValidatedRedirectsAsync(downloadUrl, 0L);
            await WriteResponseToFileAsync(freshResponse, partFile, 0L, expectedSize);
            return;
        }

        await WriteResponseToFileAsync(response, partFile, existingBytes, expectedSize);
    }

    private async Task<HttpResponseMessage> SendWithValidatedRedirectsAsync(string startUrl, long resumeOffset)
    {
        string current = startUrl;
        for (int hop = 0; hop <= MaxRedirects; hop++)
        {
            if (!IsAllowedDownloadUrl(current))
            {
                throw new InvalidOperationException("Blocked redirect to unverified update host.");
            }
            using var req = new HttpRequestMessage(HttpMethod.Get, current);
            if (resumeOffset > 0)
            {
                req.Headers.Range = new RangeHeaderValue(resumeOffset, null);
            }

            var res = await _http.SendAsync(req, HttpCompletionOption.ResponseHeadersRead);
            int code = (int)res.StatusCode;
            if (code is 301 or 302 or 303 or 307 or 308)
            {
                var loc = res.Headers.Location;
                res.Dispose();
                if (loc == null)
                {
                    throw new InvalidOperationException("Empty redirect location.");
                }
                current = loc.IsAbsoluteUri ? loc.ToString() : new Uri(new Uri(current), loc).ToString();
                continue;
            }
            return res;
        }
        throw new InvalidOperationException("Too many redirects while downloading update.");
    }

    private async Task WriteResponseToFileAsync(HttpResponseMessage response, string partFile, long existingBytes, long expectedSize)
    {
        bool append = response.StatusCode == HttpStatusCode.PartialContent && existingBytes > 0;
        if (response.StatusCode != HttpStatusCode.OK && !append)
        {
            throw new HttpRequestException($"Unexpected status {(int)response.StatusCode}");
        }

        long contentLen = response.Content.Headers.ContentLength ?? -1L;
        long total = append
            ? (contentLen > 0 ? existingBytes + contentLen : expectedSize)
            : (contentLen > 0 ? contentLen : expectedSize);

        if (total > MaxPackageBytes)
        {
            throw new InvalidOperationException("Update package exceeds maximum size limit.");
        }

        long downloaded = append ? existingBytes : 0L;
        int lastPct = -1;
        var fileMode = append ? FileMode.Append : FileMode.Create;

        await using var input = await response.Content.ReadAsStreamAsync();
        await using var output = new FileStream(partFile, fileMode, FileAccess.Write, FileShare.None, 16384, useAsync: true);
        byte[] buffer = new byte[16384];
        int read;
        while ((read = await input.ReadAsync(buffer)) > 0)
        {
            downloaded += read;
            if (downloaded > MaxPackageBytes)
            {
                throw new InvalidOperationException("Update package exceeds maximum size limit.");
            }
            await output.WriteAsync(buffer.AsMemory(0, read));
            if (total > 0)
            {
                int pct = (int)Math.Min(99L, (downloaded * 100L) / total);
                if (pct >= lastPct + 5 || pct == 99)
                {
                    lastPct = pct;
                    _downloadProgress = pct;
                    NotifyStateChanged();
                }
            }
        }
        await output.FlushAsync();
    }

    public bool TryApplyStagedUpdate(bool restartAfterApply, out string? error)
    {
        error = null;
        if (!_stagedReady || string.IsNullOrWhiteSpace(_stagedDirectory) || string.IsNullOrWhiteSpace(_stagedVersion))
        {
            error = "No verified update is staged.";
            return false;
        }

        string stagedExe = Path.Combine(_stagedDirectory, "SmartAttendance.exe");
        if (!File.Exists(stagedExe) || !VerifyStagedBinaryMatchesSignature(stagedExe))
        {
            _stagedReady = false;
            error = "Staged update is missing or failed verification.";
            return false;
        }

        string installDir = AppContext.BaseDirectory.TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar);
        if (!IsDirectoryWritable(installDir))
        {
            error = "Install folder is read-only. Re-run with write permissions or update manually.";
            return false;
        }

        string currentVer = GetInstalledVersion();
        string backupDir = Path.Combine(_updatesRoot, "backup", SanitizePathSegment(currentVer));
        string scriptPath = Path.Combine(_updatesRoot, "apply-update.ps1");
        string logPath = Path.Combine(_updatesRoot, "update-error.log");

        File.WriteAllText(scriptPath, BuildSwapScript());

        var psi = new ProcessStartInfo
        {
            FileName = "powershell.exe",
            UseShellExecute = false,
            CreateNoWindow = true,
            WindowStyle = ProcessWindowStyle.Hidden,
        };
        psi.ArgumentList.Add("-NoProfile");
        psi.ArgumentList.Add("-NonInteractive");
        psi.ArgumentList.Add("-ExecutionPolicy");
        psi.ArgumentList.Add("Bypass");
        psi.ArgumentList.Add("-File");
        psi.ArgumentList.Add(scriptPath);
        psi.ArgumentList.Add("-AppPid");
        psi.ArgumentList.Add(Environment.ProcessId.ToString());
        psi.ArgumentList.Add("-SourceDir");
        psi.ArgumentList.Add(_stagedDirectory);
        psi.ArgumentList.Add("-TargetDir");
        psi.ArgumentList.Add(installDir);
        psi.ArgumentList.Add("-BackupDir");
        psi.ArgumentList.Add(backupDir);
        psi.ArgumentList.Add("-PendingFile");
        psi.ArgumentList.Add(_pendingVerificationPath);
        psi.ArgumentList.Add("-PendingVersion");
        psi.ArgumentList.Add(_stagedVersion);
        psi.ArgumentList.Add("-PreviousVersion");
        psi.ArgumentList.Add(currentVer);
        psi.ArgumentList.Add("-LogFile");
        psi.ArgumentList.Add(logPath);
        psi.ArgumentList.Add("-Restart");
        psi.ArgumentList.Add(restartAfterApply ? "1" : "0");

        Process.Start(psi);
        return true;
    }

    private void ConfirmPostUpdateHealth()
    {
        try
        {
            if (!File.Exists(_pendingVerificationPath)) return;
            string json = File.ReadAllText(_pendingVerificationPath);
            using var doc = JsonDocument.Parse(json);
            var root = doc.RootElement;
            string targetVer = ReadString(root, "version");
            string currentVer = GetInstalledVersion();

            if (!string.IsNullOrWhiteSpace(targetVer) && CompareSemver(currentVer, targetVer) >= 0)
            {
                _justUpdated = true;
                _persisted.LastUpdatedAtMs = DateTimeOffset.UtcNow.ToUnixTimeMilliseconds();
                _persisted.LastUpdatedVersion = currentVer;
                _persisted.StagedVersion = null;
                _persisted.StagedDirectory = null;
                _stagedReady = false;
                _requiresNativeUpdate = false;
                _status = "up_to_date";
                SavePersistedState();
                CleanupStagingDirectories(null);
            }
            else
            {
                _status = "error";
                _error = "Previous update did not complete and was rolled back safely.";
            }

            File.Delete(_pendingVerificationPath);
        }
        catch
        {
        }
    }

    private void HydrateStagedFromDisk()
    {
        string installedVer = GetInstalledVersion();
        if (!string.IsNullOrWhiteSpace(_persisted.StagedVersion)
            && !string.IsNullOrWhiteSpace(_persisted.StagedDirectory)
            && CompareSemver(_persisted.StagedVersion, installedVer) > 0)
        {
            string exe = Path.Combine(_persisted.StagedDirectory, "SmartAttendance.exe");
            if (File.Exists(exe) && VerifyStagedBinaryMatchesSignature(exe))
            {
                _stagedVersion = _persisted.StagedVersion;
                _stagedDirectory = _persisted.StagedDirectory;
                _latestVersion = _persisted.StagedVersion;
                _stagedReady = true;
                _requiresNativeUpdate = true;
                _status = "ready";
            }
        }
    }

    private bool IsAllowedDownloadUrl(string rawUrl)
    {
        if (!Uri.TryCreate(rawUrl, UriKind.Absolute, out var uri)) return false;
        if (!string.Equals(uri.Scheme, "https", StringComparison.OrdinalIgnoreCase)) return false;
        if (string.Equals(uri.Host, _appOrigin.Host, StringComparison.OrdinalIgnoreCase)) return true;
        return AllowedDownloadHosts.Contains(uri.Host);
    }

    private static void ExtractZipSafely(string zipPath, string extractDir)
    {
        string fullRoot = Path.GetFullPath(extractDir);
        if (!fullRoot.EndsWith(Path.DirectorySeparatorChar))
        {
            fullRoot += Path.DirectorySeparatorChar;
        }

        using var archive = ZipFile.OpenRead(zipPath);
        foreach (var entry in archive.Entries)
        {
            string targetPath = Path.GetFullPath(Path.Combine(extractDir, entry.FullName));
            if (!targetPath.StartsWith(fullRoot, StringComparison.OrdinalIgnoreCase))
            {
                throw new InvalidDataException("Blocked path traversal entry in update package.");
            }
            if (string.IsNullOrEmpty(entry.Name))
            {
                Directory.CreateDirectory(targetPath);
                continue;
            }
            Directory.CreateDirectory(Path.GetDirectoryName(targetPath)!);
            entry.ExtractToFile(targetPath, overwrite: true);
        }
    }

    private static bool VerifyStagedBinaryMatchesSignature(string stagedExePath)
    {
        string? currentExe = Environment.ProcessPath;
        if (string.IsNullOrWhiteSpace(currentExe) || !File.Exists(currentExe)) return true;

        string? currentThumb = TryGetAuthenticodeThumbprint(currentExe);
        if (string.IsNullOrEmpty(currentThumb))
        {
            // Current build is unsigned; SHA-256 verification already authenticated the staged binary.
            return true;
        }

        string? stagedThumb = TryGetAuthenticodeThumbprint(stagedExePath);
        return string.Equals(currentThumb, stagedThumb, StringComparison.OrdinalIgnoreCase);
    }

    private static string? TryGetAuthenticodeThumbprint(string filePath)
    {
        try
        {
#pragma warning disable SYSLIB0057
            using var cert = new X509Certificate2(X509Certificate.CreateFromSignedFile(filePath));
#pragma warning restore SYSLIB0057
            return cert.Thumbprint;
        }
        catch
        {
            return null;
        }
    }

    private static async Task<string> ComputeSha256Async(string filePath)
    {
        using var sha = SHA256.Create();
        await using var stream = new FileStream(filePath, FileMode.Open, FileAccess.Read, FileShare.Read, 16384, useAsync: true);
        byte[] hash = await sha.ComputeHashAsync(stream);
        return Convert.ToHexStringLower(hash);
    }

    private static bool IsDirectoryWritable(string dirPath)
    {
        try
        {
            string probe = Path.Combine(dirPath, $".write-probe-{Guid.NewGuid():N}");
            File.WriteAllText(probe, "ok");
            File.Delete(probe);
            return true;
        }
        catch
        {
            return false;
        }
    }

    private void CleanupStagingDirectories(string? keepDir)
    {
        try
        {
            string stagingRoot = Path.Combine(_updatesRoot, "staging");
            if (!Directory.Exists(stagingRoot)) return;
            foreach (var dir in Directory.GetDirectories(stagingRoot))
            {
                if (keepDir != null && string.Equals(Path.GetFullPath(dir), Path.GetFullPath(keepDir), StringComparison.OrdinalIgnoreCase))
                {
                    continue;
                }
                Directory.Delete(dir, recursive: true);
            }
        }
        catch
        {
        }
    }

    private void LoadPersistedState()
    {
        try
        {
            if (File.Exists(_stateFilePath))
            {
                string raw = File.ReadAllText(_stateFilePath);
                var loaded = JsonSerializer.Deserialize<PersistedDesktopState>(raw);
                if (loaded != null) _persisted = loaded;
            }
        }
        catch
        {
            _persisted = new PersistedDesktopState();
        }
        HydrateStagedFromDisk();
    }

    private void SavePersistedState()
    {
        try
        {
            Directory.CreateDirectory(_dataRoot);
            File.WriteAllText(_stateFilePath, JsonSerializer.Serialize(_persisted));
        }
        catch
        {
        }
    }

    private void NotifyStateChanged()
    {
        StateChanged?.Invoke(GetStateJson());
    }

    private static string BuildSwapScript()
    {
        return """
param(
    [int]$AppPid,
    [string]$SourceDir,
    [string]$TargetDir,
    [string]$BackupDir,
    [string]$PendingFile,
    [string]$PendingVersion,
    [string]$PreviousVersion,
    [string]$LogFile,
    [string]$Restart
)
$ErrorActionPreference = 'Stop'
for ($i = 0; $i -lt 60; $i++) {
    if (-not (Get-Process -Id $AppPid -ErrorAction SilentlyContinue)) { break }
    Start-Sleep -Milliseconds 500
}
try {
    if (Test-Path $BackupDir) { Remove-Item -Path $BackupDir -Recurse -Force }
    New-Item -ItemType Directory -Path $BackupDir -Force | Out-Null
    Get-ChildItem -Path $TargetDir -Force | Where-Object {
        $_.Name -notin @('DesktopCache', 'Updates') -and $_.Extension -ne '.log'
    } | ForEach-Object {
        Copy-Item -Path $_.FullName -Destination (Join-Path $BackupDir $_.Name) -Recurse -Force
    }
    Get-ChildItem -Path $SourceDir -Force | ForEach-Object {
        Copy-Item -Path $_.FullName -Destination (Join-Path $TargetDir $_.Name) -Recurse -Force
    }
    @{
        version = $PendingVersion
        previousVersion = $PreviousVersion
        backupDir = $BackupDir
    } | ConvertTo-Json | Set-Content -Path $PendingFile -Encoding UTF8
    if ($Restart -eq '1') {
        Start-Process -FilePath (Join-Path $TargetDir 'SmartAttendance.exe') -WorkingDirectory $TargetDir
    }
    exit 0
} catch {
    $_ | Out-File -FilePath $LogFile -Append -Encoding UTF8
    if (Test-Path $BackupDir) {
        Get-ChildItem -Path $BackupDir -Force | ForEach-Object {
            Copy-Item -Path $_.FullName -Destination (Join-Path $TargetDir $_.Name) -Recurse -Force -ErrorAction SilentlyContinue
        }
    }
    if (Test-Path $PendingFile) { Remove-Item -Path $PendingFile -Force -ErrorAction SilentlyContinue }
    if ($Restart -eq '1') {
        Start-Process -FilePath (Join-Path $TargetDir 'SmartAttendance.exe') -WorkingDirectory $TargetDir -ErrorAction SilentlyContinue
    }
    exit 1
}
""";
    }

    private static string SanitizePathSegment(string input)
    {
        foreach (char c in Path.GetInvalidFileNameChars())
        {
            input = input.Replace(c, '_');
        }
        return input.Trim('.');
    }

    private static string NormalizePriority(string raw)
    {
        string lower = raw.Trim().ToLowerInvariant();
        return lower is "critical" or "major" ? lower : "minor";
    }

    private static string ReadString(JsonElement el, string prop, string fallback = "")
    {
        if (el.TryGetProperty(prop, out var val) && val.ValueKind == JsonValueKind.String)
        {
            return val.GetString() ?? fallback;
        }
        return fallback;
    }

    private static long ReadLong(JsonElement el, string prop, long fallback = -1L)
    {
        if (el.TryGetProperty(prop, out var val) && val.ValueKind == JsonValueKind.Number && val.TryGetInt64(out long num))
        {
            return num;
        }
        return fallback;
    }

    private static List<string> ReadStringList(JsonElement el, string prop)
    {
        var list = new List<string>();
        if (el.TryGetProperty(prop, out var val) && val.ValueKind == JsonValueKind.Array)
        {
            foreach (var item in val.EnumerateArray())
            {
                if (item.ValueKind == JsonValueKind.String)
                {
                    var s = item.GetString();
                    if (!string.IsNullOrWhiteSpace(s)) list.Add(s.Trim());
                }
            }
        }
        return list;
    }

    private static int CompareSemver(string v1, string v2)
    {
        string[] p1 = v1.TrimStart('v', 'V').Split('.');
        string[] p2 = v2.TrimStart('v', 'V').Split('.');
        int len = Math.Max(p1.Length, p2.Length);
        for (int i = 0; i < len; i++)
        {
            int n1 = i < p1.Length && int.TryParse(p1[i], out int a) ? a : 0;
            int n2 = i < p2.Length && int.TryParse(p2[i], out int b) ? b : 0;
            if (n1 != n2) return n1.CompareTo(n2);
        }
        return 0;
    }

    public void Dispose()
    {
        _http.Dispose();
        _checkGate.Dispose();
    }

    private sealed class PersistedDesktopState
    {
        public long? LastCheckedAtMs { get; set; }
        public long? LastUpdatedAtMs { get; set; }
        public string? LastUpdatedVersion { get; set; }
        public string? ManifestEtag { get; set; }
        public string? DismissedVersion { get; set; }
        public string? StagedVersion { get; set; }
        public string? StagedDirectory { get; set; }
    }
}
