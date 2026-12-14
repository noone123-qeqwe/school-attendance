<?php

namespace App\Services;

use App\Models\Attendance;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Normalizes, encrypts, and stores verified student check-in selfies on the private local disk.
 * Selfies are never placed in public storage and are only streamed through authorized session endpoints.
 */
class AttendanceSelfieService
{
    private const MAX_RAW_BYTES = 3 * 1024 * 1024;
    private const MAX_DIMENSION = 480;
    private const MIN_DIMENSION = 40;
    private const PATH_PATTERN = '/^attendance-selfies\/[0-9]+\/[0-9]+\.enc$/';

    /**
     * Store a verified selfie from a base64 string or data URI (e.g. face verification live_frames[0]).
     */
    public function storeFromDataUri(Attendance $attendance, string $input): ?string
    {
        $raw = $this->decodeDataUri($input);
        if ($raw === null) {
            return null;
        }

        return $this->storeBytes($attendance, $raw);
    }

    /**
     * Store a verified selfie from an uploaded image frame (e.g. Peer Snap check-in frames[0]).
     */
    public function storeFromUploadedFile(Attendance $attendance, mixed $file): ?string
    {
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return null;
        }

        $bytes = @file_get_contents($file->getRealPath());
        if (!is_string($bytes) || $bytes === '') {
            return null;
        }

        return $this->storeBytes($attendance, $bytes);
    }

    /**
     * Store validated, normalized, encrypted JPEG bytes on private local storage and persist the path.
     */
    public function storeBytes(Attendance $attendance, string $rawBytes): ?string
    {
        if (strlen($rawBytes) < 64 || strlen($rawBytes) > self::MAX_RAW_BYTES) {
            return null;
        }

        $jpeg = $this->normalizeJpeg($rawBytes);
        if ($jpeg === null) {
            return null;
        }

        $sessionKey = max(0, (int) ($attendance->session_id ?? 0));
        $attendanceId = (int) $attendance->id;
        if ($attendanceId <= 0) {
            return null;
        }

        $relativePath = "attendance-selfies/{$sessionKey}/{$attendanceId}.enc";

        try {
            $ciphertext = Crypt::encryptString(base64_encode($jpeg));
            if (!Storage::disk('local')->put($relativePath, $ciphertext)) {
                return null;
            }

            $attendance->verification_selfie_path = $relativePath;
            $attendance->saveQuietly();

            return $relativePath;
        } catch (\Throwable $e) {
            Log::warning('Failed to persist attendance verification selfie', [
                'attendance_id' => $attendance->id,
                'session_id' => $attendance->session_id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Read and decrypt the stored selfie JPEG bytes for an authorized viewer.
     */
    public function readDecrypted(Attendance $attendance): ?string
    {
        $path = trim((string) ($attendance->verification_selfie_path ?? ''));
        if ($path === '' || !preg_match(self::PATH_PATTERN, $path)) {
            return null;
        }

        try {
            if (!Storage::disk('local')->exists($path)) {
                return null;
            }

            $ciphertext = Storage::disk('local')->get($path);
            if (!is_string($ciphertext) || $ciphertext === '') {
                return null;
            }

            $decoded = base64_decode(Crypt::decryptString($ciphertext), true);

            return is_string($decoded) && strlen($decoded) >= 64 ? $decoded : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function decodeDataUri(string $input): ?string
    {
        $trimmed = trim($input);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, 'data:')) {
            $comma = strpos($trimmed, ',');
            if ($comma === false) {
                return null;
            }
            $header = substr($trimmed, 0, $comma);
            if (!preg_match('/^data:image\/(jpeg|jpg|png|webp);base64$/i', $header)) {
                return null;
            }
            $trimmed = substr($trimmed, $comma + 1);
        }

        $bytes = base64_decode($trimmed, true);

        return is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    private function normalizeJpeg(string $bytes): ?string
    {
        $meta = @getimagesizefromstring($bytes);
        $allowed = ['image/jpeg', 'image/png', 'image/webp'];
        if (!is_array($meta) || !in_array($meta['mime'] ?? '', $allowed, true)) {
            return null;
        }

        $w = (int) ($meta[0] ?? 0);
        $h = (int) ($meta[1] ?? 0);
        if ($w < self::MIN_DIMENSION || $h < self::MIN_DIMENSION || $w > 4096 || $h > 4096) {
            return null;
        }

        if (!function_exists('imagecreatefromstring')) {
            return ($meta['mime'] ?? '') === 'image/jpeg' ? $bytes : null;
        }

        $img = @imagecreatefromstring($bytes);
        if (!$img) {
            return null;
        }

        $scale = min(1.0, self::MAX_DIMENSION / max($w, $h));
        $targetW = max(1, (int) round($w * $scale));
        $targetH = max(1, (int) round($h * $scale));

        $canvas = imagecreatetruecolor($targetW, $targetH);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 24, 12, 16));
        imagecopyresampled($canvas, $img, 0, 0, 0, 0, $targetW, $targetH, $w, $h);
        imagedestroy($img);

        ob_start();
        imagejpeg($canvas, null, 84);
        $jpeg = ob_get_clean();
        imagedestroy($canvas);

        return is_string($jpeg) && strlen($jpeg) >= 64 ? $jpeg : null;
    }
}
