<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\FaceAttendanceConsent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FaceAttendanceConsentController extends Controller
{
    public function store(Request $request, User $student, FaceAttendanceConsent $consent): RedirectResponse
    {
        abort_unless($student->isStudent(), 404);
        abort_unless($request->user()?->isSuperAdmin(), 403);

        if (!$student->isActive() || $student->student_registration_pending) {
            return back()->with('error', 'Camera attendance consent can only be recorded for active, approved students.');
        }

        $input = $request->validate([
            'source' => ['required', Rule::in(FaceAttendanceConsent::SOURCES)],
            'documented' => ['required', 'accepted'],
        ]);
        $consent->update($student, $request->user(), $input['source']);

        return back()->with('success', 'Camera attendance consent recorded.');
    }

    public function destroy(Request $request, User $student, FaceAttendanceConsent $consent): RedirectResponse
    {
        abort_unless($student->isStudent(), 404);
        abort_unless($request->user()?->isSuperAdmin(), 403);

        $consent->update($student, $request->user(), null);

        return back()->with('success', 'Camera attendance consent withdrawn.');
    }

    public function withdraw(Request $request, FaceAttendanceConsent $consent): RedirectResponse
    {
        $student = $request->user();
        $consent->update($student, $student, null);

        return redirect()->route('home')->with('success', 'Camera attendance consent withdrawn. Ask your teacher for help recording attendance.');
    }
}
