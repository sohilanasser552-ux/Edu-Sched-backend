<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LastExamSchedule extends Model
{
    use HasFactory;

    // Specify the table name if it doesn't follow Laravel's naming convention
    protected $table = 'last_exam_schedule';
    protected $primaryKey = 'id';
    public $timestamps = true;

    // Allow all attributes for quick inserts
    protected $guarded = [];

    protected $casts = [
        'ta_ids' => 'array'
    ];

    public function examHall()
    {
        return $this->belongsTo(ExamHall::class, 'hall_id', 'hall_id');
    }
}
