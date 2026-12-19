import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


POWERSHELL = shutil.which('pwsh') or (shutil.which('powershell') if os.name == 'nt' else None)
SAMPLER = Path(__file__).resolve().parents[1] / 'android' / 'Measure-FaceDeviceBaseline.ps1'

MOCK_ADB = r'''
$serial = $args[1]
$command = ($args[2..($args.Length - 1)] -join ' ').Trim()
if ($command -eq 'get-state') {
    if ($serial -eq 'missing') { exit 1 }
    Write-Output 'device'
    exit 0
}
if ($serial -eq 'empty') { exit 0 }
switch ($command) {
    'shell getprop ro.build.version.sdk' { Write-Output '36' }
    'shell getconf _NPROCESSORS_ONLN' { Write-Output '8' }
    'shell cat /proc/stat' {
        $ticks = [DateTime]::UtcNow.Ticks % 100000000000
        Write-Output "cpu $ticks 0 0 $ticks 0 0 0 0 0 0"
    }
    'shell cat /proc/meminfo' { Write-Output "MemTotal: 1000000 kB`nMemAvailable: 400000 kB" }
    'shell dumpsys battery' { Write-Output "level: 70`ntemperature: 320`nCharge counter: 2500000" }
    'shell dumpsys thermalservice' { Write-Output 'Thermal Status: 2' }
    'shell dumpsys meminfo com.school.attendance' { Write-Output '  TOTAL PSS: 12345 TOTAL RSS: 23456' }
    'shell dumpsys cpuinfo' { Write-Output '  12.5% 123/com.school.attendance: 10% user' }
}
exit 0
'''


@unittest.skipUnless(POWERSHELL, 'PowerShell is required for the device sampler')
class FaceDeviceBaselineTest(unittest.TestCase):
    def test_system_and_app_metrics_and_unavailable_values(self):
        with tempfile.TemporaryDirectory() as directory:
            adb = Path(directory) / 'mock-adb.ps1'
            adb.write_text(MOCK_ADB, encoding='utf-8')
            base = [POWERSHELL, '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', str(SAMPLER),
                    '-AdbPath', str(adb), '-Samples', '1', '-IntervalSeconds', '1', '-IncludeAppProcess']
            result = subprocess.run(base + ['-Serial', 'fixture'], capture_output=True, text=True, check=True)
            data = json.loads(result.stdout)
            self.assertEqual(data['androidApi'], '36')
            sample = data['samples'][0]
            self.assertAlmostEqual(sample['systemCpuBusyPercent'], 50, places=1)
            self.assertEqual(sample['memoryAvailableKiB'], 400000)
            self.assertEqual(sample['batteryChargeMicroAh'], 2500000)
            self.assertEqual(sample['thermalStatus'], 2)
            self.assertEqual(sample['appPssKiB'], 12345)
            self.assertEqual(sample['appCpuPercent'], 12.5)

            empty = subprocess.run(base + ['-Serial', 'empty'], capture_output=True, text=True, check=True)
            self.assertIsNone(json.loads(empty.stdout)['samples'][0]['systemCpuBusyPercent'])
            self.assertIsNone(json.loads(empty.stdout)['samples'][0]['appPssKiB'])
            missing = subprocess.run(base + ['-Serial', 'missing'], capture_output=True, text=True)
            self.assertNotEqual(missing.returncode, 0)
            self.assertIn('not connected and authorized', missing.stderr)


if __name__ == '__main__':
    unittest.main()
