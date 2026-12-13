<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSubjectRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->canMutateAsAdmin() ?? false;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];
        if (is_string($this->input('code'))) {
            $merged['code'] = strtoupper(trim($this->input('code')));
        }
        $rawSem = $this->input('semester');
        if (is_scalar($rawSem)) {
            $normalized = match (strtolower(trim((string) $rawSem))) {
                '1', '1st', '1st semester', 'first', 'first semester' => 1,
                '2', '2nd', '2nd semester', 'second', 'second semester' => 2,
                '3', 'summer', 'midyear', 'summer term' => 3,
                default => $rawSem,
            };
            $merged['semester'] = $normalized;
        }
        if ($merged !== []) {
            $this->merge($merged);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $allowedCourses = \App\Models\Course::query()
            ->pluck('code')
            ->merge(['BSCS', 'BSIT', 'BSIS'])
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'code'       => 'required|string|max:50|unique:subjects,code',
            'name'       => 'required|string|max:255',
            'year_level' => 'required|integer|between:1,5',
            'semester'   => 'required|integer|in:1,2,3',
            'course'     => ['nullable', 'string', 'max:50', Rule::in($allowedCourses)], // for Admin
            'units'      => 'nullable|integer|min:1|max:6',
            'days'       => 'nullable|string|max:30',
            'start_time' => 'nullable|date_format:H:i',
            'end_time'   => 'nullable|date_format:H:i|after_or_equal:start_time',
            'instructor_id' => ['nullable', Rule::exists('users', 'id')->where('role', 'teacher')->whereNull('deleted_at')->where(fn ($q) => $q->where('is_active', true)->orWhereNull('is_active'))],
            'section'    => 'nullable|string|max:50',
        ];
    }
}
