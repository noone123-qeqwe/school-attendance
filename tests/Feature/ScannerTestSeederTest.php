<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Subject;
use App\Models\User;
use Database\Seeders\ScannerTestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScannerTestSeederTest extends TestCase
{
    use RefreshDatabase;

    private function asPersonalSession(User $user): self
    {
        $this->flushSession();

        return $this->actingAs($user)->withSession([
            'device_usage' => [
                'mode'             => 'personal',
                'authenticated_at' => now()->timestamp,
                'last_activity'    => now()->timestamp,
                'prompt'           => false,
                'remember'         => false,
            ],
        ]);
    }

    public function test_scanner_test_seeder_is_idempotent_and_enrolls_student_under_teacher(): void
    {
        $this->seed(ScannerTestSeeder::class);
        $this->seed(ScannerTestSeeder::class);

        $teacher = User::findByIdentifier(ScannerTestSeeder::TEACHER_EMPLOYEE_ID);
        $student = User::findByIdentifier(ScannerTestSeeder::STUDENT_NUMBER);

        $this->assertNotNull($teacher);
        $this->assertTrue($teacher->isTeacher());
        $this->assertSame('Jovelyn Patalinghug', $teacher->name);

        $this->assertNotNull($student);
        $this->assertTrue($student->isStudent());
        $this->assertSame('0703250', $student->student_number);

        $scanSubject = Subject::with('schedules')->where('code', 'SCAN101')->first();
        $this->assertNotNull($scanSubject);
        $this->assertSame((int) $teacher->id, (int) $scanSubject->instructor_id);
        $this->assertTrue($scanSubject->hasStudent($student));
        $this->assertCount(7, $scanSubject->schedules);

        // Today must have no pre-existing attendance rows so scanner testing works immediately.
        $todayCount = Attendance::where('user_id', $student->id)
            ->whereDate('date', now('Asia/Manila')->toDateString())
            ->count();
        $this->assertSame(0, $todayCount);
    }

    public function test_teacher_jovelyn_and_student_0703250_can_complete_qr_and_pin_scanner_flow(): void
    {
        $this->seed(ScannerTestSeeder::class);

        // 1. Both accounts can sign in using their short identifiers
        $this->post('/login', [
            'identifier' => 'jovelyn',
            'password'   => ScannerTestSeeder::TEACHER_PASSWORD,
        ])->assertRedirect(route('teacher.dashboard'));

        $this->post('/logout');

        $this->post('/login', [
            'identifier' => '0703250',
            'password'   => ScannerTestSeeder::STUDENT_PASSWORD,
        ])->assertRedirect(route('home'));

        $teacher = User::findByIdentifier('jovelyn');
        $student = User::findByIdentifier('0703250');

        // 2. Teacher opens QR page and starts live session for SCAN101
        $this->asPersonalSession($teacher)
            ->get(route('teacher.qr', 'SCAN101'))
            ->assertOk();

        $startQr = $this->asPersonalSession($teacher)
            ->postJson(route('teacher.qr.start'), [
                'subject_code'  => 'SCAN101',
                'radius_meters' => 0,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->json();

        $this->assertNotEmpty($startQr['scan_url']);
        $this->assertNotEmpty($startQr['session_code']);

        // 3. Student opens scanner page and scans the live QR URL
        $this->asPersonalSession($student)
            ->get(route('mobile.scan'))
            ->assertOk();

        $scanResponse = $this->asPersonalSession($student)
            ->postJson(route('qr.scan.direct'), [
                'token' => $startQr['scan_url'],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('already_clocked_in', false)
            ->assertJsonPath('subject_code', 'SCAN101')
            ->json();

        $this->assertContains($scanResponse['status'], ['Present', 'Late']);

        $this->assertDatabaseHas('attendances', [
            'user_id'      => $student->id,
            'subject_code' => 'SCAN101',
            'date'         => now('Asia/Manila')->toDateString(),
            'method'       => 'qr',
        ]);

        // 4. Teacher live clock-ins reflects student 0703250 immediately
        $clockIns = $this->asPersonalSession($teacher)
            ->getJson(route('teacher.qr.clockins', ['session_id' => $startQr['session_id']]))
            ->assertOk()
            ->assertJsonPath('stats.total_students', 3)
            ->assertJsonPath('stats.clocked_in', 1)
            ->json();

        $studentRow = collect($clockIns['clockins'] ?? [])
            ->firstWhere('student_number', '0703250');
        $this->assertNotNull($studentRow);
        $this->assertContains($studentRow['status'] ?? null, ['Present', 'Late']);

        // 5. Verify 6-digit PIN scanner mode on THS103
        $startPin = $this->asPersonalSession($teacher)
            ->postJson(route('teacher.qr.start'), [
                'subject_code'  => 'THS103',
                'radius_meters' => 0,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->json();

        $this->asPersonalSession($student)
            ->postJson(route('qr.scan.process'), [
                'code'   => $startPin['session_code'],
                'method' => 'code',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('already_clocked_in', false)
            ->assertJsonPath('subject_code', 'THS103');

        $this->assertDatabaseHas('attendances', [
            'user_id'      => $student->id,
            'subject_code' => 'THS103',
            'date'         => now('Asia/Manila')->toDateString(),
            'method'       => 'code',
        ]);
    }
}
