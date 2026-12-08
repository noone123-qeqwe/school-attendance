<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendWarningRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->canMutateAsAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'subject_code' => 'required|string|max:50',
            'type'         => 'required|in:warning_2,warning_3,warning_consecutive_3,custom',
            'message'      => 'nullable|string|max:500',
        ];
    }
}
