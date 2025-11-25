<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Log;
use App\Models\LastExamSchedule;
use App\Models\ExamSchedule;
use App\Models\ExamHall;
use App\Models\StudyGroup;
use App\Models\Subgroup;
use App\Models\StudySubject;
use App\Models\TeachingAssistant;

class FullScheduleController extends Controller
{
    /**
     * GET /full-exam-schedules
     * Returns a combined payload with:
     *  - last_exam_schedule rows (expanded with related entities)
     *  - all exam_schedules (raw)
     *  - all exam_halls (raw)
     */
    public function index()
    {
        try {
            // 1) Expanded last exam schedule entries
            $lastEntries = LastExamSchedule::all()->map(function ($entry) {
                return [
                    'exam_id'   => $entry->exam_id,
                    'hall_id'   => $entry->hall_id,
                    'group_id'  => $entry->group_id,
                    'subgroup_id' => $entry->subgroup_id,
                    'ta_ids'    => $entry->ta_ids ?? [],
                    'hall'      => optional(ExamHall::find($entry->hall_id))->only(['hall_id','hall_name','number_of_students']),
                    'group'     => optional(StudyGroup::find($entry->group_id))->only(['group_id','group_name']),
                    'subgroup'  => optional(Subgroup::find($entry->subgroup_id))->only(['subgroup_id','subgroup_name','name']),
                    'subject'   => optional(StudySubject::find(optional(ExamSchedule::find($entry->exam_id))->subject_id))->only(['subject_id','subject_name']),
                    // Exam timing details from exam_schedule
                    'exam_day'  => optional(ExamSchedule::find($entry->exam_id))->exam_day,
                    'exam_date' => optional(ExamSchedule::find($entry->exam_id))->exam_date,
                    'start_time'=> optional(ExamSchedule::find($entry->exam_id))->start_time,
                    'end_time'  => optional(ExamSchedule::find($entry->exam_id))->end_time,
                    'duration'  => optional(ExamSchedule::find($entry->exam_id))->duration,
                    'teaching_assistants' => (function() use ($entry) {
                        $ids = $entry->ta_ids;
                        if (is_string($ids)) {
                            $decoded = json_decode($ids, true);
                            $ids = is_array($decoded) ? $decoded : [];
                        }
                        if (!is_array($ids)) $ids = [];
                        return TeachingAssistant::whereIn('ta_id', $ids)->get(['ta_id','name']);
                    })()
                ];
            });

            // 2) All exam schedule rows (raw with simple relations)
            $examSchedules = ExamSchedule::with(['studyGroup','subject'])->get();

            // 3) All halls
            $halls = ExamHall::all();

            return response()->json([
                'last_exam_schedule' => $lastEntries,
                'exam_schedule'      => $examSchedules,
                'exam_halls'         => $halls,
            ]);
        } catch (\Throwable $e) {
            Log::error('Full schedule fetch failed: '.$e->getMessage());
            return response()->json([
                'error' => 'Failed to fetch full schedule',
                'message' => $e->getMessage(),
            ], 500);
        }
    }
}
