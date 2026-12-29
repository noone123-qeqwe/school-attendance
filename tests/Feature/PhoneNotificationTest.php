<?php

namespace Tests\Feature;

use App\Jobs\SendNewPhoneAlerts;
use App\Models\AuthorizedLoginDevice;
use App\Models\Notification;
use App\Models\PhoneNotificationDevice;
use App\Models\User;
use App\Services\PhoneNotifications\PhoneNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** Alerts on phones with the installed Android app. */
class PhoneNotificationTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    private const APP = 'Mozilla/5.0 (Linux; Android 15) SmartAttendanceApp/9.1.28 (Android Native)';

    private static string $privateKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'phone_notifications.service_account' => json_encode([
                'project_id' => 'school-test', 'client_email' => 'push@school-test.example', 'private_key' => self::privateKey(),
            ]),
            'phone_notifications.android' => base64_encode((string) json_encode([
                'project_info' => ['project_id' => 'school-test', 'project_number' => '123456789'],
                'client' => [[
                    'client_info' => ['mobilesdk_app_id' => '1:123456789:android:abc', 'android_client_info' => ['package_name' => 'com.school.attendance']],
                    'api_key' => [['current_key' => 'public-app-key']],
                ]],
            ])),
        ]);
        Cache::flush();
        Queue::fake([SendNewPhoneAlerts::class]);
    }

    private static function privateKey(): string
    {
        if (self::$privateKey === '') {
            // PHP on Windows does not find an OpenSSL config by itself.
            $config = tempnam(sys_get_temp_dir(), 'ssl');
            file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n");
            $options = ['private_key_bits' => 2048, 'config' => $config];
            openssl_pkey_export(openssl_pkey_new($options), $key, null, $options);
            unlink($config);
            self::$privateKey = $key;
        }

        return self::$privateKey;
    }

    private function fakeFirebase(int $status = 200, array $body = ['name' => 'sent']): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'firebase-access', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response($body, $status),
        ]);
    }

    private function loginDevice(User $user): string
    {
        return AuthorizedLoginDevice::unguarded(fn () => AuthorizedLoginDevice::create([
            'user_id' => $user->id, 'key_id' => Str::random(43), 'public_key' => 'x', 'label' => 'Phone', 'last_used_at' => now(),
        ]))->id;
    }

    private function onPhone(User $user, string $device, string $mode = 'personal'): static
    {
        return $this->actingAs($user)->withHeaders(['User-Agent' => self::APP])->withSession(['device_usage' => [
            'mode' => $mode, 'device_id' => $device, 'authenticated_at' => now()->timestamp, 'last_activity' => now()->timestamp,
        ]]);
    }

    private function phone(User $user, string $token = 'token-of-this-phone-0001'): PhoneNotificationDevice
    {
        $phone = PhoneNotificationDevice::create([
            'user_id' => $user->id, 'login_device_id' => $this->loginDevice($user), 'token' => $token, 'token_hash' => hash('sha256', $token),
        ]);
        DB::table('phone_notification_devices')->where('id', $phone->id)->update(['created_at' => now()->subHour()]);

        return $phone;
    }

    private function alert(User $user, string $type = 'absence_alert', string $message = 'Ana Reyes was absent in SDM.'): Notification
    {
        return Notification::create(['user_id' => $user->id, 'type' => $type, 'message' => $message]);
    }

    private function sendPending(): int
    {
        return app(PhoneNotificationService::class)->sendPending();
    }

    /** @return array<int, array<string, mixed>> */
    private function pushes(): array
    {
        return Http::recorded(fn (Sent $request) => str_contains($request->url(), 'fcm.googleapis.com'))
            ->map(fn (array $pair) => $pair[0]['message'])->values()->all();
    }

    public function test_the_app_registers_on_the_persons_own_phone_and_gets_a_first_notification(): void
    {
        $this->fakeFirebase();
        $student = $this->makeUser('student');
        $device = $this->loginDevice($student);

        $this->onPhone($student, $device)->get(route('settings'))->assertOk()
            ->assertSee('js/phone-notifications.js', false)->assertSee('public-app-key')
            ->assertDontSee('PRIVATE KEY')->assertDontSee('push@school-test.example');
        $this->onPhone($student, $device)->postJson(route('phone-notifications.store'), ['token' => 'token-of-this-phone-0001'])->assertOk();

        $phone = PhoneNotificationDevice::sole();
        $this->assertSame([$student->id, $device, 'token-of-this-phone-0001'], [$phone->user_id, $phone->login_device_id, $phone->token]);
        $this->assertStringNotContainsString('token-of-this-phone', (string) DB::table('phone_notification_devices')->value('token'));
        $this->assertSame('Notifications are on', $this->pushes()[0]['notification']['title']);

        // The next pages do not register again, and registering twice does not notify twice.
        $this->get(route('settings'))->assertOk()->assertDontSee('js/phone-notifications.js', false);
        $this->postJson(route('phone-notifications.store'), ['token' => 'token-of-this-phone-0001'])->assertOk();
        $this->assertCount(1, $this->pushes());
    }

    public function test_every_role_registers_from_its_own_pages(): void
    {
        foreach (['teacher' => 'teacher.dashboard', 'parent' => 'parent.dashboard', 'admin' => 'admin.dashboard'] as $role => $page) {
            $user = $role === 'admin' ? $this->makeAdmin() : $this->makeUser($role);
            $this->flushSession();
            $this->onPhone($user, $this->loginDevice($user))->get(route($page))->assertOk()->assertSee('js/phone-notifications.js', false);
        }
    }

    public function test_browsers_borrowed_phones_and_missing_settings_are_left_alone(): void
    {
        $this->fakeFirebase();
        $student = $this->makeUser('student');
        $device = $this->loginDevice($student);

        $this->onPhone($student, $device)->withHeaders(['User-Agent' => 'Mozilla/5.0 Chrome'])->get(route('settings'))
            ->assertOk()->assertDontSee('js/phone-notifications.js', false);
        $this->onPhone($student, $device, 'temporary')->postJson(route('phone-notifications.store'), ['token' => str_repeat('a', 30)])->assertStatus(409);

        config(['phone_notifications.android' => null]);
        $this->onPhone($student, $device)->get(route('settings'))->assertOk()->assertDontSee('js/phone-notifications.js', false);
        $this->onPhone($student, $device)->postJson(route('phone-notifications.store'), ['token' => str_repeat('a', 30)])->assertStatus(409);

        $this->assertSame(0, PhoneNotificationDevice::count());
        Http::assertNothingSent();
    }

    public function test_someone_elses_sign_in_cannot_be_used_to_register(): void
    {
        $this->fakeFirebase();
        $other = $this->loginDevice($this->makeUser('student'));
        $this->mock(\App\Services\DeviceUsageService::class)->shouldIgnoreMissing()->shouldReceive('expired')->andReturn(false);

        $response = $this->onPhone($this->makeUser('student'), $other)->postJson(route('phone-notifications.store'), ['token' => str_repeat('a', 30)]);

        $this->assertNotSame(200, $response->status());
        $this->assertSame(0, PhoneNotificationDevice::count());
    }

    public function test_a_new_alert_is_sent_once_with_its_details(): void
    {
        $this->fakeFirebase();
        $parent = $this->makeUser('parent');
        $this->phone($parent);
        $this->alert($parent);

        $this->assertSame(1, $this->sendPending());
        $this->assertSame(0, $this->sendPending());

        $push = $this->pushes();
        $this->assertCount(1, $push);
        $this->assertSame('Attendance alert', $push[0]['notification']['title']);
        $this->assertSame('Ana Reyes was absent in SDM.', $push[0]['notification']['body']);
        $this->assertSame('PRIVATE', $push[0]['android']['notification']['visibility']);
        $this->assertSame('attendance_alerts', $push[0]['android']['notification']['channel_id']);
        Http::assertSent(fn (Sent $request) => str_contains($request->url(), '/projects/school-test/') && $request->hasHeader('Authorization', 'Bearer firebase-access'));
    }

    public function test_alerts_saved_in_bulk_arrive_as_one_notification(): void
    {
        $this->fakeFirebase();
        $student = $this->makeUser('student');
        $this->phone($student);
        Notification::insert(array_map(fn ($n) => ['user_id' => $student->id, 'type' => 'announcement', 'message' => "News <b>{$n}</b>\n today",
            'created_at' => now(), 'updated_at' => now()], range(1, 6)));

        $this->sendPending();

        $this->assertCount(1, $this->pushes());
        $this->assertSame(['title' => '6 new alerts', 'body' => "• News 1 today\n• News 2 today\n• News 3 today\n• News 4 today\nand 2 more"],
            $this->pushes()[0]['notification']);
    }

    /** Starting a program is most of the work of a small server, so an empty minute must cost nothing. */
    public function test_the_scheduled_run_only_starts_when_an_alert_is_waiting(): void
    {
        $this->fakeFirebase();
        $starts = fn (): bool => collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->firstOrFail(fn ($event) => str_contains((string) $event->command, 'notifications:send-to-phones'))
            ->filtersPass($this->app);
        $student = $this->makeUser('student');
        $this->alert($this->makeUser('student'));
        $this->phone($student);
        $this->assertFalse($starts(), 'An alert of someone without the app does not start it.');

        $this->alert($student);
        $this->assertTrue($starts());

        $this->sendPending();
        $this->assertFalse($starts());
    }

    public function test_the_same_announcement_twice_is_shown_once_and_long_text_is_shortened(): void
    {
        $this->fakeFirebase();
        $student = $this->makeUser('student');
        $this->phone($student);
        $this->alert($student, 'announcement', str_repeat('ñ', 5000));
        $this->alert($student, 'announcement', str_repeat('ñ', 5000));

        $this->sendPending();

        $this->assertSame(['title' => 'New announcement', 'body' => str_repeat('ñ', 300).'…'], $this->pushes()[0]['notification']);
    }

    public function test_saving_an_alert_sends_it_within_seconds(): void
    {
        $this->fakeFirebase();
        $student = $this->makeUser('student');
        $this->phone($student);

        $this->alert($student, 'system_update', 'Version 9.2 is ready.');
        Notification::insert(['user_id' => $student->id, 'type' => 'announcement', 'message' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        // Reading alerts, or saving anything else, sends nothing.
        Notification::query()->update(['is_read' => false]);

        Queue::assertPushed(SendNewPhoneAlerts::class, 1);
        Queue::assertPushed(SendNewPhoneAlerts::class, fn ($job) => $job->afterCommit === true && $job->delay === 2);

        app()->call([new SendNewPhoneAlerts(), 'handle']);
        $this->assertSame("• Version 9.2 is ready.\n• x", $this->pushes()[0]['notification']['body']);
    }

    public function test_without_firebase_saving_an_alert_queues_nothing(): void
    {
        config(['phone_notifications.service_account' => null]);
        $this->alert($this->makeUser('student'));
        Queue::assertNotPushed(SendNewPhoneAlerts::class);
    }

    public function test_two_overlapping_runs_never_send_the_same_alert_twice(): void
    {
        $student = $this->makeUser('student');
        $this->phone($student);
        $first = $this->alert($student, 'announcement', 'First');
        $this->alert($student, 'announcement', 'Second');
        $this->fakeFirebase();
        // Another run marks the first alert after this one has read the list.
        $done = false;
        DB::listen(function ($query) use (&$done, $first) {
            if (!$done && str_contains($query->sql, 'phone_notification_devices" as "phone"')) {
                $done = true;
                DB::table('notifications')->where('id', $first->id)->update(['pushed_at' => now()]);
            }
        });

        $this->sendPending();

        $this->assertTrue($done);
        $this->assertSame(['title' => 'New announcement', 'body' => 'Second'], $this->pushes()[0]['notification']);
    }

    public function test_a_later_alert_does_not_replace_an_earlier_one(): void
    {
        $this->fakeFirebase();
        $student = $this->makeUser('student');
        $this->phone($student);
        $this->alert($student);
        $this->sendPending();
        $this->alert($student, 'holiday', 'No classes on Friday.');
        $this->sendPending();

        $this->assertCount(2, array_unique(array_map(fn ($push) => $push['android']['notification']['tag'], $this->pushes())));
    }

    public function test_security_alerts_keep_their_details_in_the_app(): void
    {
        $this->fakeFirebase();
        $admin = $this->makeAdmin();
        $this->phone($admin);
        $this->alert($admin, 'security_alert', 'Sign-in from 203.0.113.9');
        $this->sendPending();
        $this->assertSame(['title' => 'Security alert', 'body' => 'Open the app to see the details.'], $this->pushes()[0]['notification']);

        $this->alert($admin, 'device_binding', 'Ana switched phones. IP: 203.0.113.9');
        $this->alert($admin, 'announcement', 'Faculty meeting at 3 PM');
        $this->sendPending();
        $this->assertSame("• Security alert\n• Faculty meeting at 3 PM", $this->pushes()[1]['notification']['body']);
    }

    public function test_old_read_quiet_and_switched_off_alerts_are_not_sent(): void
    {
        $this->fakeFirebase();
        $student = $this->makeUser('student');
        $this->phone($student);
        DB::table('notifications')->where('id', $this->alert($student)->id)->update(['created_at' => now()->subMinutes(20)]);
        $this->alert($student)->update(['is_read' => true]);
        $this->alert($student, 'attendance_recorded');
        $this->alert($student, 'attendance_session_started');

        $off = $this->makeUser('student', ['notification_preferences' => ['in_app' => false]]);
        $this->phone($off, 'token-of-another-phone-02');
        $this->alert($off);

        $inactive = $this->makeUser('student', ['is_active' => false]);
        $this->phone($inactive, 'token-of-another-phone-03');
        $this->alert($inactive);

        $this->alert($this->makeUser('student'));

        $this->sendPending();
        $this->assertSame([], $this->pushes());
    }

    public function test_a_removed_app_is_forgotten_and_a_failure_is_tried_again(): void
    {
        $student = $this->makeUser('student');
        $this->phone($student);
        $alert = $this->alert($student);

        $this->fakeFirebase(503, ['error' => ['status' => 'UNAVAILABLE']]);
        $this->sendPending();
        $this->assertNull(DB::table('notifications')->where('id', $alert->id)->value('pushed_at'));
        $this->assertSame(1, PhoneNotificationDevice::count());

        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->fakeFirebase(404, ['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]]);
        $this->sendPending();
        $this->assertSame(0, PhoneNotificationDevice::count());
    }

    public function test_a_shared_phone_only_alerts_the_person_who_signed_in_last(): void
    {
        $this->fakeFirebase();
        [$first, $second] = [$this->makeUser('student'), $this->makeUser('student')];
        $phones = app(PhoneNotificationService::class);
        $phones->register($first, $this->loginDevice($first), 'token-of-this-phone-0001');
        $phones->register($second, $this->loginDevice($second), 'token-of-this-phone-0001');

        $this->assertSame([$second->id], PhoneNotificationDevice::pluck('user_id')->all());
    }

    public function test_signing_out_or_removing_the_device_stops_alerts(): void
    {
        $this->fakeFirebase();
        $student = $this->makeUser('student');
        $phone = $this->phone($student);
        $this->onPhone($student, $phone->login_device_id)->post(route('logout'));
        $this->assertGuest();
        $this->assertSame(0, PhoneNotificationDevice::count());

        $phone = $this->phone($student, 'token-of-another-phone-02');
        AuthorizedLoginDevice::whereKey($phone->login_device_id)->delete();
        $this->alert($student);
        $this->sendPending();
        $this->assertSame([], $this->pushes());
        $this->assertSame(0, PhoneNotificationDevice::count());
    }

    public function test_a_tapped_notification_opens_the_right_alerts_page(): void
    {
        foreach (['student' => 'notifications', 'teacher' => 'teacher.notifications', 'parent' => 'parent.notifications', 'admin' => 'admin.notifications'] as $role => $page) {
            $user = $role === 'admin' ? $this->makeAdmin() : $this->makeUser($role);
            $this->flushSession();
            $this->actingAs($user)->get(route('phone-notifications.open'))->assertRedirect(route($page));
        }
    }

    public function test_opening_attendance_reaches_the_phones_of_the_class(): void
    {
        $this->fakeFirebase();
        $teacher = $this->makeUser('teacher');
        $subject = \App\Models\Subject::forceCreate(['code' => 'IT112', 'name' => 'Computer Programming 1', 'instructor_id' => $teacher->id, 'year_level' => 1, 'semester' => 1, 'course' => 'BSIT', 'section' => '1-B']);
        $student = $this->makeUser('student');
        $subject->enrolledStudents()->attach($student->id);
        $this->phone($student);
        \App\Models\Setting::set('feature.gps_verification', '0');
        \App\Models\Setting::flushCache();

        $this->scheduleClassNow($subject);
        $this->actingAs($teacher)->postJson(route('teacher.qr.start'), ['subject_code' => 'IT112'])->assertOk();

        Queue::assertPushed(SendNewPhoneAlerts::class);
        $this->assertSame(1, $this->sendPending());
        $push = $this->pushes()[0]['notification'];
        $this->assertSame('Attendance is open', $push['title']);
        $this->assertStringContainsString('Attendance is open for Computer Programming 1.', $push['body']);
    }
}
