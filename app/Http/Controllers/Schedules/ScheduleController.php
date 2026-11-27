<?php

namespace App\Http\Controllers\Schedules;

use App\Enums\TeacherStatus;
use App\Http\Controllers\Controller;
use App\Models\ClassGroup;
use App\Models\Classroom;
use App\Models\Schedule;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Models\Workshop;
use App\Services\Schedules\ScheduleManualService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ScheduleController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly ScheduleManualService $manual,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Schedule::class);

        /** @var User $user */
        $user = $request->user();
        $scope = $user->scheduleScope();
        $sessionTeacherId = $user->linkedTeacherId();
        $canSeeDrafts = $user->can('import schedules') || $user->can('view all schedules');

        $query = Schedule::query()
            ->with([
                'schoolClass.subject:id,name,code',
                'schoolClass.classGroup:id,name,grade_level_id,academic_year_id',
                'schoolClass.classGroup.gradeLevel:id,name',
                'schoolClass.teacher:id,profile_id',
                'schoolClass.teacher.profile:id,first_name,last_name,second_last_name',
                'workshop:id,name,code',
                'teacher:id,profile_id',
                'teacher.profile:id,first_name,last_name,second_last_name',
                'classroom:id,name',
            ])
            ->orderBy('day')
            ->orderBy('start_time');

        $filterTeacherId = $request->filled('teacher_id') ? (int) $request->integer('teacher_id') : null;
        $filterGroupId = $request->filled('class_group_id') ? (int) $request->integer('class_group_id') : null;
        $filterDay = $request->filled('day') ? (string) $request->string('day') : null;
        $filterYearId = $request->filled('academic_year_id') ? (int) $request->integer('academic_year_id') : null;
        $filtersOnly = $request->boolean('filters_only');
        $includeDraft = $request->boolean('include_draft');

        // Asistencia / maestros: solo publicado. Encargados pueden pedir borradores.
        if (! $canSeeDrafts || ! $includeDraft) {
            $query->where(function ($q) {
                $q->where('status', 'published')->orWhereNull('status');
            });
        }

        if ($filtersOnly && in_array($scope, ['group', 'all'], true)) {
            return response()->json([
                'status' => 'success',
                'scope' => $scope,
                'teacher_id' => $sessionTeacherId,
                'schedules' => [],
                'filters' => $this->filterCatalog($filterYearId),
            ]);
        }

        if ($filterYearId !== null) {
            $query->whereHas(
                'schoolClass.classGroup',
                fn ($group) => $group->where('academic_year_id', $filterYearId)
            );
        }

        if ($scope === 'own') {
            if ($sessionTeacherId === null) {
                return response()->json([
                    'status' => 'success',
                    'scope' => $scope,
                    'teacher_id' => null,
                    'schedules' => [],
                    'filters' => ['groups' => [], 'teachers' => []],
                ]);
            }
            $this->scopeToTeacher($query, $sessionTeacherId);
            if ($filterGroupId !== null) {
                $query->whereHas('schoolClass', fn ($sc) => $sc->where('class_group_id', $filterGroupId));
            }
            if ($filterDay !== null) {
                $query->where('day', $filterDay);
            }
        } elseif ($scope === 'group') {
            if ($filterTeacherId === null && $filterGroupId === null && $filterDay === null) {
                return response()->json([
                    'status' => 'success',
                    'scope' => $scope,
                    'teacher_id' => $sessionTeacherId,
                    'schedules' => [],
                    'filters' => $this->filterCatalog($filterYearId),
                ]);
            }
            if ($filterTeacherId !== null) {
                $this->scopeToTeacher($query, $filterTeacherId);
            }
            if ($filterGroupId !== null) {
                $query->whereHas('schoolClass', fn ($sc) => $sc->where('class_group_id', $filterGroupId));
            }
            if ($filterDay !== null) {
                $query->where('day', $filterDay);
            }
        } elseif ($scope === 'all') {
            if ($filterTeacherId !== null) {
                $this->scopeToTeacher($query, $filterTeacherId);
            }
            if ($filterGroupId !== null) {
                $query->whereHas('schoolClass', fn ($sc) => $sc->where('class_group_id', $filterGroupId));
            }
            if ($filterDay !== null) {
                $query->where('day', $filterDay);
            }
        } else {
            return response()->json([
                'status' => 'success',
                'scope' => $scope,
                'teacher_id' => $sessionTeacherId,
                'schedules' => [],
                'filters' => ['groups' => [], 'teachers' => []],
            ]);
        }

        $schedules = $query->get()->map(fn (Schedule $schedule) => $this->mapSchedule($schedule));

        return response()->json([
            'status' => 'success',
            'scope' => $scope,
            'teacher_id' => $sessionTeacherId,
            'schedules' => $schedules,
            'filters' => in_array($scope, ['group', 'all'], true)
                ? $this->filterCatalog($filterYearId)
                : ['groups' => [], 'teachers' => []],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Schedule::class);

        $data = $request->validate([
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'class_group_id' => ['required_without:school_class_id', 'nullable', 'integer', 'exists:class_groups,id'],
            'subject_id' => ['required_without:school_class_id', 'nullable', 'integer', 'exists:subjects,id'],
            'school_class_id' => ['nullable', 'integer', 'exists:school_classes,id'],
            'workshop_id' => ['nullable', 'integer', 'exists:workshops,id'],
            'classroom_id' => ['nullable', 'integer', 'exists:classrooms,id'],
            'teacher_id' => ['nullable', 'integer', 'exists:teachers,id'],
            'day' => ['required', 'string', 'max:20'],
            'start_time' => ['required', 'string'],
            'end_time' => ['required', 'string'],
            'schedule_type' => ['nullable', Rule::in(['regular', 'workshop'])],
            'status' => ['nullable', Rule::in(['draft', 'published'])],
        ]);

        $schedule = $this->manual->create($data);
        $schedule->load([
            'schoolClass.subject',
            'schoolClass.classGroup.gradeLevel',
            'teacher.profile',
            'workshop',
            'classroom',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Bloque creado.',
            'schedule' => $this->mapSchedule($schedule),
        ], 201);
    }

    public function update(Request $request, Schedule $schedule): JsonResponse
    {
        $this->authorize('update', $schedule);

        $data = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'class_group_id' => ['nullable', 'integer', 'exists:class_groups,id'],
            'subject_id' => ['nullable', 'integer', 'exists:subjects,id'],
            'school_class_id' => ['nullable', 'integer', 'exists:school_classes,id'],
            'workshop_id' => ['nullable', 'integer', 'exists:workshops,id'],
            'classroom_id' => ['nullable', 'integer', 'exists:classrooms,id'],
            'teacher_id' => ['nullable', 'integer', 'exists:teachers,id'],
            'day' => ['sometimes', 'string', 'max:20'],
            'start_time' => ['sometimes', 'string'],
            'end_time' => ['sometimes', 'string'],
            'schedule_type' => ['nullable', Rule::in(['regular', 'workshop'])],
            'status' => ['nullable', Rule::in(['draft', 'published'])],
        ]);

        $schedule = $this->manual->update($schedule, $data);

        return response()->json([
            'status' => 'success',
            'message' => 'Bloque actualizado.',
            'schedule' => $this->mapSchedule($schedule),
        ]);
    }

    public function destroy(Schedule $schedule): JsonResponse
    {
        $this->authorize('delete', $schedule);
        $this->manual->delete($schedule);

        return response()->json([
            'status' => 'success',
            'message' => 'Bloque eliminado.',
        ]);
    }

    public function publish(Request $request): JsonResponse
    {
        $this->authorize('publish', Schedule::class);

        $data = $request->validate([
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'class_group_id' => ['nullable', 'integer', 'exists:class_groups,id'],
            'teacher_id' => ['nullable', 'integer', 'exists:teachers,id'],
        ]);

        $count = $this->manual->publish(
            (int) $data['academic_year_id'],
            isset($data['class_group_id']) ? (int) $data['class_group_id'] : null,
            isset($data['teacher_id']) ? (int) $data['teacher_id'] : null,
        );

        return response()->json([
            'status' => 'success',
            'message' => $count === 0
                ? 'No había borradores por publicar.'
                : "Se publicaron {$count} bloque(s).",
            'published' => $count,
        ]);
    }

    public function editOptions(Request $request): JsonResponse
    {
        $this->authorize('create', Schedule::class);

        $data = $request->validate([
            'class_group_id' => ['required', 'integer', 'exists:class_groups,id'],
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
        ]);

        $groupId = (int) $data['class_group_id'];

        $schoolClasses = SchoolClass::query()
            ->with([
                'subject:id,name,code',
                'teacher:id,profile_id,classroom',
                'teacher.profile:id,first_name,last_name,second_last_name',
            ])
            ->where('class_group_id', $groupId)
            ->orderBy('id')
            ->get()
            ->map(fn (SchoolClass $sc) => [
                'id' => $sc->id,
                'subject_id' => $sc->subject_id,
                'subject' => $sc->subject?->name,
                'subject_code' => $sc->subject?->code,
                'class_group_id' => $sc->class_group_id,
                'teacher_id' => $sc->teacher_id,
                'teacher_name' => $sc->teacher?->profile?->fullName(),
                'classroom_hint' => is_string($sc->teacher?->classroom) && trim((string) $sc->teacher->classroom) !== ''
                    ? trim((string) $sc->teacher->classroom)
                    : null,
                'is_tecnologia' => $sc->subject?->code === 'TECNOLOGIA'
                    || str_contains(mb_strtolower((string) $sc->subject?->name), 'tecno'),
            ])
            ->values()
            ->all();

        $subjects = Subject::query()
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'weekly_hours'])
            ->map(fn (Subject $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'code' => $s->code,
                'weekly_hours' => $s->weekly_hours,
            ])
            ->values()
            ->all();

        $teachers = Teacher::query()
            ->with('profile:id,first_name,last_name,second_last_name')
            ->where('status', TeacherStatus::ACTIVE)
            ->orderBy('id')
            ->get()
            ->map(fn (Teacher $t) => [
                'id' => $t->id,
                'name' => $t->profile?->fullName() ?? '',
            ])
            ->values()
            ->all();

        $workshops = Workshop::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code'])
            ->map(fn (Workshop $w) => [
                'id' => $w->id,
                'name' => $w->name,
                'code' => $w->code,
            ])
            ->values()
            ->all();

        $classrooms = Classroom::query()
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Classroom $c) => [
                'id' => $c->id,
                'name' => $c->name,
            ])
            ->values()
            ->all();

        return response()->json([
            'status' => 'success',
            'options' => [
                'school_classes' => $schoolClasses,
                'subjects' => $subjects,
                'teachers' => $teachers,
                'workshops' => $workshops,
                'classrooms' => $classrooms,
                'days' => ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ],
        ]);
    }

    private function scopeToTeacher($query, int $teacherId): void
    {
        $query->where('teacher_id', $teacherId);
    }

    /**
     * @return array<string, mixed>
     */
    private function mapSchedule(Schedule $schedule): array
    {
        $teacher = $schedule->teacher ?? $schedule->schoolClass?->teacher;

        return [
            'id' => $schedule->id,
            'day' => $schedule->day,
            'start_time' => $schedule->start_time,
            'end_time' => $schedule->end_time,
            'subject' => $schedule->schoolClass?->subject?->name,
            'subject_id' => $schedule->schoolClass?->subject_id,
            'school_class_id' => $schedule->school_class_id,
            'group' => $schedule->schoolClass?->classGroup?->name,
            'grade_level' => $schedule->schoolClass?->classGroup?->gradeLevel?->name,
            'class_group_id' => $schedule->schoolClass?->classGroup?->id,
            'schedule_type' => $schedule->schedule_type,
            'status' => $schedule->status ?? 'published',
            'workshop_id' => $schedule->workshop_id,
            'workshop_name' => $schedule->workshop?->name,
            'teacher_id' => $teacher?->id,
            'teacher_name' => $teacher?->profile?->fullName(),
            'classroom_id' => $schedule->classroom_id,
            'classroom' => $schedule->classroom?->name,
        ];
    }

    /**
     * @return array{groups: list<array<string, mixed>>, teachers: list<array<string, mixed>>}
     */
    private function filterCatalog(?int $academicYearId = null): array
    {
        $groupsQuery = ClassGroup::query()
            ->with('gradeLevel:id,name')
            ->orderBy('grade_level_id')
            ->orderBy('name');

        if ($academicYearId !== null) {
            $groupsQuery->where('academic_year_id', $academicYearId);
        }

        $groups = $groupsQuery
            ->get()
            ->map(fn (ClassGroup $group) => [
                'id' => $group->id,
                'name' => $group->name,
                'grade_level' => $group->gradeLevel?->name,
            ])
            ->values()
            ->all();

        $teachers = Teacher::query()
            ->with('profile:id,first_name,last_name,second_last_name')
            ->where('status', TeacherStatus::ACTIVE)
            ->orderBy('id')
            ->get()
            ->map(fn (Teacher $teacher) => [
                'id' => $teacher->id,
                'name' => $teacher->profile?->fullName() ?? '',
            ])
            ->values()
            ->all();

        return [
            'groups' => $groups,
            'teachers' => $teachers,
        ];
    }
}
