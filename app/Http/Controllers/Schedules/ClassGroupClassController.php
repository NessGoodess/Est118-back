<?php

namespace App\Http\Controllers\Schedules;

use App\Enums\TeacherStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Schedules\SyncGroupClassesRequest;
use App\Http\Resources\Teachers\TeacherClassOptionResource;
use App\Models\ClassGroup;
use App\Models\Subject;
use App\Models\Teacher;
use App\Services\Schedules\GroupClassService;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class ClassGroupClassController extends Controller
{
    public function __construct(
        private readonly GroupClassService $classes,
    ) {}

    public function index(ClassGroup $classGroup): JsonResponse
    {
        $this->authorizeEdit();

        $classGroup->loadMissing('gradeLevel');
        $assigned = $this->classes->forGroup($classGroup);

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

        return response()->json([
            'success' => true,
            'data' => [
                'class_group' => [
                    'id' => $classGroup->id,
                    'name' => $classGroup->name,
                    'grade_level' => $classGroup->gradeLevel?->name,
                    'academic_year_id' => $classGroup->academic_year_id,
                ],
                'classes' => TeacherClassOptionResource::collection($assigned)->resolve(),
                'subjects' => $subjects,
                'teachers' => $teachers,
            ],
        ]);
    }

    public function sync(SyncGroupClassesRequest $request, ClassGroup $classGroup): JsonResponse
    {
        $this->authorizeEdit();

        try {
            $classes = $this->classes->sync(
                $classGroup,
                $request->validated('classes') ?? [],
            );
        } catch (ValidationException $exception) {
            throw $exception;
        }

        return response()->json([
            'success' => true,
            'message' => 'Materias del grupo actualizadas.',
            'data' => [
                'classes' => TeacherClassOptionResource::collection($classes)->resolve(),
            ],
        ]);
    }

    private function authorizeEdit(): void
    {
        $user = request()->user();
        if ($user === null || ! $user->canAny(['import schedules', 'view all schedules'])) {
            abort(403, 'No autorizado.');
        }
    }
}
