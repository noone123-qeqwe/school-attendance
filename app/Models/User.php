<?php

namespace App\Models;

use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

/**
 * @property array<string, mixed>|null $notification_preferences
 * @property float|int|null $attendance_rate
 * @property string|null $last_attendance
 * @property string|null $risk_level
 * @property int|string|null $present_count
 * @property int|string|null $late_count
 * @property int|string|null $absent_count
 */
class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes, LogsActivity;

    /** @var array{path: string|null, resolvable: bool}|null */
    private ?array $resolvedProfileImageState = null;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email', 'role', 'admin_sub_role', 'is_active', 'course', 'year_level'])
            ->logOnlyDirty();
    }

    /**
     * The "booted" method of the model.
     * Automatically assigns a generated Student ID to new student accounts if not already provided.
     */
    protected static function booted(): void
    {
        static::creating(function (User $user) {
            if ($user->role === 'student') {
                if (empty($user->student_number)) {
                    $user->student_number = static::generateStudentNumber();
                }
                if (empty($user->course)) {
                    $user->course = 'BSCS';
                }
            }
        });

        // A student on an MIS class list joins the class once the account is ready.
        static::saved(function (User $user): void {
            if ($user->role === 'student' && !$user->student_registration_pending && $user->isActive()
                && ($user->wasRecentlyCreated || $user->wasChanged(['name', 'student_number', 'role', 'is_active', 'student_registration_pending', 'deleted_at']))) {
                \App\Services\MisImport\MisClassLists::addLater();
            }
        });
    }

    /**
     * Get and set the user's name correctly capitalized.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function name(): Attribute
    {
        $formatName = static function (?string $value): ?string {
            if ($value === null || $value === '') {
                return null;
            }
            $titleCased = mb_convert_case($value, MB_CASE_TITLE, 'UTF-8');
            // Add a period only to standalone single-letter initials (surrounded by whitespace/boundaries, never inside O'Brien or Peña)
            return preg_replace('/(?<!\S)([A-Z])(?!\S|\.)/u', '$1.', $titleCased);
        };

        return Attribute::make(
            get: $formatName,
            set: $formatName,
        );
    }

    /**
     * Extract clean 1-2 letter uppercase initials from the user's display name.
     */
    public function getInitialsAttribute(): string
    {
        $parts = preg_split('/\s+/u', trim((string) ($this->name ?: 'User')), -1, PREG_SPLIT_NO_EMPTY);
        if (!$parts || count($parts) === 0) {
            return 'US';
        }
        if (count($parts) === 1) {
            return mb_strtoupper(mb_substr($parts[0], 0, 2, 'UTF-8'), 'UTF-8');
        }

        return mb_strtoupper(
            mb_substr($parts[0], 0, 1, 'UTF-8') . mb_substr($parts[count($parts) - 1], 0, 1, 'UTF-8'),
            'UTF-8'
        );
    }

    /**
     * Generate a crisp offline-safe Nocturne Medallion SVG initials avatar.
     */
    public function getInitialsAvatarSvgAttribute(): string
    {
        $initials = htmlspecialchars($this->initials, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $start = ($this->isTeacher() || $this->isParent()) ? '#5B2231' : '#642535';
        $end = ($this->isTeacher() || $this->isParent()) ? '#290C14' : '#2E0D16';

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128" role="img" aria-label="' . $initials . '">'
            . '<defs><linearGradient id="bg" x1="0" y1="0" x2="1" y2="1">'
            . '<stop offset="0%" stop-color="' . $start . '"/>'
            . '<stop offset="100%" stop-color="' . $end . '"/>'
            . '</linearGradient></defs>'
            . '<rect width="128" height="128" fill="url(#bg)"/>'
            . '<circle cx="64" cy="64" r="61" fill="none" stroke="#D8BEC4" stroke-opacity="0.22" stroke-width="2"/>'
            . '<text x="64" y="64" fill="#F3F0EC" font-family="Inter,-apple-system,BlinkMacSystemFont,Segoe UI,sans-serif" '
            . 'font-size="48" font-weight="700" letter-spacing="1" text-anchor="middle" dominant-baseline="central">'
            . $initials . '</text></svg>';
    }

    /**
     * Inline base64 data URI for the Nocturne Medallion SVG initials avatar.
     */
    public function getInitialsAvatarDataUriAttribute(): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode($this->initials_avatar_svg);
    }

    /**
     * Verify whether the user's configured profile_image actually resolves to an
     * external URL, local public disk file, or durable database avatar backup.
     */
    public function hasResolvableProfileImage(): bool
    {
        $raw = is_string($this->profile_image) ? trim($this->profile_image) : '';
        if ($raw === '') {
            return false;
        }

        if ($this->resolvedProfileImageState !== null && $this->resolvedProfileImageState['path'] === $raw) {
            return $this->resolvedProfileImageState['resolvable'];
        }

        $resolvable = false;
        if (str_starts_with($raw, 'http://') || str_starts_with($raw, 'https://') || str_starts_with($raw, 'data:image/')) {
            $resolvable = true;
        } elseif (str_starts_with($raw, '/') && !str_starts_with($raw, '/storage/')) {
            $resolvable = true;
        } else {
            $relative = ltrim(preg_replace('~^/storage/~', '', str_replace('\\', '/', $raw)), '/');
            if ($relative !== '' && !str_contains($relative, '..')) {
                try {
                    if (Storage::disk('public')->exists($relative)) {
                        $resolvable = true;
                    }
                } catch (\Throwable) {
                    // Fall through to durable DB check.
                }

                if (!$resolvable && $this->id) {
                    try {
                        $resolvable = UserProfileAvatar::query()
                            ->whereKey($this->id)
                            ->where('path', $relative)
                            ->exists();
                    } catch (\Throwable) {
                        $resolvable = false;
                    }
                }
            }
        }

        $this->resolvedProfileImageState = ['path' => $raw, 'resolvable' => $resolvable];

        return $resolvable;
    }

    /**
     * Get the resolved URL for the user's profile picture or default avatar.
     */
    public function getProfilePhotoUrlAttribute(): string
    {
        if ($this->hasResolvableProfileImage()) {
            $raw = trim((string) $this->profile_image);
            if (str_starts_with($raw, 'http://') || str_starts_with($raw, 'https://') || str_starts_with($raw, 'data:image/')) {
                return $raw;
            }
            if (str_starts_with($raw, '/')) {
                return $raw;
            }
            return public_storage_url($raw);
        }

        return $this->initials_avatar_data_uri;
    }

    /**
     * Get profile photo URL with timestamp version parameter for cache-busting.
     */
    public function getProfilePhotoUrlWithVersionAttribute(): string
    {
        $url = $this->profile_photo_url;
        if (str_starts_with($url, 'data:')) {
            return $url;
        }
        $version = $this->updated_at ? $this->updated_at->timestamp : time();
        $separator = str_contains($url, '?') ? '&' : '?';
        return $url . $separator . 'v=' . $version;
    }

    /**
     * Determine if the user has an uploaded custom profile picture.
     */
    public function getHasCustomProfileImageAttribute(): bool
    {
        return $this->hasResolvableProfileImage();
    }

    /**
     * Additional attributes to append to array/JSON representation.
     */
    protected $appends = [
        'profile_photo_url',
        'has_custom_profile_image',
    ];

    /**
     * The attributes that are mass assignable.
     * Including the fields required for the Smart Classroom Attendance System.
     */
    protected $fillable = [
        'name',
        'student_number',
        'employee_id',
        'course',
        'department',
        'position',
        'specialization',
        'year_level',
        'semester',
        'section',
        'guardian_email',
        'email',
        'password',
        'profile_image',
        'phone',
        'notification_preferences',
    ];

    /**
     * Enforce explicit administrator password resets. Legacy shared-starter
     * password flags are cleared so those credentials no longer impose a gate.
     */
    public function ensurePasswordChangeRequired(): bool
    {
        if ($this->must_change_password) {
            // Older releases persisted the starter-password gate into this flag.
            // Release only that legacy gate for a starter credential. Admin
            // resets for every other password remain enforced.
            if ($this->usesSharedStarterPassword()) {
                $this->forceFill(['must_change_password' => false])->saveQuietly();
                return false;
            }

            return true;
        }

        $passwordHash = (string) $this->getAuthPassword();
        $fingerprint = $passwordHash !== '' ? hash('sha256', $this->getKey() . ':' . $passwordHash) : null;
        $request = app()->bound('request') ? request() : null;

        if ($fingerprint !== null && $request && $request->hasSession()) {
            if ($request->session()->get('pw_checked_hash') === $fingerprint) {
                return false;
            }
        }

        if ($fingerprint !== null && $request && $request->hasSession()) {
            $request->session()->put('pw_checked_hash', $fingerprint);
        }

        return false;
    }

    public const ADMIN_SUB_ROLE_FULL = 'admin';
    public const ADMIN_SUB_ROLE_AUDITOR = 'auditor';

    /**
     * Sub-roles with full administrator access. The last two are old names
     * that can come back when an older backup is restored.
     */
    public const FULL_ADMIN_SUB_ROLES = [self::ADMIN_SUB_ROLE_FULL, 'super_admin', 'data_entry'];

    public const SHARED_STARTER_PASSWORDS = ['password', 'student123', 'teacher123', 'parent123'];

    /** Return whether a plaintext password matches one of the shared starter passwords. */
    public static function isSharedStarterPlaintext(string $plaintext): bool
    {
        return in_array($plaintext, self::SHARED_STARTER_PASSWORDS, true)
            || in_array(trim($plaintext), self::SHARED_STARTER_PASSWORDS, true);
    }

    /** Cache key storing whether this user's current password hash is a shared starter password. */
    private function starterPasswordCacheKey(string $passwordHash): string
    {
        return 'password-rotation-required:' . $this->getKey() . ':' . hash('sha256', $passwordHash);
    }

    /**
     * Record an already-known starter-password verdict into cache and session so
     * subsequent middleware checks never re-run expensive bcrypt checks against
     * every starter password candidate.
     */
    public function rememberStarterPasswordStatus(bool $isStarter, ?\Illuminate\Http\Request $request = null): void
    {
        $passwordHash = (string) $this->getAuthPassword();
        if ($passwordHash === '') {
            return;
        }

        try {
            Cache::forever($this->starterPasswordCacheKey($passwordHash), $isStarter);
        } catch (\Throwable) {
            // Cache store may be unavailable during early bootstrap or tests.
        }

        if (!$isStarter) {
            $req = $request ?? (app()->bound('request') ? request() : null);
            if ($req && $req->hasSession()) {
                $req->session()->put('pw_checked_hash', hash('sha256', $this->getKey() . ':' . $passwordHash));
            }
        }
    }

    /** Return whether the stored credential matches a known shared starter password. */
    public function usesSharedStarterPassword(): bool
    {
        if (app()->environment() === 'local' || app()->environment() === 'testing') {
            return false;
        }

        $passwordHash = (string) $this->getAuthPassword();
        if ($passwordHash === '') {
            return false;
        }

        $cacheKey = $this->starterPasswordCacheKey($passwordHash);
        $mustChange = Cache::rememberForever($cacheKey, static function () use ($passwordHash): bool {
            foreach (self::SHARED_STARTER_PASSWORDS as $starterPassword) {
                if (Hash::check($starterPassword, $passwordHash)) {
                    return true;
                }
            }

            return false;
        });

        return $mustChange;
    }

    /**
     * Generate all valid formatting variants for a phone number.
     * Supports Philippine formats (09xx, +639xx, 639xx, 9xx, and hyphenated/spaced variations).
     *
     * @return string[]
     */
    public static function getPhoneVariants(?string $identifier): array
    {
        $raw = trim((string) $identifier);
        if ($raw === '') {
            return [];
        }

        $digits = preg_replace('/\D/', '', $raw);
        if ($digits === '') {
            return [];
        }

        $variants = [$raw, $digits];

        // Philippine mobile number formats:
        // Case 1: 09xxxxxxxxx (11 digits)
        if (strlen($digits) === 11 && str_starts_with($digits, '09')) {
            $ten = substr($digits, 1); // 9xxxxxxxxx
            $variants[] = $digits;
            $variants[] = '63' . $ten;
            $variants[] = '+63' . $ten;
            $variants[] = $ten;
            $variants[] = substr($digits, 0, 4) . '-' . substr($digits, 4, 3) . '-' . substr($digits, 7);
            $variants[] = substr($digits, 0, 4) . ' ' . substr($digits, 4, 3) . ' ' . substr($digits, 7);
        }
        // Case 2: 639xxxxxxxxx (12 digits)
        elseif (strlen($digits) === 12 && str_starts_with($digits, '639')) {
            $ten = substr($digits, 2); // 9xxxxxxxxx
            $local = '0' . $ten;
            $variants[] = $local;
            $variants[] = $digits;
            $variants[] = '+' . $digits;
            $variants[] = $ten;
            $variants[] = substr($local, 0, 4) . '-' . substr($local, 4, 3) . '-' . substr($local, 7);
            $variants[] = substr($local, 0, 4) . ' ' . substr($local, 4, 3) . ' ' . substr($local, 7);
        }
        // Case 3: 9xxxxxxxxx (10 digits)
        elseif (strlen($digits) === 10 && str_starts_with($digits, '9')) {
            $local = '0' . $digits;
            $variants[] = $local;
            $variants[] = '63' . $digits;
            $variants[] = '+63' . $digits;
            $variants[] = $digits;
            $variants[] = substr($local, 0, 4) . '-' . substr($local, 4, 3) . '-' . substr($local, 7);
            $variants[] = substr($local, 0, 4) . ' ' . substr($local, 4, 3) . ' ' . substr($local, 7);
        }

        return array_values(array_unique(array_filter($variants)));
    }

    /**
     * Find a user by any valid identifier:
     * - Student number (exact, case-insensitive, or padded with leading zero for institutional 7-digit IDs)
     * - Email (exact or case-insensitive)
     * - Employee ID (exact, case-insensitive, or stripped)
     * - Phone number (local 09xx, international +639xx, 639xx, 10-digit 9xx, or formatted with dashes/spaces)
     * - Database primary key ID (if numeric)
     * - Normalized alphanumeric formats (stripping hyphens and spaces)
     */
    /**
     * Request-scoped memoized wrapper around findByIdentifier() so login throttling,
     * lockout checks, and credential verification share a single DB lookup per request.
     */
    public static function findByIdentifierForRequest(\Illuminate\Http\Request $request, ?string $identifier, bool $withTrashed = false): ?self
    {
        $clean = strtolower(trim((string) $identifier));
        if ($clean === '') {
            return null;
        }

        $attrKey = '_user_id_lookup:' . ($withTrashed ? '1' : '0') . ':' . $clean;
        if ($request->attributes->has($attrKey)) {
            $cached = $request->attributes->get($attrKey);
            return $cached instanceof self ? $cached : null;
        }

        $user = static::findByIdentifier($identifier, $withTrashed);
        $request->attributes->set($attrKey, $user ?? false);

        return $user;
    }

    public static function findByIdentifier(?string $identifier, bool $withTrashed = true): ?self
    {
        $raw = trim((string) $identifier);
        if ($raw === '') {
            return null;
        }

        // Email addresses cannot match phone numbers; skip generating digit variants for them.
        $phoneVariants = str_contains($raw, '@') ? [] : static::getPhoneVariants($raw);

        // Strip common prefixes (e.g. "ID:", "ID#", "Student ID:", "Student #", "SN:", "LRN:")
        $normalizedRaw = preg_replace('/^(?:student[\s_-]*(?:id|number|no|#)?|id[\s:#_-]*|sn[\s:#_-]*|lrn[\s:#_-]*)\s*/i', '', $raw);
        if ($normalizedRaw === '' || $normalizedRaw === null) {
            $normalizedRaw = $raw;
        }

        // 0. High-performance Fast Path: Direct indexed match on email, employee_id, student_number, or phone
        // MySQL / TiDB indexed varchar lookups are already case-insensitive and execute via B-tree index (avoiding full table scans)
        $fastUser = static::query()
            ->whereNull('deleted_at')
            ->where(function ($q) use ($raw, $normalizedRaw, $phoneVariants) {
                $q->where('email', $raw)
                  ->orWhere('employee_id', $raw)
                  ->orWhere('student_number', $raw)
                  ->orWhere('phone', $raw);
                if ($normalizedRaw !== $raw) {
                    $q->orWhere('student_number', $normalizedRaw)
                      ->orWhere('employee_id', $normalizedRaw);
                }
                if (!empty($phoneVariants)) {
                    $q->orWhereIn('phone', $phoneVariants);
                }
            })
            ->limit(10)
            ->get()
            // Somebody's own ID or email always wins over the same digits saved as another person's phone.
            ->sortBy(fn (self $user): int => in_array(strtolower($raw), [strtolower((string) $user->email), strtolower((string) $user->employee_id), strtolower((string) $user->student_number)], true)
                || in_array($normalizedRaw, [$user->student_number, $user->employee_id], true) ? 0 : 1)
            ->first();

        if ($fastUser) {
            return $fastUser;
        }

        $findInQuery = function ($baseQuery) use ($raw, $normalizedRaw, $phoneVariants): ?self {
            $lower = strtolower($raw);
            $normLower = strtolower($normalizedRaw);

            // 1. Direct match on standard fields (exact, trimmed, or lowercase)
            $user = (clone $baseQuery)->where(function ($q) use ($raw, $lower, $normalizedRaw, $normLower, $phoneVariants) {
                $q->where('student_number', $raw)
                  ->orWhere('email', $raw)
                  ->orWhere('employee_id', $raw)
                  ->orWhere('phone', $raw)
                  ->orWhereRaw('LOWER(email) = ?', [$lower])
                  ->orWhereRaw('LOWER(student_number) = ?', [$lower])
                  ->orWhereRaw('LOWER(employee_id) = ?', [$lower])
                  ->orWhereRaw('TRIM(email) = ?', [$raw])
                  ->orWhereRaw('TRIM(student_number) = ?', [$raw])
                  ->orWhereRaw('TRIM(employee_id) = ?', [$raw])
                  ->orWhereRaw('TRIM(phone) = ?', [$raw])
                  ->orWhereRaw('LOWER(TRIM(email)) = ?', [$lower])
                  ->orWhereRaw('LOWER(TRIM(student_number)) = ?', [$lower])
                  ->orWhereRaw('LOWER(TRIM(employee_id)) = ?', [$lower]);

                if ($normalizedRaw !== $raw) {
                    $q->orWhere('student_number', $normalizedRaw)
                      ->orWhere('employee_id', $normalizedRaw)
                      ->orWhereRaw('LOWER(student_number) = ?', [$normLower])
                      ->orWhereRaw('LOWER(employee_id) = ?', [$normLower]);
                }

                if (!empty($phoneVariants)) {
                    $q->orWhereIn('phone', $phoneVariants);
                }
            })->first();

            if ($user) {
                return $user;
            }

            // 2. Numeric checks: check unpadded and zero-padded variations (6, 7, 8 digits)
            $numericCandidate = ctype_digit($normalizedRaw) ? $normalizedRaw : (ctype_digit($raw) ? $raw : null);
            if ($numericCandidate !== null) {
                $num = (int) $numericCandidate;
                $unpadded = (string) $num;
                $padded6 = sprintf('%06d', $num);
                $padded7 = sprintf('%07d', $num);
                $padded8 = sprintf('%08d', $num);
                $paddedList = array_unique([$unpadded, $padded6, $padded7, $padded8]);

                $user = (clone $baseQuery)->where(function ($q) use ($paddedList) {
                    $q->whereIn('student_number', $paddedList)
                      ->orWhereIn('employee_id', $paddedList);
                })->first();

                if ($user) {
                    return $user;
                }
            }

            // 3. Clean non-alphanumeric characters (e.g. hyphens, spaces in 070-3250, T-2024-001, 2024-0002)
            $cleanCandidates = [
                preg_replace('/[^a-zA-Z0-9]/', '', $raw),
                preg_replace('/[^a-zA-Z0-9]/', '', $normalizedRaw),
            ];

            if (preg_match('/^([a-zA-Z0-9]+)[-\s]+([0-9]+)$/', $normalizedRaw, $m) || preg_match('/^([a-zA-Z0-9]+)[-\s]+([0-9]+)$/', $raw, $m)) {
                $pfx = $m[1];
                $seqVal = (int) $m[2];
                $cleanCandidates[] = $pfx . $seqVal;
                $cleanCandidates[] = $pfx . sprintf('%03d', $seqVal);
                $cleanCandidates[] = $pfx . sprintf('%04d', $seqVal);
                $cleanCandidates[] = $pfx . sprintf('%05d', $seqVal);
            }

            $cleanCandidates = array_unique(array_filter($cleanCandidates));

            foreach ($cleanCandidates as $clean) {
                $cleanLower = strtolower($clean);

                $user = (clone $baseQuery)->where(function ($q) use ($clean, $cleanLower) {
                    $q->where('student_number', $clean)
                      ->orWhere('employee_id', $clean)
                      ->orWhereRaw('LOWER(student_number) = ?', [$cleanLower])
                      ->orWhereRaw('LOWER(employee_id) = ?', [$cleanLower])
                      ->orWhereRaw("REPLACE(REPLACE(student_number, '-', ''), ' ', '') = ?", [$clean])
                      ->orWhereRaw("REPLACE(REPLACE(employee_id, '-', ''), ' ', '') = ?", [$clean]);
                })->first();

                if ($user) {
                    return $user;
                }

                if (ctype_digit($clean)) {
                    $num = (int) $clean;
                    $unpadded = (string) $num;
                    $padded6 = sprintf('%06d', $num);
                    $padded7 = sprintf('%07d', $num);
                    $padded8 = sprintf('%08d', $num);
                    $pList = array_unique([$unpadded, $padded6, $padded7, $padded8]);

                    $user = (clone $baseQuery)->where(function ($q) use ($pList) {
                        $q->whereIn('student_number', $pList)
                          ->orWhereIn('employee_id', $pList);
                    })->first();

                    if ($user) {
                        return $user;
                    }
                }
            }

            // 4. Normalized phone lookup with stripped non-digits (handles DB with dashes/spaces/parentheses)
            if (!empty($phoneVariants)) {
                $digits = preg_replace('/\D/', '', $raw);
                $user = (clone $baseQuery)->where(function ($q) use ($phoneVariants, $digits) {
                    $q->whereIn('phone', $phoneVariants);
                    if ($digits !== '') {
                        $q->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(phone, '-', ''), ' ', ''), '(', ''), ')', '') = ?", [$digits]);
                    }
                })->first();

                if ($user) {
                    return $user;
                }
            }

            return null;
        };

        // Always check active (non-deleted) users first
        $activeUser = $findInQuery(static::query()->whereNull('deleted_at'));
        if ($activeUser) {
            return $activeUser;
        }

        // Only search soft-deleted users as a fallback if specifically allowed
        if ($withTrashed) {
            return $findInQuery(static::withTrashed());
        }

        return null;
    }

    /**
     * Find a user account by their Student ID, Employee ID, Phone Number, or Account ID (excluding direct email lookup).
     */
    public static function findByAccountId(?string $accountId): ?self
    {
        $raw = trim((string) $accountId);
        if ($raw === '') {
            return null;
        }

        $normalizedRaw = preg_replace('/^(?:student[\s_-]*(?:id|number|no|#)?|id[\s:#_-]*|sn[\s:#_-]*|lrn[\s:#_-]*)\s*/i', '', $raw);
        if ($normalizedRaw === '' || $normalizedRaw === null) {
            $normalizedRaw = $raw;
        }

        $lower = strtolower($raw);
        $normLower = strtolower($normalizedRaw);
        $phoneVariants = static::getPhoneVariants($raw);

        // 0. Sargable indexed fast-path (avoids LOWER()/REPLACE() full-table scans on common lookups)
        $fastUser = static::whereNull('deleted_at')
            ->where(function ($q) use ($raw, $normalizedRaw, $phoneVariants) {
                $q->where('student_number', $raw)
                  ->orWhere('employee_id', $raw)
                  ->orWhere('phone', $raw);
                if ($normalizedRaw !== $raw) {
                    $q->orWhere('student_number', $normalizedRaw)
                      ->orWhere('employee_id', $normalizedRaw);
                }
                if (!empty($phoneVariants)) {
                    $q->orWhereIn('phone', $phoneVariants);
                }
            })->first();

        if ($fastUser) {
            return $fastUser;
        }

        // 1. Case-insensitive fallback match on student_number or employee_id
        $user = static::whereNull('deleted_at')
            ->where(function ($q) use ($raw, $lower, $normalizedRaw, $normLower) {
                $q->whereRaw('LOWER(student_number) = ?', [$lower])
                  ->orWhereRaw('LOWER(employee_id) = ?', [$lower]);
                if ($normalizedRaw !== $raw) {
                    $q->orWhereRaw('LOWER(student_number) = ?', [$normLower])
                      ->orWhereRaw('LOWER(employee_id) = ?', [$normLower]);
                }
            })->first();

        if ($user) {
            return $user;
        }

        // 2. Clean non-alphanumeric characters (e.g. 070-3250, T-2024-001, 2024-0002)
        $cleanCandidates = [
            preg_replace('/[^a-zA-Z0-9]/', '', $raw),
            preg_replace('/[^a-zA-Z0-9]/', '', $normalizedRaw),
        ];

        if (preg_match('/^([a-zA-Z0-9]+)[-\s]+([0-9]+)$/', $normalizedRaw, $m) || preg_match('/^([a-zA-Z0-9]+)[-\s]+([0-9]+)$/', $raw, $m)) {
            $pfx = $m[1];
            $seqVal = (int) $m[2];
            $cleanCandidates[] = $pfx . $seqVal;
            $cleanCandidates[] = $pfx . sprintf('%03d', $seqVal);
            $cleanCandidates[] = $pfx . sprintf('%04d', $seqVal);
            $cleanCandidates[] = $pfx . sprintf('%05d', $seqVal);
        }

        $cleanCandidates = array_unique(array_filter($cleanCandidates));

        foreach ($cleanCandidates as $clean) {
            $cleanLower = strtolower($clean);
            $user = static::whereNull('deleted_at')
                ->where(function ($q) use ($clean, $cleanLower) {
                    $q->where('student_number', $clean)
                      ->orWhere('employee_id', $clean)
                      ->orWhereRaw('LOWER(student_number) = ?', [$cleanLower])
                      ->orWhereRaw('LOWER(employee_id) = ?', [$cleanLower])
                      ->orWhereRaw("REPLACE(REPLACE(student_number, '-', ''), ' ', '') = ?", [$clean])
                      ->orWhereRaw("REPLACE(REPLACE(employee_id, '-', ''), ' ', '') = ?", [$clean]);
                })->first();

            if ($user) {
                return $user;
            }

            if (ctype_digit($clean)) {
                $num = (int) $clean;
                $unpadded = (string) $num;
                $padded6 = sprintf('%06d', $num);
                $padded7 = sprintf('%07d', $num);
                $padded8 = sprintf('%08d', $num);
                $pList = array_unique([$unpadded, $padded6, $padded7, $padded8]);

                $user = static::whereNull('deleted_at')
                    ->where(function ($q) use ($pList) {
                        $q->whereIn('student_number', $pList)
                          ->orWhereIn('employee_id', $pList);
                    })->first();

                if ($user) {
                    return $user;
                }
            }
        }

        // 3. Numeric checks: padded/unpadded institutional numbers (never match raw primary key id)
        $numericCandidate = ctype_digit($normalizedRaw) ? $normalizedRaw : (ctype_digit($raw) ? $raw : null);
        if ($numericCandidate !== null) {
            $num = (int) $numericCandidate;
            $unpadded = (string) $num;
            $padded6 = sprintf('%06d', $num);
            $padded7 = sprintf('%07d', $num);
            $padded8 = sprintf('%08d', $num);
            $pList = array_unique([$unpadded, $padded6, $padded7, $padded8]);

            $user = static::whereNull('deleted_at')
                ->where(function ($q) use ($pList) {
                    $q->whereIn('student_number', $pList)
                      ->orWhereIn('employee_id', $pList);
                })->first();

            if ($user) {
                return $user;
            }
        }

        // 4. Phone lookup with stripped non-digits
        if (!empty($phoneVariants)) {
            $digits = preg_replace('/\D/', '', $raw);
            $user = static::whereNull('deleted_at')
                ->where(function ($q) use ($phoneVariants, $digits) {
                    $q->whereIn('phone', $phoneVariants);
                    if ($digits !== '') {
                        $q->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(phone, '-', ''), ' ', ''), '(', ''), ')', '') = ?", [$digits]);
                    }
                })->first();

            if ($user) {
                return $user;
            }
        }

        // 5. Fallback for accounts without student_number or employee_id (e.g. admin or parent who entered email as account identifier)
        if (str_contains($raw, '@')) {
            $user = static::whereNull('deleted_at')
                ->where('email', $lower)
                ->first();
            if ($user) {
                return $user;
            }
        }

        return null;
    }

    /**
     * Find user account for password recovery, intelligently detecting Student ID vs Email.
     */
    public static function findByRecoveryIdentifier(?string $identifier): ?self
    {
        $raw = trim((string) $identifier);
        if ($raw === '') {
            return null;
        }

        // 1. If it contains '@', prioritize sargable indexed email lookup before LOWER()/TRIM() fallback
        if (str_contains($raw, '@')) {
            $lower = strtolower($raw);
            $emailCandidates = $lower === $raw ? [$raw] : [$raw, $lower];

            $user = static::whereNull('deleted_at')
                ->whereIn('email', $emailCandidates)
                ->first();

            if ($user) {
                return $user;
            }

            $user = static::whereNull('deleted_at')
                ->where(function ($q) use ($lower) {
                    $q->whereRaw('LOWER(email) = ?', [$lower])
                      ->orWhereRaw('LOWER(TRIM(email)) = ?', [$lower]);
                })
                ->first();

            if ($user) {
                return $user;
            }
        }

        // 2. Try Student ID / Employee ID / Account ID lookup
        $user = static::findByAccountId($raw);
        if ($user) {
            return $user;
        }

        // 3. Fallback to general identifier resolution
        return static::findByIdentifier($raw);
    }

    public function isActive(): bool
    {
        return (bool) ($this->is_active ?? true) && !$this->trashed();
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isTeacher(): bool
    {
        return $this->role === 'teacher';
    }

    public function isStudent(): bool
    {
        return $this->role === 'student';
    }

    public function isParent(): bool
    {
        return $this->role === 'parent';
    }

    /**
     * Check whether this administrator sub-role is authorized to mutate state.
     * Uses an explicit allowlist so null or unknown sub-roles fail closed.
     */
    public function canMutateAsAdmin(): bool
    {
        return $this->isActive()
            && $this->isAdmin()
            && in_array($this->admin_sub_role, self::FULL_ADMIN_SUB_ROLES, true);
    }

    /**
     * Active administrators with full access (not auditors).
     */
    public function scopeActiveFullAdmins(Builder $query): Builder
    {
        return $query->where('role', 'admin')
            ->whereIn('admin_sub_role', self::FULL_ADMIN_SUB_ROLES)
            ->where(fn (Builder $active) => $active->where('is_active', true)->orWhereNull('is_active'));
    }

    /**
     * The administrator role to show on screen.
     */
    public function adminRoleLabel(): string
    {
        return $this->admin_sub_role === self::ADMIN_SUB_ROLE_AUDITOR ? 'Auditor' : 'Administrator';
    }

    /**
     * Check whether this administrator sub-role may access system audit logs.
     */
    public function canViewAdminAuditLogs(): bool
    {
        return $this->canMutateAsAdmin()
            || ($this->isActive() && $this->isAdmin() && $this->admin_sub_role === self::ADMIN_SUB_ROLE_AUDITOR);
    }

    /**
     * @deprecated Department head role has been decommissioned.
     */
    public function isDepartmentHead(): bool
    {
        return false;
    }

    public function hasRole(string $role): bool
    {
        return $this->role === $role;
    }

    /** @return BelongsToMany<User, $this> */
    public function children(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'parent_student', 'parent_id', 'student_id')
            ->where('users.role', 'student');
    }

    /**
     * Per-request memoized linked children collection for parent accounts.
     *
     * @param  array<int, string>  $columns
     * @return EloquentCollection<int, User>
     */
    public function cachedChildren(array $columns = ['users.*']): EloquentCollection
    {
        if (!$this->isParent()) {
            return new EloquentCollection();
        }

        if ($this->relationLoaded('children')) {
            /** @var EloquentCollection<int, User> $loaded */
            $loaded = $this->getRelation('children');
            if ($columns === ['users.*'] || $loaded->isEmpty()) {
                return $loaded;
            }
            $attrs = $loaded->first()->getAttributes();
            $allPresent = true;
            foreach ($columns as $column) {
                $bare = str_contains($column, '.') ? substr($column, strrpos($column, '.') + 1) : $column;
                if ($bare === '*') {
                    continue;
                }
                if (!array_key_exists($bare, $attrs)) {
                    $allPresent = false;
                    break;
                }
            }
            if ($allPresent) {
                return $loaded;
            }
        }

        $req = app()->bound('request') ? request() : null;
        $memoKey = 'user_children_' . (int) $this->id;

        if (!app()->runningUnitTests() && $req && $req->attributes->has($memoKey)) {
            /** @var EloquentCollection<int, User> $cached */
            $cached = $req->attributes->get($memoKey);
            return $cached;
        }

        /** @var EloquentCollection<int, User> $children */
        $children = (!app()->runningUnitTests() && $req)
            ? $this->children()->get()
            : $this->children()->select($columns)->get();

        if (!app()->runningUnitTests() && $req) {
            $req->attributes->set($memoKey, $children);
            $this->setRelation('children', $children);
        }

        return $children;
    }

    /**
     * Clear per-request memoized children for this parent account.
     */
    public function forgetCachedChildren(): void
    {
        $this->unsetRelation('children');
        $req = app()->bound('request') ? request() : null;
        if ($req) {
            $req->attributes->remove('user_children_' . (int) $this->id);
        }
    }

    /** @return BelongsToMany<User, $this> */
    public function parents(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'parent_student', 'student_id', 'parent_id')
            ->where('users.role', 'parent');
    }

    /**
     * The attributes that should be hidden for serialization.
     */
    protected $hidden = [
        'password',
        'remember_token',
        'kiosk_pin',
        'rfid_tag',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'notification_preferences' => 'array',
            'is_active' => 'boolean',
            'student_registration_pending' => 'boolean',
            'teacher_registration_pending' => 'boolean',
            'must_change_password' => 'boolean',
        ];
    }

    /**
     * RELATIONSHIP: Attendance
     * This allows us to call $user->attendances in the dashboard.
     *
     * @return HasMany<Attendance, $this>
     */
    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    /**
     * RELATIONSHIP: Subjects (for teachers)
     * Get subjects taught by this teacher
     *
     * @return HasMany<Subject, $this>
     */
    public function subjects(): HasMany
    {
        return $this->hasMany(Subject::class, 'instructor_id');
    }

    /**
     * RELATIONSHIP: Subjects (alternative method using instructor_id)
     *
     * @return HasMany<Subject, $this>
     */
    public function teachingSubjects(): HasMany
    {
        return $this->hasMany(Subject::class, 'instructor_id');
    }

    /**
     * RELATIONSHIP: Enrolled Subjects (for students)
     *
     * @return BelongsToMany<Subject, $this>
     */
    public function enrolledSubjects(): BelongsToMany
    {
        return $this->belongsToMany(Subject::class, 'enrollments', 'user_id', 'subject_id')
                    ->withTimestamps();
    }

    /** @return HasMany<ClassStudentAssistant, $this> */
    public function studentAssistantAssignments(): HasMany
    {
        return $this->hasMany(ClassStudentAssistant::class, 'student_id');
    }

    /**
     * Get all subjects for this student (explicitly enrolled + implicitly via year level / semester)
     *
     * @return EloquentCollection<int, Subject>
     */
    public function getAllSubjects(): EloquentCollection
    {
        if (!$this->isStudent() || $this->student_registration_pending) {
            return new EloquentCollection();
        }

        $req = app()->bound('request') ? request() : null;
        $memoKey = sprintf(
            'user_all_subjects_%d_%s_%s_%s_%s',
            (int) $this->id,
            (string) $this->year_level,
            (string) $this->semester,
            (string) $this->course,
            mb_strtolower(trim((string) $this->section))
        );
        if (!app()->runningUnitTests() && $req && $req->attributes->has($memoKey)) {
            /** @var EloquentCollection<int, Subject> $cached */
            $cached = $req->attributes->get($memoKey);
            return $cached;
        }

        $sectionNormalized = mb_strtolower(trim((string) $this->section));
        $rawSemester = trim((string) $this->semester);
        $semesterInt = match (strtolower($rawSemester)) {
            '1', '1st', '1st semester', 'first', 'first semester' => 1,
            '2', '2nd', '2nd semester', 'second', 'second semester' => 2,
            '3', 'summer', 'midyear', 'summer term' => 3,
            default => ctype_digit($rawSemester) ? (int) $rawSemester : null,
        };
        $yearLevelInt = is_numeric($this->year_level) ? (int) $this->year_level : null;

        $subjects = Subject::query()
            ->inCurrentTerm()
            ->where(function ($outer) use ($sectionNormalized, $semesterInt, $yearLevelInt) {
                $outer->whereExists(function ($sub) {
                    $sub->selectRaw('1')
                        ->from('enrollments')
                        ->whereColumn('enrollments.subject_id', 'subjects.id')
                        ->where('enrollments.user_id', $this->id);
                });

                if ($yearLevelInt !== null && $semesterInt !== null) {
                    $outer->orWhere(function ($query) use ($sectionNormalized, $semesterInt, $yearLevelInt) {
                        $query->whereNull('mis_section_no')
                            ->where('year_level', $yearLevelInt)
                            ->where('semester', $semesterInt)
                            ->where(function ($q) {
                                $q->whereNull('course')
                                  ->orWhere('course', '')
                                  ->orWhere('course', $this->course);
                            })
                            ->where(function ($q) use ($sectionNormalized) {
                                $q->whereNull('section')->orWhere('section', '');

                                if ($sectionNormalized !== '') {
                                    $q->orWhereRaw('LOWER(TRIM(section)) = ?', [$sectionNormalized]);
                                }
                            });
                    });
                }
            })
            ->get();

        $result = new EloquentCollection($subjects->unique('id')->values()->all());

        if (!app()->runningUnitTests() && $req) {
            $req->attributes->set($memoKey, $result);
        }

        return $result;
    }

    /** @return HasMany<ExcuseSubmission, $this> */
    public function excuseSubmissions(): HasMany
    {
        return $this->hasMany(ExcuseSubmission::class);
    }

    /** @return HasMany<WebauthnCredential, $this> */
    public function webauthnCredentials(): HasMany
    {
        return $this->hasMany(WebauthnCredential::class);
    }

    /** @return HasMany<BiometricAuthenticationLog, $this> */
    public function biometricAuthenticationLogs(): HasMany
    {
        return $this->hasMany(BiometricAuthenticationLog::class);
    }

    /** @return HasOne<DeviceBinding, $this> */
    public function deviceBinding(): HasOne
    {
        return $this->hasOne(DeviceBinding::class);
    }

    /** @return HasMany<Leave, $this> */
    public function leaves(): HasMany
    {
        return $this->hasMany(Leave::class, 'student_id');
    }

    /** @return HasMany<Event, $this> */
    public function organizedEvents(): HasMany
    {
        return $this->hasMany(Event::class, 'organizer_id');
    }

    /** @return BelongsToMany<Event, $this> */
    public function invitedEvents(): BelongsToMany
    {
        return $this->belongsToMany(Event::class, 'event_attendees', 'user_id', 'event_id')
                    ->withPivot('response', 'decline_reason')
                    ->withTimestamps();
    }

    /**
     * Generate a unique student number automatically using the database-backed concurrency-safe sequence.
     * Format: YYYY + sequential number (e.g., 20260001, 20260002)
     */
    public static function generateStudentNumber(?string $year = null): string
    {
        return app(\App\Services\StudentIdService::class)->generateNextId($year);
    }

    /**
     * Preview the next student number without incrementing the sequence or locking records.
     */
    public static function previewNextStudentNumber(?string $year = null): string
    {
        return app(\App\Services\StudentIdService::class)->previewNextId($year);
    }
}
