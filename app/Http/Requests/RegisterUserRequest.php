<?php

namespace App\Http\Requests;

use App\Rules\ValidStudentId;
use App\Services\OtpService;
use App\Models\Section;
use Illuminate\Foundation\Http\FormRequest;

class RegisterUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Construct the full name server-side from individual name parts
     * so we don't rely on JavaScript to populate the hidden 'name' field.
     */
    protected function prepareForValidation(): void
    {
        // Unconditionally enforce role on admin creation routes so forged role inputs cannot skip validation
        if ($this->routeIs('admin.student.store')) {
            $this->merge(['role' => 'student']);
        } elseif ($this->routeIs('admin.teacher.store')) {
            $this->merge(['role' => 'teacher']);
        }

        if ($this->filled('email') && is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim((string) $this->input('email')))]);
        }

        foreach (['employee_id', 'department', 'position', 'specialization'] as $teacherField) {
            if ($this->filled($teacherField) && is_string($this->input($teacherField))) {
                $this->merge([$teacherField => trim((string) $this->input($teacherField))]);
            }
        }

        if (is_string($this->input('first_name')) && is_string($this->input('surname'))) {
            $name = trim($this->first_name);
            $middleName = is_string($this->middle_name) ? trim($this->middle_name) : '';
            if (!$this->boolean('no_middle_name') && $middleName !== '' && strtoupper($middleName) !== 'N/A') {
                $name .= ' ' . $middleName;
            }
            $name .= ' ' . trim($this->surname);
            $this->merge(['name' => $name]);
        }

        // Automatically set student course to BSCS if student role
        if ($this->input('role') === 'student' || $this->role === 'student' || $this->routeIs('admin.student.store')) {
            $this->merge([
                // Public self-registration only offers BSCS. Do not trust a
                // client-edited hidden field to select another course.
                'course' => $this->routeIs('register.submit')
                    ? 'BSCS'
                    : ($this->input('course') ?: 'BSCS'),
            ]);
            if ($this->filled('student_number') && is_string($this->input('student_number'))) {
                $this->merge([
                    'student_number' => trim($this->input('student_number')),
                ]);
            }
        }
    }

    public function rules(): array
    {
        $rules = [
            'name'           => 'required|string|max:255',
            'first_name'     => 'sometimes|string|max:100',
            'middle_name'    => 'nullable|string|max:100',
            'no_middle_name' => 'nullable|boolean',
            'surname'        => 'sometimes|string|max:100',
            'email'          => [
                'required',
                'string',
                'email',
                'unique:users,email',
                function ($attribute, $value, $fail) {
                    if (!OtpService::isValidGmailFormat(is_string($value) ? $value : '')) {
                        $fail('The email must be a valid Gmail address (e.g., username@gmail.com).');
                    }
                },
            ],
            'password'       => ['required', strong_password_rule(), 'confirmed'],
            'phone'          => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s()]{7,20}$/', 'unique:users,phone'],
        ];

        // Strict role validation based on the route
        if ($this->routeIs('admin.teacher.store')) {
            $rules['role'] = 'required|in:teacher';
        } elseif ($this->routeIs('admin.student.store')) {
            $rules['role'] = 'required|in:student';
        } else {
            $rules['role'] = 'required|in:student,parent,teacher';
        }

        if ($this->role === 'student') {
            $studentNumberRequirement = $this->routeIs('register.submit') ? 'required' : 'nullable';
            $rules['student_number'] = [$studentNumberRequirement, 'string', 'max:7', new ValidStudentId(), 'unique:users,student_number'];
            $rules['course']         = 'nullable|string';
            $rules['year_level']     = 'required|integer|between:1,4';
            $rules['semester']       = 'required|in:1,2,Summer';

            if ($this->routeIs('admin.student.store')) {
                $rules['section_id'] = 'required|integer|exists:sections,id';
            }

        } elseif ($this->role === 'teacher') {
            $employeeIdRequirement = $this->routeIs('register.submit') ? 'required' : 'nullable';
            $rules['employee_id']    = [$employeeIdRequirement, 'string', 'max:50', 'unique:users,employee_id'];
            $rules['department']     = 'nullable|string|max:255';
            $rules['position']       = 'nullable|string|max:255';
            $rules['specialization'] = 'nullable|string|max:500';

            if ($this->department === 'Other' && $this->has('custom_department')) {
                $rules['custom_department'] = 'required|string|max:255';
            }
        }

        if (!$this->routeIs('admin.*')) {
            $rules['terms'] = 'accepted';
        }

        return $rules;
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->routeIs('admin.student.store') && $this->role === 'student' && $this->filled('section_id') && $this->filled('year_level')
                && is_scalar($this->input('section_id')) && is_scalar($this->input('year_level')) && is_scalar($this->input('course') ?: 'BSCS')) {
                $section = Section::with('course')->find($this->input('section_id'));
                $courseCode = trim((string) ($this->input('course') ?: 'BSCS'));

                if (!$section
                    || (string) $section->year_level !== (string) $this->input('year_level')
                    || strcasecmp(trim((string) $section->course?->code), $courseCode) !== 0) {
                    $validator->errors()->add('section_id', 'Choose a section that matches your course and year level.');
                }
            }

            $email = is_string($this->input('email')) ? strtolower(trim($this->input('email'))) : '';
            if ($email === '') {
                return;
            }

            if ($this->routeIs('register.submit') || $this->is('register') || $this->routeIs('register') || ($this->isMethod('post') && trim($this->path(), '/') === 'register')) {
                $verifiedEmail = strtolower(trim((string) session('reg_email_verified', '')));
                if (!$verifiedEmail || $verifiedEmail !== $email) {
                    $validator->errors()->add(
                        'email',
                        'This email address is unverified. Please verify your email with the verification code before completing registration.'
                    );
                }
            } elseif ($this->routeIs('admin.student.store') || $this->is('admin/student') || ($this->isMethod('post') && trim($this->path(), '/') === 'admin/student')) {
                $verifiedEmail = strtolower(trim((string) session('admin_reg_email_verified', '')));
                if (!$verifiedEmail || $verifiedEmail !== $email) {
                    $validator->errors()->add(
                        'email',
                        'This email address is unverified. Please verify the student\'s email with the verification code before adding the student.'
                    );
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'terms.accepted'        => 'You must read and agree to the Privacy Notice and Terms & Conditions to create an account.',
            'student_number.unique' => 'This Student ID is already registered to an account.',
            'student_number.required' => 'Please enter your official school Student ID.',
            'student_number.max'    => 'The Student ID may not be greater than 7 characters.',
            'student_number.valid_student_id' => 'Enter a valid 7-digit Student ID issued by your school.',
            'section_id.required' => 'Please choose your assigned class section.',
            'section_id.exists' => 'Choose an active class section from the list.',
            'email.required'        => 'Please enter your Gmail address.',
            'email.email'           => 'Please enter a valid Gmail address (e.g., username@gmail.com).',
            'email.unique'          => 'This Gmail address is already registered. Please sign in or use another email.',
        ];
    }
}
