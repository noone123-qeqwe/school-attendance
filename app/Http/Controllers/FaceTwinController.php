<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\FaceOwnershipGuard;
use App\Services\FaceTwinService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Admins confirm which students are identical twins. */
class FaceTwinController extends Controller
{
    public function store(Request $request, User $student, FaceTwinService $twins, FaceOwnershipGuard $faces): RedirectResponse
    {
        abort_unless($student->isStudent(), 404);
        abort_unless($request->user()?->canMutateAsAdmin(), 403);
        $input = $request->validate([
            'twin_student_number' => ['required', 'string', 'max:32'],
            'twins_verified' => ['required', 'accepted'],
        ]);

        $twin = User::where('role', 'student')->where('student_number', trim($input['twin_student_number']))->first();
        if (!$twin || $twin->is($student)) {
            throw ValidationException::withMessages(['twin_student_number' => $twin
                ? 'Enter the other twin\'s student number, not this student\'s.'
                : 'No student has this student number.']);
        }
        $twins->link($student, $twin, $request->user());
        $faces->prepareFace((int) $student->id);
        $faces->prepareFace((int) $twin->id);

        return back()->with('success', "{$student->name} and {$twin->name} are confirmed as twins. Both can now register their face.");
    }

    public function destroy(Request $request, User $student, User $twin, FaceTwinService $twins): RedirectResponse
    {
        abort_unless($student->isStudent(), 404);
        abort_unless($request->user()?->canMutateAsAdmin(), 403);

        return $twins->unlink($student, $twin, $request->user())
            ? back()->with('success', 'Twin confirmation removed.')
            : back()->with('error', 'Both twins have a face registered. Withdraw camera consent for one of them first, which deletes that face.');
    }
}
