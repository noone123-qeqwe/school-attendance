<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class UserService
{
    /**
     * Create a new student.
     */
    public function createStudent(array $data)
    {
        $studentNumber = !empty($data['student_number'])
            ? trim($data['student_number'])
            : User::generateStudentNumber();

        $rawSem = strtolower(trim((string) ($data['semester'] ?? '')));
        $semester = match ($rawSem) {
            '1', '1st', '1st semester' => '1',
            '2', '2nd', '2nd semester' => '2',
            '3', 'summer', 'summer term' => 'Summer',
            default => (string) ((int) ($data['semester'] ?? 1)),
        };

        return User::forceCreate([
            'name' => trim($data['name']),
            'student_number' => $studentNumber,
            'course' => !empty($data['course']) ? $data['course'] : 'BSCS',
            'year_level' => (int) $data['year_level'],
            'semester' => $semester,
            'email' => strtolower(trim($data['email'])),
            'password' => Hash::make($data['password']),
            'role' => 'student',
            'email_verified_at' => now(),
        ]);
    }
}
