<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class SchedulingError extends Model
{
    use HasFactory;

    protected $table = 'scheduling_errors';

    // primaryKey defaults to 'id'
    public $timestamps = false;

    protected $fillable = [
        'exam_id',
        'group_id',
        'subgroup_id',
        'hall_id',
        'ta_id',
        'subject_id',
        'error_category',
        'error_code',
        'error_message',
        'root_cause',
        'immediate_cause',
        'contributing_factors',
        'severity',
        'affected_students',
        'affected_groups',
        'affected_resources',
        'resolution_steps',
        'auto_resolution_attempted',
        'auto_resolution_success',
        'manual_intervention_required',
        'exam_date',
        'exam_time_start',
        'exam_time_end',
        'conflict_type',
        'conflicting_exam_id',
        'conflicting_resource_id',
        'conflicting_resource_type',
        'business_impact',
        'financial_impact_estimate',
        'student_experience_impact',
        'recovery_action_taken',
        'recovery_timestamp',
        'recovery_success',
        'detection_method',
        'error_source',
        'stack_trace',
        'created_at',
        'updated_at',
        'resolved_at',
    ];

    // ---------------- Relationships ----------------
    public function studyGroup()
    {
        return $this->belongsTo(StudyGroup::class, 'group_id', 'group_id');
    }

    public function subgroup()
    {
        return $this->belongsTo(Subgroup::class, 'subgroup_id', 'subgroup_id');
    }

    public function examHall()
    {
        return $this->belongsTo(ExamHall::class, 'hall_id', 'hall_id');
    }

    public function teachingAssistant()
    {
        return $this->belongsTo(TeachingAssistant::class, 'ta_id', 'ta_id');
    }

    public function studySubject()
    {
        return $this->belongsTo(StudySubject::class, 'subject_id', 'subject_id');
    }

    /**
     * Clear all data safely (delete + reset auto-increment) while respecting
     * foreign keys referenced by error_resolution_attempts.
     */
    public static function clearAll(): void
    {
        // Delete rows inside a transaction so cascading deletes remain consistent
        DB::transaction(function () {
            self::query()->delete();
        });

        // Reset auto-increment outside the transaction (DDL causes implicit commit)
        try {
            DB::statement('ALTER TABLE scheduling_errors AUTO_INCREMENT = 1');
        } catch (\Throwable $e) {
            // ignore
        }
    }
}
