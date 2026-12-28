<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccountLockoutService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\BuildsClasses;
use Tests\TestCase;

/** One named account can be exempt from the 15 minute lock while it is being tested. */
class LockoutTestAccountTest extends TestCase
{
    use BuildsClasses;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function allow(User $user, ?string $until): void
    {
        config(['security.lockout_test_accounts' => $user->student_number, 'security.lockout_test_until' => $until]);
    }

    private function isLockedAfterFailures(User $user, string $identifier): bool
    {
        $lockout = app(AccountLockoutService::class);
        foreach (range(1, 6) as $_) {
            $lockout->recordFailedAttemptForUser($user, $identifier, '203.0.113.9');
        }

        return $lockout->isUserLocked($user) || $lockout->isAccountLocked($identifier);
    }

    public function test_the_named_account_is_not_locked_by_any_of_its_sign_in_names(): void
    {
        $user = $this->makeUser('student');
        $this->allow($user, now()->addHours(3)->toDateTimeString());

        $this->assertFalse($this->isLockedAfterFailures($user, $user->student_number));
        $this->assertFalse($this->isLockedAfterFailures($user, $user->email));
    }

    public function test_an_existing_lock_is_lifted(): void
    {
        $user = $this->makeUser('student');
        $this->assertTrue($this->isLockedAfterFailures($user, $user->email));

        $this->allow($user, now()->addHour()->toDateTimeString());
        $this->assertFalse(app(AccountLockoutService::class)->isUserLocked($user));
    }

    public function test_everyone_else_is_still_locked(): void
    {
        $this->allow($this->makeUser('student'), now()->addHour()->toDateTimeString());
        $other = $this->makeUser('student');

        $this->assertTrue($this->isLockedAfterFailures($other, $other->student_number));
    }

    public function test_a_missing_passed_wrong_or_distant_end_time_keeps_the_lock(): void
    {
        foreach ([null, '', 'soon-ish', now()->subMinute()->toDateTimeString(), now()->addDays(2)->toDateTimeString()] as $until) {
            Cache::flush();
            $user = $this->makeUser('student');
            $this->allow($user, $until);
            $this->assertTrue($this->isLockedAfterFailures($user, $user->student_number), (string) $until);
        }
    }

    public function test_the_ip_lock_still_counts_the_test_account(): void
    {
        $user = $this->makeUser('student');
        $this->allow($user, now()->addHour()->toDateTimeString());
        $lockout = app(AccountLockoutService::class);
        foreach (range(1, AccountLockoutService::IP_MAX_ATTEMPTS) as $_) {
            $lockout->recordFailedAttempt($user->student_number, '203.0.113.9');
        }

        $this->assertTrue($lockout->isLocked($user->student_number, '203.0.113.9'));
    }
}
