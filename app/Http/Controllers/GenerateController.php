<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

// Models
use App\Models\StudyGroup;
use App\Models\Subgroup;
use App\Models\ExamHall;
use App\Models\StudySubject;
use App\Models\TeachingAssistant;
use App\Models\LastExamSchedule;
use App\Models\ExamScheduleTeachingAssistant;
use App\Models\SchedulingError;
use App\Models\ExamSchedule;

class GenerateController extends Controller
{
    private $errorLogs = []; // Store errors in memory for preview mode
    
    // Error categories and codes
    const ERROR_CATEGORIES = [
        'RESOURCE_SHORTAGE' => 'Resource shortage',
        'CONSTRAINT_VIOLATION' => 'Constraint violation',
        'DATA_INTEGRITY' => 'Data integrity issue',
        'OPTIMIZATION_WARNING' => 'Optimization warning'
    ];
    
    const ERROR_CODES = [
        'INSUFFICIENT_HALL_CAPACITY' => 'E001',
        'INSUFFICIENT_TAS' => 'E002',
        'HALL_TIME_CONFLICT' => 'E003',
        'TA_TIME_CONFLICT' => 'E004',
        'GROUP_DAILY_LIMIT_EXCEEDED' => 'E005',
        'TA_DAY_OFF_CONFLICT' => 'E006',
        'MISSING_GROUP_DATA' => 'E007',
        'INVALID_TIME_RANGE' => 'E008',
        'SUBGROUP_CREATION_FAILED' => 'E009',
        'UNSCHEDULED_COMBINATION' => 'E010',
        'UNASSIGNED_STUDENTS' => 'E011',
        'SUBOPTIMAL_HALL_USAGE' => 'W001',
        'TA_WORKLOAD_IMBALANCE' => 'W002'
    ];

    /**
     * Resolve descriptive error code to short db-friendly code (<=10 chars).
     */
    private function resolveErrorCode(string $code): string
    {
        return self::ERROR_CODES[$code] ?? (strlen($code) > 10 ? substr($code, 0, 10) : $code);
    }

    /* =========================== Helper: Format Errors for API ============================ */
    private function formatErrorForResponse($error): array
    {
        // Determine if model or array
        $isArray = is_array($error);
        $examId = $isArray ? ($error['exam_id'] ?? null) : $error->exam_id;
        $groupId = $isArray ? ($error['group_id'] ?? null) : ($error->group_id ?? null);
        $subgroupId = $isArray ? ($error['subgroup_id'] ?? null) : ($error->subgroup_id ?? null);
        $hallId = $isArray ? ($error['hall_id'] ?? null) : ($error->hall_id ?? null);
        $taId = $isArray ? ($error['ta_id'] ?? null) : ($error->ta_id ?? null);
        $subjectId = $isArray ? ($error['subject_id'] ?? null) : ($error->subject_id ?? null);

        // Fetch names only if id present
        $examDetails = $examId ? ExamSchedule::find($examId) : null;
        $groupName = $groupId ? optional(StudyGroup::find($groupId))->group_name : null;
        $subgroupName = $subgroupId ? optional(Subgroup::find($subgroupId))->subgroup_name : null;
        $hallName = $hallId ? optional(ExamHall::find($hallId))->hall_name : null;
        $taName = $taId ? optional(TeachingAssistant::find($taId))->ta_name : null;
        $subjectName = $subjectId ? optional(StudySubject::find($subjectId))->subject_name : null;

        return [
            'exam' => $examDetails ? [
                'day' => Carbon::parse($examDetails->exam_date)->format('l'),
                'date' => $examDetails->exam_date,
                'start_time' => $examDetails->start_time ?? ($examDetails->exam_time_start ?? null),
                'end_time' => $examDetails->end_time ?? ($examDetails->exam_time_end ?? null)
            ] : null,
            'group' => $groupName,
            'subgroup' => $subgroupName,
            'hall' => $hallName,
            'ta' => $taName,
            'subject' => $subjectName,
            'error_category' => $isArray ? ($error['error_category'] ?? 'UNKNOWN') : $error->error_category,
            'error_code' => $isArray ? ($error['error_code'] ?? 'E999') : $error->error_code,
            'message' => $isArray ? ($error['error_message'] ?? $error['message']) : $error->error_message,
            'severity' => $isArray ? ($error['severity'] ?? 'MEDIUM') : $error->severity,
            'created_at' => $isArray ? ($error['created_at'] ?? now()) : $error->created_at
        ];
    }

    /* =========================== Entry Point ============================ */

