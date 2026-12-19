param(
    [Parameter(Mandatory = $true)]
    [ValidatePattern('^[A-Za-z0-9._:-]+$')]
    [string]$Serial,
    [ValidateRange(1, 300)]
    [int]$Samples = 5,
    [ValidateRange(1, 300)]
    [int]$IntervalSeconds = 5,
    [string]$AdbPath = "$env:LOCALAPPDATA\Android\Sdk\platform-tools\adb.exe",
    [switch]$IncludeAppProcess
)

$ErrorActionPreference = 'Stop'
if (-not (Test-Path -LiteralPath $AdbPath -PathType Leaf)) {
    throw 'ADB was not found. Supply -AdbPath to the Android platform-tools adb executable.'
}

function Read-DeviceSystemValue([string[]]$Arguments) {
    $output = & $AdbPath -s $Serial shell @Arguments 2>$null
    if ($LASTEXITCODE -ne 0) { return $null }
    return ($output -join "`n")
}

function Read-IntegerMetric([string]$Text, [string]$Pattern) {
    if ($Text -match $Pattern) { return [long]$Matches[1] }
    return $null
}

function Read-CpuCounters {
    $stat = Read-DeviceSystemValue @('cat', '/proc/stat')
    if ($stat -notmatch '(?m)^cpu\s+([\d ]+)') { return $null }
    $ticks = @($Matches[1].Trim() -split '\s+' | ForEach-Object { [long]$_ })
    if ($ticks.Count -lt 4) { return $null }
    # Guest times are already included in user and nice.
    $total = ($ticks | Select-Object -First 8 | Measure-Object -Sum).Sum
    $idle = $ticks[3]
    if ($ticks.Count -gt 4) { $idle += $ticks[4] }
    return @{ Total = $total; Idle = $idle }
}

$state = & $AdbPath -s $Serial get-state 2>$null
if ($LASTEXITCODE -ne 0 -or $state -ne 'device') { throw 'The selected ADB device is not connected and authorized.' }
$api = Read-DeviceSystemValue @('getprop', 'ro.build.version.sdk')
$cores = Read-DeviceSystemValue @('getconf', '_NPROCESSORS_ONLN')
$previous = Read-CpuCounters
$results = @()
for ($index = 1; $index -le $Samples; $index++) {
    Start-Sleep -Seconds $IntervalSeconds
    $current = Read-CpuCounters
    $busy = $null
    if ($null -ne $previous -and $null -ne $current) {
        $delta = $current.Total - $previous.Total
        $idleDelta = $current.Idle - $previous.Idle
        if ($delta -gt 0 -and $idleDelta -ge 0 -and $idleDelta -le $delta) {
            $busy = [math]::Round(100 * ($delta - $idleDelta) / $delta, 2)
        }
    }
    $previous = $current
    $memory = Read-DeviceSystemValue @('cat', '/proc/meminfo')
    $battery = Read-DeviceSystemValue @('dumpsys', 'battery')
    $thermal = Read-DeviceSystemValue @('dumpsys', 'thermalservice')
    $appPss = $null
    $appCpu = $null
    if ($IncludeAppProcess) {
        $appMemory = Read-DeviceSystemValue @('dumpsys', 'meminfo', 'com.school.attendance')
        $appPss = Read-IntegerMetric $appMemory '(?m)^\s*TOTAL PSS:\s*(\d+)'
        $cpuInfo = Read-DeviceSystemValue @('dumpsys', 'cpuinfo')
        if ($cpuInfo -match '(?m)^\s*([\d.]+)%\s+\d+/com\.school\.attendance(?:\s|:)') {
            $appCpu = [double]::Parse($Matches[1], [Globalization.CultureInfo]::InvariantCulture)
        }
    }
    $results += [pscustomobject]@{
        sample = $index
        utc = [DateTime]::UtcNow.ToString('o')
        systemCpuBusyPercent = $busy
        memoryTotalKiB = Read-IntegerMetric $memory '(?m)^MemTotal:\s*(\d+)'
        memoryAvailableKiB = Read-IntegerMetric $memory '(?m)^MemAvailable:\s*(\d+)'
        batteryPercent = Read-IntegerMetric $battery '(?m)^\s*level:\s*(\d+)'
        batteryTemperatureTenthsC = Read-IntegerMetric $battery '(?m)^\s*temperature:\s*(\d+)'
        batteryChargeMicroAh = Read-IntegerMetric $battery '(?m)^\s*Charge counter:\s*(\d+)'
        thermalStatus = Read-IntegerMetric $thermal '(?m)^\s*Thermal Status:\s*(\d+)'
        appPssKiB = $appPss
        appCpuPercent = $appCpu
    }
}
[pscustomobject]@{ androidApi = $api; onlineCores = $cores; samples = $results } | ConvertTo-Json -Depth 4
