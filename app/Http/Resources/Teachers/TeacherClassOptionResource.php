<?php

namespace App\Http\Resources\Teachers;

use App\Models\SchoolClass;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TeacherClassOptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var SchoolClass $class */
        $class = $this->resource;
        $group = $class->classGroup;
        $current = $class->teacher?->profile;

        $teacher = $class->teacher;
        $classroomHint = is_string($teacher?->classroom) ? trim($teacher->classroom) : null;

        return [
            'id' => $class->id,
            'subject_id' => $class->subject_id,
            'subject' => $class->subject?->name,
            'subject_code' => $class->subject?->code,
            'class_group_id' => $class->class_group_id,
            'grade' => $group?->gradeLevel?->name,
            'group' => $group?->name,
            'academic_year_id' => $group?->academic_year_id,
            'teacher_id' => $class->teacher_id,
            'teacher_name' => $current?->fullName(),
            'classroom_hint' => $classroomHint !== '' ? $classroomHint : null,
            'is_tecnologia' => $class->subject?->code === 'TECNOLOGIA'
                || str_contains(mb_strtolower((string) $class->subject?->name), 'tecno'),
        ];
    }
}