    /**
     * POST /generate-exam-schedule
     * Optional request param preview=true to generate without persisting.
     */
    public function generate(Request $request)
    {
        $preview = $request->boolean('preview', false);
        $started = microtime(true);
        $this->errorLogs = []; // Reset error logs

        try {
            /* ---------- 1. Pull Data ---------- */
            $exams = ExamSchedule::with(['studyGroup.subgroups'])->get();
            $groups = StudyGroup::with('subgroups')->get();
            $halls = ExamHall::all();
            $tas = TeachingAssistant::with(['dayOffs', 'examSchedules'])->get();

            // Clear previous errors only if not in preview mode
            if (!$preview) {
                SchedulingError::clearAll();
            }

            $this->validateInput($exams, $groups, $halls, $tas);

            /* ---------- 2. Ensure Sub-Groups ---------- */
            $groups = $this->ensureSubgroups($groups, $halls, $preview);

            /* ---------- 3. Build Schedule ---------- */
            $schedule = $this->buildSchedule($exams, $groups, $halls, $tas);

            /* ---------- 4. Persist or preview ---------- */
            if ($preview) {
                // For preview mode, return in-memory errors
                $schedulingErrors = collect($this->errorLogs);
            } else {
                // Start transaction only when we need to persist
                DB::beginTransaction();
                try {
                    $this->persistSchedule($schedule);
                    $this->validateCoverage($groups, $exams, $schedule);
                    DB::commit();
                    $schedulingErrors = SchedulingError::all();
                } catch (\Exception $e) {
                    DB::rollBack();
                    throw $e;
                }
            }

            return response()->json([
                'message' => $preview ? 'Preview generated successfully' : 'Schedule generated successfully',
                'preview' => $preview,
                'took_seconds' => round(microtime(true) - $started, 2),
                'exam_count' => count($schedule),
                'successful_assignments' => count($schedule),
                'errors' => $schedulingErrors->map(function($error) {
                    return $this->formatErrorForResponse($error);
                }),
                'schedule' => $preview ? $schedule : null,
                'statistics' => $this->generateStatistics($schedule, $groups, $halls, $tas),
            ]);

        } catch (\Throwable $e) {
            Log::error('Exam schedule generation failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            
            return response()->json([
                'error' => 'Schedule generation failed: ' . $e->getMessage()
            ], 500);
        }
    }

    /* =========================  Helpers  =============================== */

    private function validateInput($exams, $groups, $halls, $tas): void
    {
        $errors = [];
        
        if ($exams->isEmpty()) {
            $this->logEnhancedError('DATA_INTEGRITY', 'MISSING_GROUP_DATA', 'No exam schedules defined', null, 0, 'CRITICAL');
        }
        
        if ($groups->isEmpty()) {
            $this->logEnhancedError('DATA_INTEGRITY', 'MISSING_GROUP_DATA', 'No study groups defined', null, 0, 'CRITICAL');
        }
        
        if ($halls->isEmpty()) {
            $this->logEnhancedError('RESOURCE_SHORTAGE', 'INSUFFICIENT_HALL_CAPACITY', 'No exam halls defined', null, 0, 'CRITICAL');
        }
        
        if ($tas->isEmpty()) {
            $this->logEnhancedError('RESOURCE_SHORTAGE', 'INSUFFICIENT_TAS', 'No teaching assistants defined', null, 0, 'CRITICAL');
        }

        // Capacity validation
        $totalHallCapacity = $halls->sum('number_of_students');
        $totalStudents = $groups->sum('number_of_groups');
        
        if ($totalHallCapacity < $totalStudents) {
            $this->logEnhancedError(
                'RESOURCE_SHORTAGE', 
                'INSUFFICIENT_HALL_CAPACITY', 
                "Insufficient hall capacity: Need {$totalStudents} seats but only have {$totalHallCapacity}",
                null,
                $totalStudents - $totalHallCapacity,
                'CRITICAL'
            );
        }

        // Check for invalid time ranges
        foreach ($exams as $exam) {
            if (Carbon::parse($exam->start_time)->gte(Carbon::parse($exam->end_time))) {
                $this->logEnhancedError('DATA_INTEGRITY', 'INVALID_TIME_RANGE', "Invalid time range for exam {$exam->exam_id}", $exam->exam_id, 0, 'HIGH');
            }
        }

        if (count($this->errorLogs) > 0 && $this->hasCriticalErrors()) {
            throw new \RuntimeException('Critical validation errors prevent scheduling');
        }
    }

    /**
     * Ensure every study group fits in available halls by creating subgroups.
     */
    private function ensureSubgroups($groups, $halls, $preview = false)
    {
        $maxCap = $halls->max('number_of_students');
        
        if ($maxCap <= 0) {
            throw new \RuntimeException('Invalid hall capacity found');
        }

        foreach ($groups as $group) {
            if (!$preview) {
                // Clear old subgroups for idempotency only when not in preview
                Subgroup::where('group_id', $group->group_id)->delete();
            }

            if ($group->number_of_groups <= $maxCap) {
                // No split needed - group fits in largest hall
                continue;
            }

            // Split into subgroups
            $remaining = $group->number_of_groups;
            $subgroupIndex = 1;
            
            while ($remaining > 0) {
                $subgroupSize = min($remaining, $maxCap);
                
                try {
                    if (!$preview) {
                        Subgroup::create([
                            'name' => " {$group->group_name} Part {$subgroupIndex}",
                            'group_id' => $group->group_id,
                            'capacity' => $subgroupSize,
                        ]);
                    } else {
                        // For preview, just simulate the subgroup creation
                        $group->subgroups->push((object)[
                            'subgroup_id' => "preview_{$group->group_id}_{$subgroupIndex}",
                            'name' => " {$group->group_name} Part {$subgroupIndex}",
                            'group_id' => $group->group_id,
                            'capacity' => $subgroupSize,
                        ]);
                    }
                } catch (\Exception $e) {
                    $this->logEnhancedError(
                        'DATA_INTEGRITY', 
                        'SUBGROUP_CREATION_FAILED', 
                        "Failed to create subgroup for group {$group->group_name}: " . $e->getMessage(),
                        null,
                        $subgroupSize,
                        'HIGH'
                    );
                    continue;
                }
                
                $remaining -= $subgroupSize;
                $subgroupIndex++;
            }
        }

        // Reload groups only if not in preview mode
        if (!$preview) {
            return StudyGroup::with('subgroups')->get();
        }
        
        return $groups;
    }

    /** Build schedule with improved error handling and conflict resolution */
    private function buildSchedule($exams, $groups, $halls, $tas): array
    {
        $entries = [];
        $hallBookings = [];   // hall_id => date => [[start,end], ...]
        $groupDayBooked = []; // group_id => date => count
        $subgroupDayBooked = []; // subgroup_id => date => true
        $taBookings = [];     // ta_id => date => [[start,end], ...]

        // Sort exams by priority (earlier dates first, then by duration)
        $sortedExams = $exams->sortBy([
            ['exam_date', 'asc'],
            ['start_time', 'asc']
        ]);

        foreach ($sortedExams as $exam) {
            $group = $groups->firstWhere('group_id', $exam->group_id);
            if (!$group) {
                $this->logEnhancedError(
                    'DATA_INTEGRITY', 
                    'MISSING_GROUP_DATA', 
                    "Unknown group ID: {$exam->group_id} for exam {$exam->exam_id}",
                    $exam->exam_id,
                    0,
                    'HIGH'
                );
                continue;
            }

            $dateStr = Carbon::parse($exam->exam_date)->toDateString();
            
            // Check group day conflict
            $currentDayBookings = $groupDayBooked[$group->group_id][$dateStr] ?? 0;
            $maxSubgroupsPerDay = max(1, floor($group->subgroups->count() ?: 1));
            
            if ($currentDayBookings >= $maxSubgroupsPerDay) {
                $this->logEnhancedError(
                    'CONSTRAINT_VIOLATION',
                    'GROUP_DAILY_LIMIT_EXCEEDED',
                    "Group {$group->group_id} exceeds maximum exams per day on {$dateStr}",
                    $exam->exam_id,
                    $group->number_of_groups,
                    'MEDIUM'
                );
                continue;
            }

            // Determine which subgroups to use
            $examGroups = $this->selectExamGroups($exam, $group, $dateStr, $subgroupDayBooked);
            if ($examGroups->isEmpty()) {
                $this->logEnhancedError(
                    'RESOURCE_SHORTAGE',
                    'INSUFFICIENT_HALL_CAPACITY',
                    "No available subgroups for exam {$exam->exam_id}",
                    $exam->exam_id,
                    $group->number_of_groups,
                    'HIGH'
                );
                continue;
            }

            // Allocate halls using improved algorithm
            $hallAllocation = $this->allocateHalls($examGroups, $halls);
            if (empty($hallAllocation)) {
                $totalNeeded = $examGroups->sum(fn($g) => $g->capacity ?? $g->number_of_groups);
                $this->logEnhancedError(
                    'RESOURCE_SHORTAGE',
                    'INSUFFICIENT_HALL_CAPACITY',
                    "No suitable halls found for exam {$exam->exam_id}",
                    $exam->exam_id,
                    $totalNeeded,
                    'HIGH'
                );
                continue;
            }

            $startTime = Carbon::parse($exam->start_time)->format('H:i:s');
            $endTime = Carbon::parse($exam->end_time)->format('H:i:s');

            // Check hall conflicts
            $conflictingHalls = [];
            foreach ($hallAllocation as $allocation) {
                $hallId = $allocation['hall_id'];
                if ($this->hasTimeConflict($hallBookings[$hallId][$dateStr] ?? [], $startTime, $endTime)) {
                    $conflictingHalls[] = $hallId;
                }
            }

            if (!empty($conflictingHalls)) {
                $this->logEnhancedError(
                    'CONSTRAINT_VIOLATION',
                    'HALL_TIME_CONFLICT',
                    "Hall scheduling conflict on {$dateStr} (" . Carbon::parse($exam->exam_date)->format('l') . ") at {$startTime}-{$endTime}",
                    $exam->exam_id,
                    array_sum(array_column($hallAllocation, 'size')),
                    'HIGH'
                );
                continue;
            }

            // Calculate required TAs
            $totalStudents = array_sum(array_column($hallAllocation, 'size'));
            $requiredTAs = max(1, (int) ceil($totalStudents / 30));

            // Select available TAs
            $availableTAs = $this->selectAvailableTAs($tas, $dateStr, $startTime, $endTime, $requiredTAs, $taBookings);
            
            if (count($availableTAs) < $requiredTAs) {
                $shortage = $totalStudents - (count($availableTAs) * 30);
                $this->logEnhancedError(
                    'RESOURCE_SHORTAGE',
                    'INSUFFICIENT_TAS',
                    "Insufficient TAs for exam {$exam->exam_id}. Need {$requiredTAs}, got " . count($availableTAs),
                    $exam->exam_id,
                    max(0, $shortage),
                    'MEDIUM'
                );
            }

            // Record successful allocation
            foreach ($hallAllocation as $allocation) {
                $hallId = $allocation['hall_id'];
                $hallBookings[$hallId][$dateStr][] = [$startTime, $endTime];
                
                $entries[] = [
                    'exam_id' => $exam->exam_id,
                    'group_id' => $allocation['group_id'],
                    'subgroup_id' => $allocation['subgroup_id'] ?? null,
                    'subject_id' => $exam->subject_id,
                    'hall_id' => $hallId,
                    'ta_ids' => $availableTAs,
                    'size' => $allocation['size'],
                    'exam_date' => $exam->exam_date,
                    'start_time' => $startTime,
                    'end_time' => $endTime,
                ];
            }

            // Update bookings
            foreach ($availableTAs as $taId) {
                $taBookings[$taId][$dateStr][] = [$startTime, $endTime];
            }
            // Mark selected subgroups as booked for this date
            foreach ($examGroups as $sg) {
                $subgroupDayBooked[$sg->subgroup_id][$dateStr] = true;
            }
            
            $groupDayBooked[$group->group_id][$dateStr] = $currentDayBookings + 1;
        }

        return $entries;
    }

    /**
     * Select appropriate exam groups (subgroups) for an exam
     */
    private function selectExamGroups($exam, $group, $dateStr, $subgroupDayBooked)
    {
            if ($exam->subgroup_id) {
                // Specific subgroup requested
                $subgroup = $group->subgroups->firstWhere('subgroup_id', $exam->subgroup_id);
                return $subgroup ? collect([$subgroup]) : collect();
            }

    // No specific subgroup requested – pick one that is not yet booked on this day
    if ($group->subgroups->isNotEmpty()) {
        $availableSubgroups = $group->subgroups->filter(function($subgroup) use ($dateStr, $subgroupDayBooked) {
            return !isset($subgroupDayBooked[$subgroup->subgroup_id][$dateStr]);
        });
        if ($availableSubgroups->isNotEmpty()) {
            // Choose the largest to maximise hall usage (could be changed to round-robin if desired)
            $chosen = $availableSubgroups->sortByDesc('capacity')->first();
            return collect([$chosen]);
        }
    }

    // Use main group if no subgroups available
            return collect([$group]);
    }

    /**
     * Improved hall allocation using Best-Fit Decreasing algorithm
     */
    private function allocateHalls($examGroups, $halls): array
    {
        $allocations = [];
        $availableHalls = $halls->sortBy('number_of_students')->values();

        // Sort groups by size (descending)
        $sortedGroups = $examGroups->sortByDesc(fn($g) => $g->capacity ?? $g->number_of_groups);

        foreach ($sortedGroups as $group) {
            $requiredCapacity = $group->capacity ?? $group->number_of_groups;
            
            // Find the smallest hall that can accommodate this group
            $suitableHallIndex = null;
            foreach ($availableHalls as $index => $hall) {
                if ($hall->number_of_students >= $requiredCapacity) {
                    $suitableHallIndex = $index;
                    break;
                }
            }

            if ($suitableHallIndex === null) {
                // No suitable hall found
                return [];
            }

            $selectedHall = $availableHalls->pull($suitableHallIndex);
            
            $allocations[] = [
                'group_id' => $group->group_id,
                'subgroup_id' => $group->subgroup_id ?? null,
                'hall_id' => $selectedHall->hall_id,
                'size' => $requiredCapacity,
            ];
        }

        return $allocations;
    }

    /**
     * Improved TA prioritization with better sorting logic
     */
    private function prioritizeTAs($tas)
    {
        return $tas->sort(function($a, $b) {
            // Priority calculation (lower number = higher priority)
            $getPriority = function($ta) {
                $status = strtolower(trim($ta->status));
                $role = strtolower(trim($ta->role));
                
                if ($status === 'reserve' && $role === 'teaching assistant') return 0;
                if ($status === 'basic' && $role === 'teaching assistant') return 1;
                if ($status === 'reserve' && $role === 'doctor') return 2;
                if ($status === 'basic' && $role === 'doctor') return 3;
                return 4; // other combinations
            };

            $priorityDiff = $getPriority($a) - $getPriority($b);
            if ($priorityDiff !== 0) {
                return $priorityDiff;
            }

            // Same priority - sort by join date (older first)
            return Carbon::parse($a->join_date)->lt(Carbon::parse($b->join_date)) ? -1 : 1;
        })->values();
    }


    /**
     * Select available TAs with improved conflict checking
     */
    private function selectAvailableTAs($tas, $date, $startTime, $endTime, $required, &$taBookings): array
    {
        $selected = [];
        $dayName = Carbon::parse($date)->format('l');
        $dateStr = Carbon::parse($date)->toDateString();
        
        $prioritizedTAs = $this->prioritizeTAs($tas);

        foreach ($prioritizedTAs as $ta) {
            if (count($selected) >= $required) break;

            // Check if TA has day off
            $hasDayOff = $ta->dayOffs->contains(function($dayOff) use ($dayName, $dateStr) {
                $dayOffValue = $dayOff->day_off instanceof \DateTimeInterface 
                    ? $dayOff->day_off->toDateString() 
                    : (string) $dayOff->day_off;
                
                return $dayOffValue === $dateStr || $dayOffValue === $dayName;
            });

            if ($hasDayOff) continue;

            // Check for time conflicts
            if ($this->hasTimeConflict($taBookings[$ta->ta_id][$dateStr] ?? [], $startTime, $endTime)) {
                continue;
            }

            $selected[] = $ta->ta_id;
        }

        return $selected;
    }

    /**
     * Improved time conflict detection
     */
    private function hasTimeConflict(array $existingBookings, string $newStart, string $newEnd): bool
    {
        foreach ($existingBookings as [$bookedStart, $bookedEnd]) {
            // Check for overlap: not (new_end <= booked_start OR new_start >= booked_end)
            if (!($newEnd <= $bookedStart || $newStart >= $bookedEnd)) {
                return true;
            }
        }
        return false;
    }

    /* ---------------------- Persistence & Validation ---------------------- */

    /**
     * Persist schedule with improved error handling
     */
    private function persistSchedule($entries): void
    {
        try {
            // Clear previous schedules
            LastExamSchedule::query()->delete();
            ExamScheduleTeachingAssistant::query()->delete();

            foreach ($entries as $entry) {
                // Create schedule entry
                LastExamSchedule::create([
                    'exam_id' => $entry['exam_id'],
                    'hall_id' => $entry['hall_id'],
                    'group_id' => $entry['group_id'],
                    'subgroup_id' => $entry['subgroup_id'],
                    'ta_ids' => json_encode($entry['ta_ids']),
                ]);

                // Create TA assignments
                foreach ($entry['ta_ids'] as $taId) {
                    ExamScheduleTeachingAssistant::create([
                        'exam_id' => $entry['exam_id'],
                        'ta_id' => $taId,
                    ]);
                }
            }
        } catch (\Exception $e) {
            Log::error('Failed to persist schedule', ['error' => $e->getMessage()]);
            throw new \RuntimeException('Failed to save schedule: ' . $e->getMessage());
        }
    }

    /**
     * Validate that all required combinations are covered
     */
    private function validateCoverage($groups, $exams, $entries): void
    {
        $scheduledCombinations = collect($entries)->map(function($entry) {
            return $entry['group_id'] . '-' . $entry['subject_id'];
        })->unique();

        $requiredCombinations = collect();
        foreach ($groups as $group) {
            foreach ($exams as $exam) {
                if ($exam->group_id === $group->group_id) {
                    $requiredCombinations->push($group->group_id . '-' . $exam->subject_id);
                }
            }
        }

        $missing = $requiredCombinations->diff($scheduledCombinations);
        foreach ($missing as $combination) {
            [$groupId, $subjectId] = explode('-', $combination);
            $groupName = optional(StudyGroup::find($groupId))->group_name ?? "Group {$groupId}";
            $subjectName = optional(StudySubject::find($subjectId))->subject_name ?? "Subject {$subjectId}";
            $this->logEnhancedError(
                'RESOURCE_SHORTAGE',
                'UNSCHEDULED_COMBINATION',
                "Unscheduled combination: {$groupName} - {$subjectName}",
                null,
                0,
                'HIGH',
                [
                    'group_id' => (int)$groupId,
                    'subject_id' => (int)$subjectId,
                    'group_name' => $groupName,
                    'subject_name' => $subjectName
                ]
            );
        }

        // Check for unassigned students
        foreach ($groups as $group) {
            $totalStudents = $group->number_of_groups;
            $scheduledStudents = collect($entries)
                ->where('group_id', $group->group_id)
                ->sum('size');
                
            if ($scheduledStudents < $totalStudents) {
                $unassigned = $totalStudents - $scheduledStudents;
                $this->logEnhancedError(
                    'RESOURCE_SHORTAGE',
                    'UNASSIGNED_STUDENTS',
                    "Unassigned students in group {$group->group_id}: {$unassigned} students",
                    null,
                    $unassigned,
                    'HIGH'
                );
            }
        }
    }
// Add these enhanced methods to your GenerateController class

/**
 * Enhanced error logging with comprehensive analysis
 */
private function logEnhancedError(
    string $category,
    string $errorCode,
    string $message,
    ?int $examId = null,
    int $affectedStudents = 0,
    string $severity = 'MEDIUM',
    array $context = []
): void {
    $errorData = [
        'exam_id' => $examId,
        'group_id' => $context['group_id'] ?? null,
        'subgroup_id' => $context['subgroup_id'] ?? null,
        'hall_id' => $context['hall_id'] ?? null,
        'ta_id' => $context['ta_id'] ?? null,
        'subject_id' => $context['subject_id'] ?? null,
        
        'error_category' => $category,
        'error_code' => $this->resolveErrorCode($errorCode),
        'error_message' => $message,
        
        'root_cause' => $this->getRootCause($errorCode),
        'immediate_cause' => $this->getImmediateCause($errorCode, $context),
        'contributing_factors' => json_encode($this->getContributingFactors($errorCode, $context)),
        
        'severity' => $severity,
        'affected_students' => $affectedStudents,
        'affected_groups' => json_encode($context['affected_groups'] ?? []),
        'affected_resources' => json_encode($this->getAffectedResources($context)),
        
        'resolution_steps' => $this->getResolutionSteps($errorCode),
        'manual_intervention_required' => $this->requiresManualIntervention($errorCode),
        
        'exam_date' => $context['exam_date'] ?? null,
        'exam_time_start' => $context['start_time'] ?? null,
        'exam_time_end' => $context['end_time'] ?? null,
        'conflict_type' => $this->getConflictType($errorCode),
        
        'conflicting_exam_id' => $context['conflicting_exam_id'] ?? null,
        'conflicting_resource_id' => $context['conflicting_resource_id'] ?? null,
        'conflicting_resource_type' => $context['conflicting_resource_type'] ?? null,
        
        'business_impact' => $this->assessBusinessImpact($errorCode, $affectedStudents),
        'student_experience_impact' => $this->assessStudentImpact($errorCode, $affectedStudents),
        
        'detection_method' => $context['detection_method'] ?? 'ALLOCATION',
        'error_source' => $context['source_method'] ?? debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? 'unknown',
        
        'created_at' => now()
    ];

    // Add to in-memory log for preview mode
    $this->errorLogs[] = $errorData;

    // Save to database if not in preview mode
    if (!request()->boolean('preview', false)) {
        try {
            // Persist with short error_code
            SchedulingError::create($errorData);
            // Use short code for pattern check
            $this->checkErrorPatterns($errorData['error_code']);
        } catch (\Exception $e) {
            Log::error('Failed to log scheduling error to database', [
                'original_message' => $message,
                'error' => $e->getMessage()
            ]);
        }
    }

    // Always log to Laravel log with context
    Log::warning("Scheduling Error [{$severity}]: {$message}", [
        'category' => $category,
        'code' => $errorCode,
        'exam_id' => $examId,
        'affected_students' => $affectedStudents,
        'context' => $context
    ]);
}

/**
 * Get immediate cause of the error (what directly triggered it)
 */
private function getImmediateCause(string $errorCode, array $context): string
{
    $immediateCauses = [
        'INSUFFICIENT_HALL_CAPACITY' => $this->getCapacityImmediateCause($context),
        'INSUFFICIENT_TAS' => $this->getTAImmediateCause($context),
        'HALL_TIME_CONFLICT' => $this->getHallConflictCause($context),
        'TA_TIME_CONFLICT' => $this->getTAConflictCause($context),
        'GROUP_DAILY_LIMIT_EXCEEDED' => $this->getGroupLimitCause($context),
        'TA_DAY_OFF_CONFLICT' => $this->getTADayOffCause($context),
        'MISSING_GROUP_DATA' => $this->getMissingDataCause($context),
        'INVALID_TIME_RANGE' => $this->getTimeRangeCause($context),
        'UNSCHEDULED_COMBINATION' => $this->getUnscheduledCause($context),
    ];

    return $immediateCauses[$errorCode] ?? 'Direct cause analysis not available';
}

/**
 * Get contributing factors for the error
 */
private function getContributingFactors(string $errorCode, array $context): array
{
    $factors = [];
    
    switch ($errorCode) {
        case 'INSUFFICIENT_HALL_CAPACITY':
            $factors[] = 'High student enrollment in affected groups';
            if (isset($context['peak_time'])) {
                $factors[] = 'Peak exam scheduling time';
            }
            $factors[] = 'Limited number of large capacity halls';
            break;
            
        case 'INSUFFICIENT_TAS':
            $factors[] = 'High TA absence rate on scheduled date';
            $factors[] = 'Multiple concurrent exams requiring TAs';
            if (isset($context['special_requirements'])) {
                $factors[] = 'Special subject requirements for qualified TAs';
            }
            break;
            
        case 'HALL_TIME_CONFLICT':
            $factors[] = 'Dense exam scheduling in limited time slots';
            $factors[] = 'Insufficient buffer time between exams';
            break;
            
        case 'GROUP_DAILY_LIMIT_EXCEEDED':
            $factors[] = 'Compressed exam schedule';
            $factors[] = 'Limited available exam dates';
            break;
    }
    
    return $factors;
}

/**
 * Determine affected resources
 */
private function getAffectedResources(array $context): array
{
    $resources = [];
    
    if (isset($context['hall_id'])) {
        $resources['halls'] = [$context['hall_id']];
    }
    if (isset($context['ta_ids'])) {
        $resources['teaching_assistants'] = $context['ta_ids'];
    }
    if (isset($context['group_id'])) {
        $resources['study_groups'] = [$context['group_id']];
    }
    
    return $resources;
}

/**
 * Assess business impact of the error
 */
private function assessBusinessImpact(string $errorCode, int $affectedStudents): string
{
    $criticalErrors = ['INSUFFICIENT_HALL_CAPACITY', 'MISSING_GROUP_DATA'];
    $highImpactErrors = ['INSUFFICIENT_TAS', 'UNSCHEDULED_COMBINATION'];
    
    if (in_array($errorCode, $criticalErrors) || $affectedStudents > 100) {
        return 'CRITICAL';
    } elseif (in_array($errorCode, $highImpactErrors) || $affectedStudents > 50) {
        return 'HIGH';
    } elseif ($affectedStudents > 20) {
        return 'MEDIUM';
    } else {
        return 'LOW';
    }
}

/**
 * Assess student experience impact
 */
private function assessStudentImpact(string $errorCode, int $affectedStudents): string
{
    $majorImpactErrors = ['UNSCHEDULED_COMBINATION', 'INSUFFICIENT_HALL_CAPACITY'];
    
    if (in_array($errorCode, $majorImpactErrors)) {
        return 'MAJOR';
    } elseif ($affectedStudents > 50) {
        return 'MODERATE';
    } elseif ($affectedStudents > 0) {
        return 'MINOR';
    } else {
        return 'NONE';
    }
}

/**
 * Determine conflict type based on error code
 */
private function getConflictType(string $errorCode): ?string
{
    $conflictTypes = [
        'HALL_TIME_CONFLICT' => 'TIME_OVERLAP',
        'TA_TIME_CONFLICT' => 'TIME_OVERLAP',
        'INSUFFICIENT_HALL_CAPACITY' => 'CAPACITY_EXCEEDED',
        'INSUFFICIENT_TAS' => 'RESOURCE_UNAVAILABLE',
        'TA_DAY_OFF_CONFLICT' => 'RESOURCE_UNAVAILABLE',
        'GROUP_DAILY_LIMIT_EXCEEDED' => 'CONSTRAINT_VIOLATED',
        'MISSING_GROUP_DATA' => 'DATA_MISSING',
        'INVALID_TIME_RANGE' => 'DATA_MISSING',
    ];

    return $conflictTypes[$errorCode] ?? null;
}

/**
 * Check if manual intervention is required
 */
private function requiresManualIntervention(string $errorCode): bool
{
    $autoResolvable = ['SUBOPTIMAL_HALL_USAGE', 'TA_WORKLOAD_IMBALANCE'];
    return !in_array($errorCode, $autoResolvable);
}

/**
 * Check for error patterns and trends
 */
private function checkErrorPatterns(string $errorCode): void
{
    try {
        // Count recent occurrences of this error code
        $recentCount = SchedulingError::where('error_code', $errorCode)
            ->where('created_at', '>=', now()->subHours(24))
            ->count();

        if ($recentCount >= 5) { // Threshold for pattern detection
            $this->recordErrorPattern($errorCode, $recentCount);
        }
    } catch (\Exception $e) {
        Log::warning('Failed to check error patterns', ['error' => $e->getMessage()]);
    }
}

/**
 * Record detected error pattern
 */
private function recordErrorPattern(string $errorCode, int $frequency): void
{
    $patternName = "High frequency {$errorCode}";
    
    // Use updateOrCreate to avoid duplicates
    DB::table('error_patterns')->updateOrCreate(
        ['pattern_name' => $patternName],
        [
            'error_codes' => json_encode([$errorCode]),
            'frequency_threshold' => 5,
            'time_window_hours' => 24,
            'pattern_description' => "Error code {$errorCode} occurred {$frequency} times in the last 24 hours",
            'recommended_action' => $this->getPatternRecommendation($errorCode),
            'pattern_detected_at' => now()
        ]
    );
}

/**
 * Get recommendation for error patterns
 */
private function getPatternRecommendation(string $errorCode): string
{
    $recommendations = [
        'INSUFFICIENT_HALL_CAPACITY' => 'Consider adding more exam halls or scheduling exams across more days',
        'INSUFFICIENT_TAS' => 'Review TA availability and consider hiring additional teaching assistants',
        'HALL_TIME_CONFLICT' => 'Implement better time slot management or increase buffer times between exams',
        'TA_TIME_CONFLICT' => 'Review TA scheduling algorithm and ensure proper workload distribution',
    ];

    return $recommendations[$errorCode] ?? 'Review system configuration and resource allocation';
}

// Helper methods for immediate cause analysis
private function getCapacityImmediateCause(array $context): string
{
    $needed = $context['capacity_needed'] ?? 'unknown';
    $available = $context['capacity_available'] ?? 'unknown';
    return "Required capacity: {$needed}, Available capacity: {$available}";
}

private function getTAImmediateCause(array $context): string
{
    $needed = $context['tas_needed'] ?? 'unknown';
    $available = $context['tas_available'] ?? 'unknown';
    return "Required TAs: {$needed}, Available TAs: {$available}";
}

private function getHallConflictCause(array $context): string
{
    $hall = $context['hall_id'] ?? 'unknown';
    $time = $context['conflict_time'] ?? 'unknown';
    return "Hall {$hall} already booked at {$time}";
}

private function getTAConflictCause(array $context): string
{
    $ta = $context['ta_id'] ?? 'unknown';
    $time = $context['conflict_time'] ?? 'unknown';
    return "TA {$ta} already assigned at {$time}";
}

private function getGroupLimitCause(array $context): string
{
    $group = $context['group_id'] ?? 'unknown';
    $current = $context['current_bookings'] ?? 'unknown';
    $limit = $context['daily_limit'] ?? 'unknown';
    return "Group {$group} has {$current} bookings, limit is {$limit}";
}

private function getTADayOffCause(array $context): string
{
    $ta = $context['ta_id'] ?? 'unknown';
    $date = $context['exam_date'] ?? 'unknown';
    return "TA {$ta} has scheduled day off on {$date}";
}

private function getMissingDataCause(array $context): string
{
    $missing = $context['missing_field'] ?? 'unknown data';
    return "Missing required data: {$missing}";
}

private function getTimeRangeCause(array $context): string
{
    $start = $context['start_time'] ?? 'unknown';
    $end = $context['end_time'] ?? 'unknown';
    return "Invalid time range: {$start} to {$end}";
}

private function getUnscheduledCause(array $context): string
{
    $group = $context['group_id'] ?? 'unknown';
    $subject = $context['subject_id'] ?? 'unknown';
    return "Could not find available slot for Group {$group} - Subject {$subject}";
}

    /**
     * Get root cause description for error codes
     */
    private function getRootCause(string $errorCode): string
    {
        $rootCauses = [
            'INSUFFICIENT_HALL_CAPACITY' => 'Total hall capacity is less than required student capacity',
            'INSUFFICIENT_TAS' => 'Not enough teaching assistants available for the scheduled time',
            'HALL_TIME_CONFLICT' => 'Multiple exams scheduled in same hall at overlapping times',
            'TA_TIME_CONFLICT' => 'Teaching assistant assigned to multiple exams at same time',
            'GROUP_DAILY_LIMIT_EXCEEDED' => 'Study group scheduled for more exams than allowed per day',
            'TA_DAY_OFF_CONFLICT' => 'Teaching assistant scheduled on their designated day off',
            'MISSING_GROUP_DATA' => 'Required study group or exam data is missing or invalid',
            'INVALID_TIME_RANGE' => 'Exam start time is after or equal to end time',
            'SUBGROUP_CREATION_FAILED' => 'Unable to create necessary subgroups for large study groups',
            'UNSCHEDULED_COMBINATION' => 'Required group-subject combination could not be scheduled',
            'UNASSIGNED_STUDENTS' => 'Some students in the group could not be assigned to any exam slot'
        ];

        return $rootCauses[$errorCode] ?? 'Unknown root cause';
    }

    /**
     * Get resolution steps for error codes
     */
    private function getResolutionSteps(string $errorCode): string
    {
        $resolutionSteps = [
            'INSUFFICIENT_HALL_CAPACITY' => 'Add more exam halls or increase capacity of existing halls',
            'INSUFFICIENT_TAS' => 'Recruit more teaching assistants or adjust TA schedules',
            'HALL_TIME_CONFLICT' => 'Reschedule conflicting exams to different times or halls',
            'TA_TIME_CONFLICT' => 'Assign different TAs or reschedule one of the conflicting exams',
            'GROUP_DAILY_LIMIT_EXCEEDED' => 'Spread exams across more days or create more subgroups',
            'TA_DAY_OFF_CONFLICT' => 'Assign a different TA or reschedule the exam',
            'MISSING_GROUP_DATA' => 'Verify and complete all required study group and exam data',
            'INVALID_TIME_RANGE' => 'Correct the exam start and end times',
            'SUBGROUP_CREATION_FAILED' => 'Check database permissions and group data integrity',
            'UNSCHEDULED_COMBINATION' => 'Add more time slots or increase resource availability',
            'UNASSIGNED_STUDENTS' => 'Increase hall capacity or add additional exam sessions'
        ];

        return $resolutionSteps[$errorCode] ?? 'Contact system administrator for assistance';
    }

    /**
     * Check if there are critical errors that prevent scheduling
     */
    private function hasCriticalErrors(): bool
    {
        foreach ($this->errorLogs as $error) {
            if (($error['severity'] ?? 'MEDIUM') === 'CRITICAL') {
                return true;
            }
        }
        return false;
    }

    /**
     * Generate comprehensive statistics about the scheduling process
     */
    private function generateStatistics($schedule, $groups, $halls, $tas): array
    {
        $totalExams = count($schedule);
        $totalStudents = $groups->sum('number_of_groups');
        $scheduledStudents = collect($schedule)->sum('size');
        $utilizationRate = $totalStudents > 0 ? round(($scheduledStudents / $totalStudents) * 100, 2) : 0;

        // Hall utilization
        $usedHalls = collect($schedule)->pluck('hall_id')->unique()->count();
        $totalHalls = $halls->count();
        $hallUtilization = $totalHalls > 0 ? round(($usedHalls / $totalHalls) * 100, 2) : 0;

        // TA utilization
        $usedTAs = collect($schedule)->flatMap(fn($entry) => $entry['ta_ids'])->unique()->count();
        $totalTAs = $tas->count();
        $taUtilization = $totalTAs > 0 ? round(($usedTAs / $totalTAs) * 100, 2) : 0;

        // Time slot distribution
        $timeSlots = collect($schedule)->groupBy(function($entry) {
            return $entry['exam_date'] . ' ' . $entry['start_time'];
        })->map->count();

        return [ // old mapping removed by new formatter
            'total_exams_scheduled' => $totalExams,
            'total_students' => $totalStudents,
            'scheduled_students' => $scheduledStudents,
            'unscheduled_students' => max(0, $totalStudents - $scheduledStudents),
            'student_utilization_rate' => $utilizationRate . '%',
            'hall_stats' => [
                'total_halls' => $totalHalls,
                'used_halls' => $usedHalls,
                'utilization_rate' => $hallUtilization . '%'
            ],
            'ta_stats' => [
                'total_tas' => $totalTAs,
                'used_tas' => $usedTAs,
                'utilization_rate' => $taUtilization . '%'
            ],
            'time_slot_distribution' => $timeSlots->toArray(),
            'peak_concurrent_exams' => $timeSlots->max(),
            'error_summary' => [
                'total_errors' => count($this->errorLogs),
                'critical_errors' => collect($this->errorLogs)->where('severity', 'CRITICAL')->count(),
                'high_errors' => collect($this->errorLogs)->where('severity', 'HIGH')->count(),
                'medium_errors' => collect($this->errorLogs)->where('severity', 'MEDIUM')->count(),
                'warning_errors' => collect($this->errorLogs)->where('severity', 'LOW')->count(),
            ]
        ];
    }

    /**
     * Improved error logging that works in both preview and live modes
     */
    private function logError(string $message, ?int $examId = null, int $unassigned = 0, bool $forceLog = false): void
    {
        // Always add to in-memory log for preview mode
        $this->errorLogs[] = [
            'exam_id' => $examId,
            'error_message' => $message,
            'unassigned_students' => $unassigned,
            'created_at' => now()
        ];

        // Only try to save to database if we're not in preview mode or if forced
        if ($forceLog || !request()->boolean('preview', false)) {
            try {
                // Check if we're in a transaction or can create a new one
                if (DB::transactionLevel() > 0 || $forceLog) {
                    SchedulingError::create([
                        'exam_id' => $examId,
                        'error_message' => $message,
                        'unassigned_students' => $unassigned,
                        'created_at' => now()
                    ]);
                }
            } catch (\Exception $e) {
                // If database logging fails, just log to Laravel log
                Log::error('Failed to log scheduling error to database', [
                    'original_message' => $message,
                    'error' => $e->getMessage()
                ]);
            }
        }

        // Always log to Laravel log
        Log::warning('Scheduling Error: ' . $message, [
            'exam_id' => $examId,
            'unassigned_students' => $unassigned
        ]);
    }
}