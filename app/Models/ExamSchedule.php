<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ExamSchedule extends Model
{
    use HasFactory;

    protected $table = 'exam_schedule';
    protected $primaryKey = 'exam_id';
    public $timestamps = true;

    protected $fillable = [
        'exam_day',
        'exam_date',
        'subject_id',
        'group_id',
        'start_time',
        'end_time',
        'duration',
        'hall_id',
        'subgroup_id'
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'exam_date' => 'date',
        'start_time' => 'datetime',
        'end_time' => 'datetime',
        'duration' => 'integer'
    ];

    /**
     * The valid days of the week for exam scheduling.
     *
     * @var array
     */
    public static $validDays = [
        'Sunday',
        'Monday',
        'Tuesday',
        'Wednesday',
        'Thursday',
        'Friday',
        'Saturday'
    ];

    /**
     * Get the validation rules for the model.
     *
     * @return array
     */
    public static function rules()
    {
        return [
            'exam_day' => 'required|string|in:' . implode(',', self::$validDays),
            'exam_date' => 'required|date',
            'subject_id' => 'required|exists:study_subjects,subject_id',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i|after:start_time',
            'duration' => 'integer|min:1|nullable'
        ];
    }
    
    // Relationships
    public function subject()
    {
        return $this->belongsTo(StudySubject::class, 'subject_id', 'subject_id');
    }

    public function studyGroup()
    {
        return $this->belongsTo(StudyGroup::class, 'group_id', 'group_id');
    }

    public function examHall()
    {
        return $this->belongsTo(ExamHall::class, 'hall_id', 'hall_id');
    }

    public function teachingAssistants()
    {
        return $this->belongsToMany(TeachingAssistant::class, 'exam_schedule_teaching_assistants', 'exam_id', 'ta_id');
    }

    public function lastExamSchedule()
    {
        return $this->hasOne(LastExamSchedule::class, 'exam_id', 'exam_id');
    }

    // Clear hall_id and subgroup_id fields
    public static function clearHallAndSubgroup()
    {
        self::query()->update([
            'hall_id' => null,
            'subgroup_id' => null,
        ]);
    }
}
