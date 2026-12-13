<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class QrManagementController extends Controller
{
    private const MAX_BULK_PRINT = 30;

    private const MAX_QR_IMAGE_BYTES = 262144; // 256 KB

    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:100',
            'course' => 'nullable|string|max:50',
            'year' => 'nullable|integer|between:1,5',
        ]);

        $query = User::where('role', 'student')
            ->where('is_active', true)
            ->where('student_registration_pending', false);

        if (($search = trim($filters['search'] ?? '')) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $query->where(fn ($q) => $q->whereLike('name', "%{$escaped}%", caseSensitive: false)->orWhereLike('student_number', "%{$escaped}%", caseSensitive: false));
        }
        if (!empty($filters['course'])) {
            $query->where('course', trim($filters['course']));
        }
        if (!empty($filters['year'])) {
            $query->where('year_level', (string) $filters['year']);
        }

        $students = $query->latest()->paginate(12)->withQueryString();
        $courses = Course::pluck('code')
            ->merge(
                User::where('role', 'student')
                    ->where('is_active', true)
                    ->where('student_registration_pending', false)
                    ->whereNotNull('course')
                    ->distinct()
                    ->pluck('course')
            )
            ->filter()
            ->unique()
            ->sort()
            ->values();

        $qrImages = [];
        foreach ($students as $student) {
            $path = $this->qrImagePath($student);
            $qrImages[$student->id] = Storage::disk('public')->exists($path)
                ? public_storage_url($path)
                : 'https://api.qrserver.com/v1/create-qr-code/?size=150x150&data=' . urlencode($student->student_number ?? (string) $student->id);
        }

        return view('admin.qr.index', compact('students', 'courses', 'qrImages'));
    }

    public function bulkPrint(Request $request)
    {
        $validated = $request->validate([
            'student_ids' => 'required|array|min:1|max:' . self::MAX_BULK_PRINT,
            'student_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('role', 'student')
                    ->where('is_active', true)
                    ->where('student_registration_pending', false)
                    ->whereNull('deleted_at')),
            ],
        ]);

        $students = User::where('role', 'student')
            ->where('is_active', true)
            ->where('student_registration_pending', false)
            ->whereIn('id', $validated['student_ids'])
            ->orderBy('name')
            ->get();

        $disk = Storage::disk('public');
        $qrImages = [];

        foreach ($students as $student) {
            $path = $this->qrImagePath($student);
            try {
                if (!$disk->exists($path)) {
                    $response = Http::withoutRedirecting()
                        ->connectTimeout(3)
                        ->timeout(6)
                        ->get('https://api.qrserver.com/v1/create-qr-code/', [
                            'size' => '150x150',
                            'data' => $student->student_number ?? (string) $student->id,
                        ]);

                    $image = $response->body();
                    if (!$response->successful() || strlen($image) === 0 || strlen($image) > self::MAX_QR_IMAGE_BYTES) {
                        return back()->with('error', 'Unable to prepare the QR codes. Please try printing again.');
                    }

                    $info = @getimagesizefromstring($image);
                    if (!$info || $info[2] !== IMAGETYPE_PNG || !$disk->put($path, $image)) {
                        return back()->with('error', 'Unable to prepare the QR codes. Please try printing again.');
                    }
                }
                $qrImages[$student->id] = 'data:image/png;base64,' . base64_encode($disk->get($path));
            } catch (\Throwable $exception) {
                report($exception);
                return back()->with('error', 'QR printing is temporarily unavailable. Please try again.');
            }
        }

        return Pdf::loadView('admin.qr.pdf', compact('students', 'qrImages'))
            ->setOption(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false])
            ->stream('bulk-qr-codes.pdf')
            ->header('Cache-Control', 'private, no-store');
    }

    private function qrImagePath(User $student): string
    {
        $value = $student->student_number ?? (string) $student->id;
        return 'qrcodes/student_' . $student->id . '_' . substr(hash('sha256', $value), 0, 16) . '.png';
    }
}
