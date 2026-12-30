<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\TestDataService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;

class TestDataCommand extends Command
{
    protected $signature = 'test-data
        {action=status : create, reset, refresh (reset, then create), open, close or status}
        {--teacher= : Sign-in ID or email of the teacher who gets every class, or "test" for the two test teachers}
        {--history=0 : Weeks of past attendance to add}
        {--password= : Password for the test accounts}
        {--class= : With open: the test class to open, such as TEST-IT111-1A}
        {--until= : With open: the last date it stays open, such as 2026-12-31}
        {--live : Needed when this is not a local database}
        {--force : Do not ask before removing or using the live database}';

    protected $description = 'Make or remove the classes, subjects, teachers and students used for testing';

    public function handle(TestDataService $data): int
    {
        $action = (string) $this->argument('action');
        if (!in_array($action, ['create', 'reset', 'refresh', 'open', 'close', 'status'], true)) {
            $this->error('Use create, reset, refresh, open, close or status.');

            return self::INVALID;
        }

        $local = $this->isLocal();
        $this->line('Database: '.$this->databaseName().($local ? ' (local)' : ' (NOT LOCAL)'));
        if (!$local && !$this->option('live')) {
            $this->error('This is not a local database. Add --live if you mean to use it.');

            return self::FAILURE;
        }

        try {
            if ($action === 'status') {
                return $this->report($data);
            }
            if (!$this->option('force') && (!$local || $action !== 'create') && !$this->confirm("Run {$action} on this database?")) {
                return self::FAILURE;
            }
            if ($action === 'open') {
                $last = CarbonImmutable::createFromFormat('!Y-m-d', (string) $this->option('until'), 'Asia/Manila')
                    ?: throw new RuntimeException('Add the last date, such as --until=2026-12-31.');
                $subject = $data->open((string) $this->option('class'), $last);
                $this->info("{$subject->code} is open until the end of {$last->format('F j, Y')}.");

                return self::SUCCESS;
            }
            if ($action === 'close') {
                $data->close();
                $this->info('Test classes follow their normal schedule again.');

                return self::SUCCESS;
            }
            $teacher = $this->teacher($data);
            if ($action !== 'create') {
                $this->table(['Removed', 'Count'], $this->rows($data->reset()));
            }
            if ($action === 'reset') {
                return self::SUCCESS;
            }

            $password = $this->password($data, $local);
            $data->create($teacher, $password, max(0, min(20, (int) $this->option('history'))));
            $result = $this->report($data);
            $this->line($password === null ? 'Passwords were not changed.' : "Password for every test account: {$password}");

            return $result;
        } catch (RuntimeException|\Carbon\Exceptions\InvalidFormatException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function report(TestDataService $data): int
    {
        $this->table(['Test records', 'Count'], $this->rows($data->counts()));
        $this->table(['Class', 'Subject', 'Section', 'Teacher', 'Times'], $data->classes()->map(fn ($subject) => [
            $subject->code, $subject->name, $subject->section, $subject->instructorUser?->name,
            $subject->schedules->map(fn ($slot) => substr($slot->day, 0, 3).' '.substr((string) $slot->start_time, 0, 5).'-'.substr((string) $slot->end_time, 0, 5))->implode(', '),
        ])->all());
        $this->table(['Sign-in ID', 'Name', 'Role', 'Section'], $data->accounts()->map(fn (User $user) => [
            $user->student_number ?: $user->employee_id, $user->name, $user->role, $user->section,
        ])->all());

        if ($data->classes()->isEmpty() && $data->accounts()->isEmpty()) {
            $this->info('There is no test data.');

            return self::SUCCESS;
        }
        $problems = $data->problems();
        foreach ($problems as $problem) {
            $this->error($problem);
        }
        if ($problems === []) {
            $this->info('All test records are complete and separate from real ones.');
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }

    /** Null means the two test teachers. Without the option, the classes stay with whoever has them now. */
    private function teacher(TestDataService $data): ?User
    {
        $id = trim((string) $this->option('teacher'));
        if ($id === 'test') {
            return null;
        }
        if ($id === '') {
            return $data->realTeacher();
        }
        $matches = User::where('role', 'teacher')->where(fn ($query) => $query->where('email', $id)->orWhere('employee_id', $id))->get();
        if ($matches->count() !== 1) {
            throw new RuntimeException("Found {$matches->count()} teachers with the sign-in ID or email \"{$id}\". Exactly one is needed.");
        }

        return $matches->first();
    }

    /** The local password is written in the guide. This code is public, so another database never gets it. */
    private function password(TestDataService $data, bool $local): ?string
    {
        $given = (string) $this->option('password');
        if (!$local && ($given === TestDataService::LOCAL_PASSWORD || ($given !== '' && strlen($given) < 12))) {
            throw new RuntimeException('Choose another password with at least 12 characters.');
        }
        if ($given !== '') {
            return $given;
        }
        if ($local) {
            return TestDataService::LOCAL_PASSWORD;
        }

        return $data->accounts()->where('role', 'student')->count() === 20 ? null : Str::password(16, symbols: false);
    }

    private function isLocal(): bool
    {
        $connection = (array) config('database.connections.'.config('database.default'));

        return app()->environment('local', 'testing')
            && (($connection['driver'] ?? '') === 'sqlite' || in_array($connection['host'] ?? '', ['127.0.0.1', 'localhost', '::1'], true));
    }

    private function databaseName(): string
    {
        $connection = (array) config('database.connections.'.config('database.default'));

        return ($connection['driver'] ?? '') === 'sqlite' ? basename((string) $connection['database']) : ($connection['host'] ?? '?').'/'.($connection['database'] ?? '?');
    }

    /**
     * @param array<string, int> $counts
     * @return list<array{string, int}>
     */
    private function rows(array $counts): array
    {
        return array_map(null, array_keys($counts), array_values($counts));
    }
}
