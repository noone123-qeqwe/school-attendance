<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ClassSchedule extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'subject_id',
        'teacher_id',
        'section_id',
        'room',
        'day_of_week',
        'start_time',
        'end_time',
    ];

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /** @return BelongsTo<User, $this> */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    /** @return BelongsTo<Section, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /** Whether this time slot is for the student's own section. */
    public function isForSectionOf(User $student): bool
    {
        $section = $this->section;
        $studentSection = trim((string) $student->section);
        $sectionCourse = trim((string) $section?->course?->code);
        $studentCourse = trim((string) ($student->course ?: 'BSCS'));

        return $studentSection !== ''
            && $section !== null
            && strcasecmp(trim((string) $section->name), $studentSection) === 0
            && (string) $section->year_level === (string) $student->year_level
            && $sectionCourse !== ''
            && strcasecmp($sectionCourse, $studentCourse) === 0;
    }
}
