<?php

/**
 * Fills the isolated load test database with made-up people, classes and attendance.
 *
 *   php seed.php seed     once, on an empty migrated database
 *   php seed.php prepare  before every run: opens the classes for now, clears today's attendance and
 *                         writes users.json for k6
 *   php seed.php verify   after a run: looks for lost, doubled or wrong records
 *
 * It refuses to run anywhere but the load test database. Every name, number and key here is invented.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (config('database.connections.mysql.host') !== 'loadtest-db' || DB::connection()->getDatabaseName() !== 'loadtest') {
    fwrite(STDERR, "Refused: this is not the load test database.\n");
    exit(1);
}

const STUDENTS = 4000;
const PER_SECTION = 40;
const TEACHERS = 110;
const PARENTS = 1000;
const ADMINS = 20;
const SUBJECTS_PER_SECTION = 6;
const WEEKS = 8;
const LAT = 12.371487;
const LNG = 123.619190;
const OUT = '/data';

$password = App\Services\TestDataService::LOCAL_PASSWORD;
$now = now('Asia/Manila');
$b64 = fn (string $raw) => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
$insert = function (string $table, array $rows, int $size = 500): void {
    foreach (array_chunk($rows, $size) as $chunk) {
        DB::table($table)->insert($chunk);
    }
};
$sections = intdiv(STUDENTS, PER_SECTION);
$sectionName = fn (int $s) => 'BSIT '.(1 + $s % 4).'-'.($s + 1);
$credential = fn (int $i) => rtrim(strtr(base64_encode(hash('sha256', "load-credential-$i", true)), '+/', '-_'), '=');
$deviceKey = fn (int $i) => 'load-device-'.hash('sha256', "load-device-$i");

$command = $argv[1] ?? '';

if ($command === 'seed') {
    if (DB::table('users')->where('email', 'like', '%@load.test')->exists()) {
        exit("Already seeded.\n");
    }
    $t = microtime(true);
    DB::disableQueryLog();
    $hash = Hash::make($password);
    $stamp = ['created_at' => '2026-08-01 08:00:00', 'updated_at' => '2026-08-01 08:00:00'];   // before the term, so every class counts

    DB::table('academic_years')->update(['is_current' => 0]);
    $term = DB::table('academic_years')->insertGetId(['name' => 'Load Test', 'start_date' => $now->copy()->subWeeks(WEEKS + 2)->toDateString(),
        'end_date' => $now->copy()->addWeeks(12)->toDateString(), 'is_current' => 1, 'semester' => 1] + $stamp);

    $person = fn (string $role, int $i, array $more) => $more + ['name' => ucfirst($role).' Load '.$i, 'email' => "$role$i@load.test", 'password' => $hash,
        'role' => $role, 'is_active' => 1, 'must_change_password' => 0, 'email_verified_at' => $now, 'student_registration_pending' => 0,
        'teacher_registration_pending' => 0, 'notification_preferences' => json_encode(['in_app' => true, 'email' => false, 'email_notifications' => false, 'sms' => false]),
        'admin_sub_role' => null, 'student_number' => null, 'employee_id' => null, 'course' => null, 'year_level' => null, 'semester' => null, 'section' => null, 'department' => null] + $stamp;
    $rows = [];
    for ($i = 1; $i <= ADMINS; $i++) $rows[] = $person('admin', $i, ['admin_sub_role' => App\Models\User::ADMIN_SUB_ROLE_FULL, 'employee_id' => sprintf('LA%05d', $i)]);
    for ($i = 1; $i <= TEACHERS; $i++) $rows[] = $person('teacher', $i, ['employee_id' => sprintf('LT%05d', $i), 'department' => 'Information Technology']);
    for ($i = 1; $i <= PARENTS; $i++) $rows[] = $person('parent', $i, []);
    for ($i = 0; $i < STUDENTS; $i++) {
        $s = intdiv($i, PER_SECTION);
        $rows[] = $person('student', $i + 1, ['student_number' => sprintf('%07d', 9000001 + $i), 'course' => 'BSIT',
            'year_level' => (string) (1 + $s % 4), 'semester' => '1', 'section' => $sectionName($s)]);
    }
    $insert('users', $rows);
    $id = DB::table('users')->where('email', 'like', '%@load.test')->pluck('id', 'email');

    $dept = DB::table('departments')->insertGetId(['name' => 'Load Department', 'code' => 'LOAD'] + $stamp);
    $course = DB::table('courses')->where('code', 'BSIT')->value('id')
        ?? DB::table('courses')->insertGetId(['department_id' => $dept, 'name' => 'BS Information Technology', 'code' => 'BSIT'] + $stamp);
    $days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    $classes = $meetings = $slots = $enroll = [];
    for ($s = 0; $s < $sections; $s++) {
        $section = DB::table('sections')->insertGetId(['course_id' => $course, 'name' => $sectionName($s), 'year_level' => 1 + $s % 4] + $stamp);
        for ($k = 0; $k < SUBJECTS_PER_SECTION; $k++) {
            // Class 0 of a section is the one that runs during the test, so every teacher has one at most.
            $teacher = 1 + ($k === 0 ? $s : ($s * 5 + $k * 7) % TEACHERS);
            $code = sprintf('LT%d%02d-%d', 1 + $s % 4, $k, $s + 1);
            $subject = DB::table('subjects')->insertGetId(['code' => $code, 'name' => "Load Subject $k", 'course' => 'BSIT', 'year_level' => 1 + $s % 4,
                'semester' => '1', 'academic_year_id' => $term, 'section' => $sectionName($s), 'units' => 3, 'instructor' => "Teacher Load $teacher",
                'instructor_id' => $id["teacher$teacher@load.test"]] + $stamp);
            $day = $days[($k + $s) % 6];
            $from = sprintf('%02d:00:00', 7 + ($s + $k) % 10);
            $to = sprintf('%02d:30:00', 8 + ($s + $k) % 10);
            $slots[] = ['subject_id' => $subject, 'day' => $day, 'start_time' => $from, 'end_time' => $to, 'room' => "Room $s"] + $stamp;
            $meetings[] = ['subject_id' => $subject, 'teacher_id' => $id["teacher$teacher@load.test"], 'section_id' => $section, 'day_of_week' => $day,
                'start_time' => $from, 'end_time' => $to, 'room' => "Room $s"] + $stamp;
            $classes[$s][] = [$subject, $code, $day, $from, "Load Subject $k"];
            for ($p = 0; $p < PER_SECTION; $p++) {
                $enroll[] = ['user_id' => $id['student'.($s * PER_SECTION + $p + 1).'@load.test'], 'subject_id' => $subject] + $stamp;
            }
        }
    }
    $insert('schedules', $slots);
    $insert('class_schedules', $meetings);
    $insert('enrollments', $enroll, 2000);

    $pem = openssl_pkey_get_details(openssl_pkey_get_private(file_get_contents(OUT.'/device-key.pem')))['key'];
    $bind = $keys = $family = [];
    $devices = app(App\Services\DeviceBindingService::class);
    for ($i = 1; $i <= STUDENTS; $i++) {
        $user = $id["student$i@load.test"];
        $bind[] = ['user_id' => $user, 'device_hash' => $devices->hashDeviceKey($deviceKey($i)), 'device_name' => 'Load phone', 'last_seen_at' => $now] + $stamp;
        $keys[] = ['user_id' => $user, 'credential_id' => $credential($i), 'public_key' => $pem, 'sign_count' => 0, 'device_name' => 'Load phone',
            'transports' => '["internal"]', 'device_identifier' => hash('sha256', $credential($i)), 'status' => 'active', 'registered_at' => $now, 'consent_given_at' => $now] + $stamp;
    }
    for ($i = 1; $i <= PARENTS; $i++) {
        foreach ($i % 4 === 0 ? [$i, $i + PARENTS] : [$i] as $child) {
            $family[] = ['parent_id' => $id["parent$i@load.test"], 'student_id' => $id["student$child@load.test"]] + $stamp;
        }
    }
    $insert('device_bindings', $bind);
    $insert('biometric_credentials', $keys);
    $insert('parent_student', $family);

    $rows = [];
    for ($s = 0; $s < $sections; $s++) {
        foreach ($classes[$s] as [$subject, $code, $day, $from, $name]) {
            for ($w = 1; $w <= WEEKS; $w++) {
                $date = $now->copy()->previous($day)->subWeeks($w - 1)->toDateString();
                for ($p = 0; $p < PER_SECTION; $p++) {
                    $status = match (($p + $w + $subject) % 12) { 0 => 'Absent', 1, 2 => 'Late', default => 'Present' };
                    $rows[] = ['user_id' => $id['student'.($s * PER_SECTION + $p + 1).'@load.test'], 'subject_id' => $subject, 'subject_code' => $code, 'subject_name' => $name,
                        'class' => $sectionName($s), 'academic_year_id' => $term, 'date' => $date, 'status' => $status, 'time_in' => $status === 'Absent' ? null : $from,
                        'method' => 'manual', 'excused' => 0, 'created_at' => "$date $from", 'updated_at' => "$date $from"];
                }
            }
        }
        if (count($rows) > 15000) { $insert('attendances', $rows, 1500); $rows = []; }
    }
    $insert('attendances', $rows, 1500);

    $rows = [];
    foreach ($id as $email => $user) {
        for ($n = 0; $n < 5; $n++) $rows[] = ['user_id' => $user, 'type' => 'announcement', 'message' => "Load test note $n", 'is_read' => $n > 1 ? 1 : 0] + $stamp;
    }
    $insert('notifications', $rows, 2000);

    foreach (['gps_radius' => '25', 'gps_lat' => (string) LAT, 'gps_lng' => (string) LNG, 'feature.gps_verification' => '1', 'enforce_device_binding' => '1',
        'require_biometric' => '1', 'anti_proxy_device_check' => '1', 'late_threshold' => '15'] as $key => $value) {
        DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $value] + $stamp);
    }
    foreach (['users', 'subjects', 'enrollments', 'attendances', 'notifications'] as $table) echo $table, ' ', DB::table($table)->count(), "\n";
    printf("Seeded in %.0f s\n", microtime(true) - $t);
    exit;
}

if ($command === 'prepare') {
    $minutes = (int) ($argv[2] ?? 120);
    $running = DB::table('subjects')->where('code', 'like', 'LT_00-%')->pluck('id');
    $today = $now->toDateString();
    foreach (['attendance_qr_tokens', 'attendance_sessions', 'sessions', 'jobs', 'failed_jobs', 'authentication_logs', 'otps', 'activity_log'] as $table) {
        if (Schema::hasTable($table)) { DB::table($table)->delete(); }
    }
    DB::table('attendances')->where('date', $today)->delete();
    DB::table('notifications')->where('type', '!=', 'announcement')->delete();
    DB::table('announcements')->delete();
    DB::table('attendances')->where('excused', 1)->update(['excused' => 0]);   // excuses approved by an earlier run
    DB::table('excuse_submissions')->delete();
    DB::table('departments')->where('code', 'like', 'K6%')->delete();
    DB::table('biometric_credentials')->update(['sign_count' => 0]);
    $slot = ['start_time' => $now->copy()->subMinutes(5)->format('H:i:00'),
        'end_time' => ($end = $now->copy()->addMinutes($minutes))->isSameDay($now) ? $end->format('H:i:00') : '23:59:00'];
    DB::table('schedules')->whereIn('subject_id', $running)->update(['day' => $now->format('l')] + $slot);
    DB::table('class_schedules')->whereIn('subject_id', $running)->update(['day_of_week' => $now->format('l')] + $slot);

    // Nobody went to the other classes of today, so the absence job would write thousands of records in the
    // middle of a run. A class added today is left alone by it. The job is measured on its own.
    foreach (['schedules' => 'day', 'class_schedules' => 'day_of_week'] as $table => $day) {
        DB::table($table)->update(['created_at' => '2026-08-01 08:00:00']);
        if (!in_array('whole-day', $argv, true)) {
            DB::table($table)->where($day, $now->format('l'))->whereNotIn('subject_id', $running)->update(['created_at' => $now]);
        }
    }

    $users = ['password' => $password, 'lat' => LAT, 'lng' => LNG, 'perSection' => PER_SECTION, 'admin' => [], 'teacher' => [], 'parent' => [], 'student' => []];
    $codes = DB::table('subjects')->whereIn('id', $running)->get(['id', 'code', 'instructor_id'])->keyBy('instructor_id');
    $children = DB::table('parent_student')->pluck('student_id', 'parent_id');
    $absences = DB::table('attendances')->where('status', 'Absent')->whereIn('user_id', $children)->pluck('id', 'user_id');
    $reviewer = DB::table('attendances')->join('subjects', 'subjects.id', '=', 'attendances.subject_id')->join('users', 'users.id', '=', 'subjects.instructor_id')
        ->whereIn('attendances.id', $absences)->pluck('users.employee_id', 'attendances.id');
    foreach (DB::table('users')->where('email', 'like', '%@load.test')->orderBy('id')->get(['id', 'email', 'role', 'student_number', 'employee_id']) as $u) {
        $n = (int) preg_replace('/\D/', '', strstr($u->email, '@', true));
        $users[$u->role][] = match ($u->role) {
            // The code an admin would read in the email. It is checked by the real second step.
            'admin' => [$u->email, tap(App\Models\Otp::generate($u->id, 'admin_login'), fn ($otp) => DB::table('otps')->where('id', $otp->id)->update(['expires_at' => $now->copy()->addHours(3)]))->code],
            'teacher' => [$u->employee_id, $codes[$u->id]->code ?? null, $codes[$u->id]->id ?? null],
            'parent' => [$u->email, $children[$u->id], $absences[$children[$u->id]] ?? null, $reviewer[$absences[$children[$u->id]] ?? 0] ?? null],
            default => [$u->student_number, $credential($n), $deviceKey($n), $u->id],
        };
    }
    file_put_contents(OUT.'/users.json', json_encode($users));
    Illuminate\Support\Facades\Artisan::call('cache:clear');
    echo "Ready: classes run {$slot['start_time']} to {$slot['end_time']}\n";
    exit;
}

if ($command === 'verify') {
    $today = $now->toDateString();
    $one = fn (string $sql, array $with = []) => (int) (array_values((array) DB::selectOne($sql, $with))[0] ?? 0);
    $report = [
        'attendance_today' => $one('select count(*) from attendances where date = ?', [$today]),
        'checked_in_today' => $one("select count(*) from attendances where date = ? and status in ('Present','Late')", [$today]),
        'doubled_attendance' => $one('select count(*) from (select 1 from attendances where deleted_at is null group by user_id, subject_id, date having count(*) > 1) x'),
        'attendance_in_wrong_class' => $one('select count(*) from attendances a left join enrollments e on e.user_id = a.user_id and e.subject_id = a.subject_id where a.date = ? and e.id is null', [$today]),
        'attendance_in_wrong_session' => $one('select count(*) from attendances a join attendance_sessions s on s.id = a.session_id where a.date = ? and s.subject_code <> a.subject_code', [$today]),
        'checkins_without_session' => $one("select count(*) from attendances where date = ? and method in ('qr','code','fingerprint','webauthn','face') and session_id is null", [$today]),
        'classes_with_two_open_sessions' => $one('select count(*) from (select 1 from attendance_sessions where active = 1 group by subject_code having count(*) > 1) x'),
        'open_sessions' => $one('select count(*) from attendance_sessions where active = 1'),
        'signed_fingerprints' => $one("select count(*) from authentication_logs where authentication_method = 'webauthn_attendance' and authentication_status = 'success'"),
        'fingerprints_without_attendance' => $one("select count(*) from (select distinct user_id from authentication_logs where authentication_method = 'webauthn_attendance' and authentication_status = 'success') l left join attendances a on a.user_id = l.user_id and a.date = ? and a.status in ('Present','Late') where a.id is null", [$today]),
        'parent_checkin_alerts' => $one("select count(*) from notifications where type = 'checkin'"),
        'doubled_parent_alerts' => $one("select count(*) from (select 1 from notifications where type = 'checkin' group by user_id, related_user_id, subject_code having count(*) > 1) x"),
        'excuses' => $one('select count(*) from excuse_submissions'),
        'doubled_excuses' => $one('select count(*) from (select 1 from excuse_submissions group by attendance_id having count(*) > 1) x'),
        'k6_departments' => $one("select count(*) from departments where code like 'K6%'"),
        'jobs_waiting' => $one('select count(*) from jobs'),
        'jobs_failed' => $one('select count(*) from failed_jobs'),
        'history_rows' => $one('select count(*) from attendances where date < ?', [$today]),
    ];
    echo json_encode($report, JSON_PRETTY_PRINT), "\n";
    exit;
}
fwrite(STDERR, "Use: seed, prepare or verify\n");
exit(1);
