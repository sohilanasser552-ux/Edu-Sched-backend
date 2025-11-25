<?php

namespace App\Http\Controllers;

use App\Models\LastExamSchedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class LatestExamScheduleController extends Controller
{
    /**
     * List all exam schedules with hall and subgroup details.
     *
     * @return JsonResponse
     */
    public function index()
    {
        try {
            // Since we delete all old records before inserting new ones in persistSchedule,
            // fetching *all* rows will effectively give us the latest generated schedule
            $entries = LastExamSchedule::all();

            if ($entries->isEmpty()) {
                return response()->json([
                    'data' => [],
                    'message' => 'No schedule found'
                ]);
            }

            // Build a richer response with related entities
            $result = $entries->map(function ($entry) {
                return [
                    'exam_id'   => $entry->exam_id,
                    'hall_id'   => $entry->hall_id,
                    'group_id'  => $entry->group_id,
                    'subgroup_id' => $entry->subgroup_id,
                    'ta_ids'    => $entry->ta_ids ?? [],
                    // Lazy-load names for convenience (avoid N+1 by simple queries)
                    'hall'      => optional(\App\Models\ExamHall::find($entry->hall_id))->only(['hall_id','hall_name','number_of_students']),
                    'group'     => optional(\App\Models\StudyGroup::find($entry->group_id))->only(['group_id','group_name']),
                    'subgroup'  => optional(\App\Models\Subgroup::find($entry->subgroup_id))->only(['subgroup_id','subgroup_name','name']),
                    'subject'   => optional(\App\Models\StudySubject::find($entry->exam_id))->only(['subject_id','subject_name']),
                    'teaching_assistants' => \App\Models\TeachingAssistant::whereIn('ta_id', $entry->ta_ids ?? [])->get(['ta_id','ta_name','name'])
                ];
            });

            return response()->json([
                'data' => $result,
                'message' => 'Schedule retrieved successfully'
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching latest schedule: ' . $e->getMessage());
            return response()->json([
                'error' => 'Error fetching latest schedule',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function store(Request $request)
    {
        try {
            $request->validate([
                'schedule_data' => 'required|array'
            ]);

            $schedule = LastExamSchedule::create($request->all());
            return response()->json($schedule, 201);
        } catch (\Exception $e) {
            Log::error('Error creating latest schedule: ' . $e->getMessage());
            return response()->json(['error' => 'Error creating latest schedule'], 500);
        }
    }

    public function destroy($id)
    {
        try {
            $schedule = LastExamSchedule::findOrFail($id);
            $schedule->delete();
            return response()->json(['message' => 'Latest schedule deleted successfully']);
        } catch (\Exception $e) {
            Log::error('Error deleting latest schedule: ' . $e->getMessage());
            return response()->json(['error' => 'Error deleting latest schedule'], 500);
        }
    }
}
