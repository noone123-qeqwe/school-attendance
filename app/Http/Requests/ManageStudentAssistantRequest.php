<?php

namespace App\Http\Requests;

use App\Models\ClassStudentAssistant;
use App\Models\Subject;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ManageStudentAssistantRequest extends FormRequest
{
    public function authorize(): bool
    {
        $subject = $this->route('subject') ?? Subject::where('code', $this->route('subjectCode'))->first();

        return $subject instanceof Subject
            && ($this->user()?->can('manageAssignments', [ClassStudentAssistant::class, $subject]) ?? false);
    }

    public function rules(): array
    {
        return match ($this->method()) {
            'DELETE' => [],
            'PATCH' => ['can_submit_attendance' => ['required', 'boolean']],
            default => [
                'student_id' => [
                    'required',
                    'integer',
                    Rule::exists('users', 'id')->where(fn ($query) => $query
                        ->where('role', 'student')
                        ->where(fn ($active) => $active->where('is_active', true)->orWhereNull('is_active'))
                        ->where('student_registration_pending', false)
                        ->whereNull('deleted_at')),
                ],
                'starts_at' => ['required', 'date_format:Y-m-d', 'after_or_equal:' . now()->toDateString()],
                'expires_at' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_at', 'before_or_equal:' . now()->addYear()->toDateString()],
                'can_submit_attendance' => ['sometimes', 'boolean'],
            ],
        };
    }
}
