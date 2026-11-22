<?php

namespace App\Http\Requests\Schedules;

use App\Enums\TeacherStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportSchedulesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('import', \App\Models\Schedule::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'grupos' => ['required', 'file', 'mimes:xlsx', 'max:51200'],
            'docentes' => ['nullable', 'file', 'mimes:xlsx', 'max:51200'],
            'dry_run' => ['sometimes', 'boolean'],
            'confirm_overwrite' => ['sometimes', 'boolean'],
            'subject_map' => ['sometimes', 'array'],
            'subject_map.*' => ['nullable', 'integer', 'exists:subjects,id'],
            'teacher_map' => ['sometimes', 'array'],
            'teacher_map.*' => [
                'nullable',
                'integer',
                Rule::exists('teachers', 'id')->where('status', TeacherStatus::ACTIVE->value),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'grupos.required' => 'Sube el Excel de horarios por grupo.',
            'grupos.mimes' => 'Solo se permiten archivos Excel (.xlsx).',
            'grupos.max' => 'El archivo de grupos no puede superar 50 MB.',
            'docentes.mimes' => 'Solo se permiten archivos Excel (.xlsx).',
            'docentes.max' => 'El archivo de docentes no puede superar 50 MB.',
        ];
    }

    /**
     * @return array<string, int|null>
     */
    public function subjectMap(): array
    {
        return $this->normalizedMap('subject_map');
    }

    /**
     * @return array<string, int|null>
     */
    public function teacherMap(): array
    {
        return $this->normalizedMap('teacher_map');
    }

    protected function prepareForValidation(): void
    {
        $merge = [
            'subject_map' => $this->decodeMap($this->input('subject_map')),
            'teacher_map' => $this->decodeMap($this->input('teacher_map')),
        ];
        if ($this->has('dry_run')) {
            $merge['dry_run'] = filter_var($this->input('dry_run'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
        }
        if ($this->has('confirm_overwrite')) {
            $merge['confirm_overwrite'] = filter_var(
                $this->input('confirm_overwrite'),
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE
            ) ?? false;
        }
        $this->merge($merge);
    }

    /**
     * @return array<string, int|null>
     */
    private function decodeMap(mixed $value): array
    {
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $excel => $id) {
            $key = trim((string) $excel);
            if ($key === '') {
                continue;
            }
            if ($id === null || $id === '' || $id === 'omit') {
                $out[$key] = null;
                continue;
            }
            if (is_numeric($id)) {
                $out[$key] = (int) $id;
            }
        }

        return $out;
    }

    /**
     * @return array<string, int|null>
     */
    private function normalizedMap(string $field): array
    {
        $value = $this->validated()[$field] ?? $this->input($field, []);

        return is_array($value) ? $value : [];
    }
}
