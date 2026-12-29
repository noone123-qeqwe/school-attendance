<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A phone number is also a sign-in name, so it must look like one and must not belong to, or be the ID of, someone else. */
class AccountPhone implements ValidationRule
{
    public function __construct(private readonly User $owner) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $phone = is_scalar($value) ? trim((string) $value) : '';
        if ($phone === '' || $phone === trim((string) $this->owner->phone)) {
            return;
        }
        if (!preg_match('/^[0-9+\-\s()]{7,20}$/', $phone)) {
            $fail('Enter a valid phone number, such as 0917 123 4567.');

            return;
        }

        $digits = (string) preg_replace('/\D/', '', $phone);
        // A family may share one phone.
        $family = $this->owner->parents()->pluck('users.id')->merge($this->owner->children()->pluck('users.id'));
        $taken = User::withTrashed()->whereKeyNot($this->owner->getKey())
            ->where(fn ($query) => $query
                ->where(fn ($same) => $same->whereNotIn('id', $family)
                    ->whereIn('phone', array_unique([$phone, $digits, ...User::getPhoneVariants($phone)])))
                ->orWhereIn('student_number', [$phone, $digits])
                ->orWhereIn('employee_id', [$phone, $digits]))
            ->exists();
        if ($taken) {
            $fail('This phone number is already used by another account.');
        }
    }
}
