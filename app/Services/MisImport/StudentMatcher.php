<?php

namespace App\Services\MisImport;

use App\Models\MisAlias;
use App\Models\MisImportRow;
use App\Models\User;
use App\Rules\ValidStudentId;
use Illuminate\Support\Collection;

/**
 * Finds the account of each student in an MIS list.
 *
 * A valid number needs the same number and a name that is not clearly different. A number with a letter
 * needs the same last 3 digits and the same name. Everything else waits for an admin. Accounts are never created or changed.
 *
 * @phpstan-type StudentPlan array{row: MisImportRow, state: string, user: User|null, candidates: list<User>, message: string}
 */
class StudentMatcher
{
    public const MATCHED = 'matched';
    public const SIMILAR = 'similar';
    public const BY_DIGITS = 'by_digits';
    public const CHOSEN = 'chosen';
    public const SKIPPED = 'skipped';
    public const UNRESOLVED = 'unresolved';

    /** @var Collection<int, User> */
    private Collection $accounts;

    /** @var array<string, list<User>> */
    private array $byLastDigits = [];

    /** @var array<string, list<User>> */
    private array $byLastWord = [];

    /** @var Collection<string, MisAlias> */
    private Collection $links;

    public function __construct()
    {
        $this->accounts = User::withTrashed()
            ->where(fn ($query) => $query->where('role', 'student')->orWhereNotNull('student_number'))
            ->orderBy('id')
            ->get(['id', 'name', 'role', 'student_number', 'is_active', 'student_registration_pending', 'deleted_at'])
            ->keyBy('id');
        foreach ($this->accounts as $account) {
            if ($account->role === 'student') {
                $this->byLastDigits[substr((string) $account->student_number, -3)][] = $account;
                $this->byLastWord[MisNames::lastWord((string) $account->name)][] = $account;
            }
        }
        $this->links = MisAlias::where('type', MisAlias::STUDENT)->get()->keyBy('alias_key');
    }

    /**
     * @param iterable<MisImportRow> $rows
     * @return array<int, StudentPlan> By row id
     */
    public function match(iterable $rows): array
    {
        $plans = [];
        $used = [];
        foreach ($rows as $row) {
            $plan = $this->matchOne($row);
            if ($plan['user'] !== null) {
                $id = $plan['user']->id;
                if (isset($used[$id])) {
                    $plan = $this->result($row, self::UNRESOLVED, null, [$plan['user']],
                        "This account is already used for row {$used[$id]}.");
                } else {
                    $used[$id] = $row->row_no;
                }
            }
            $plans[$row->id] = $plan;
        }

        return $plans;
    }

    /** Why this account cannot join a class, or null when it can. */
    public static function problem(User $account): ?string
    {
        return match (true) {
            $account->role !== 'student' => 'The account with this number is not a student account.',
            $account->trashed() => 'The student\'s account was deleted.',
            !$account->isActive() => 'The student\'s account is deactivated.',
            (bool) $account->student_registration_pending => 'The student\'s registration is waiting for approval.',
            default => null,
        };
    }

    /** @return StudentPlan */
    private function matchOne(MisImportRow $row): array
    {
        $number = trim((string) ($row->fields['student_number']['value'] ?? ''));
        $name = trim((string) ($row->fields['student_name']['value'] ?? ''));

        if (($row->choice['skip'] ?? false) === true) {
            return $this->result($row, self::SKIPPED, null, [], 'Left out by an admin.');
        }
        if (isset($row->choice['user_id'])) {
            return $this->accept($row, self::CHOSEN, $this->accounts->get((int) $row->choice['user_id']), 'Chosen by an admin.');
        }

        $sameNumber = ValidStudentId::isValid($number) ? $this->accounts->firstWhere('student_number', $number) : null;
        if ($sameNumber !== null && MisNames::compare($name, (string) $sameNumber->name) === MisNames::SAME) {
            return $this->accept($row, self::MATCHED, $sameNumber, 'Same number and name.');
        }

        $link = $this->links->get(MisNames::studentKey($number, $name));
        if ($link !== null) {
            return $this->accept($row, self::CHOSEN, $this->accounts->get($link->user_id), 'Confirmed by an admin in an earlier import.');
        }

        if ($sameNumber !== null && MisNames::compare($name, (string) $sameNumber->name) === MisNames::UNCLEAR) {
            return $this->accept($row, self::SIMILAR, $sameNumber, 'Same number, name differs a little.');
        }
        if ($sameNumber !== null) {
            return $this->result($row, self::UNRESOLVED, null, [$sameNumber],
                'The account with this number has another name: ' . $sameNumber->name . '.');
        }
        if (ValidStudentId::isValid($number)) {
            return $this->result($row, self::UNRESOLVED, null, $this->sameName($name), "Number {$number} was not found in the system.");
        }

        if (!preg_match('/[a-z]/i', $number)) {
            return $this->result($row, self::UNRESOLVED, null, $this->sameName($name),
                $number === '' ? 'The file has no number for this student.' : "\"{$number}\" is not a 7-digit number.");
        }
        if (preg_match('/\d{3}$/', $number)) {
            $near = $this->byLastDigits[substr($number, -3)] ?? [];
            $fits = array_values(array_filter($near, fn (User $account): bool => MisNames::compare($name, (string) $account->name) === MisNames::SAME));
            if (count($fits) === 1) {
                return $this->accept($row, self::BY_DIGITS, $fits[0], 'Matched by last 3 digits + name.');
            }
            if (count($fits) > 1) {
                return $this->result($row, self::UNRESOLVED, null, $fits, 'More than one account has these last 3 digits and this name.');
            }
        }

        return $this->result($row, self::UNRESOLVED, null, $this->sameName($name), 'No account has these last 3 digits and this name.');
    }

    /** @return StudentPlan */
    private function accept(MisImportRow $row, string $state, ?User $account, string $message): array
    {
        $problem = $account === null ? 'The chosen account no longer exists.' : self::problem($account);

        return $problem === null
            ? $this->result($row, $state, $account, [], $message)
            : $this->result($row, self::UNRESOLVED, null, $account === null ? [] : [$account], $problem);
    }

    /** @return list<User> */
    private function sameName(string $name): array
    {
        return array_values(array_filter($this->byLastWord[MisNames::lastWord($name)] ?? [],
            fn (User $account): bool => MisNames::compare($name, (string) $account->name) !== MisNames::DIFFERENT));
    }

    /**
     * @param list<User> $candidates
     * @return StudentPlan
     */
    private function result(MisImportRow $row, string $state, ?User $user, array $candidates, string $message): array
    {
        return compact('row', 'state', 'user', 'candidates', 'message');
    }
}
