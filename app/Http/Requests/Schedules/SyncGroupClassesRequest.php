<?php

namespace App\Http\Requests\Schedules;

use Illuminate\Foundation\Http\FormRequest;

class SyncGroupClassesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'classes' => ['present', 'array'],
            'classes.*.subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'classes.*.teacher_id' => ['nullable', 'integer', 'exists:teachers,id'],
        ];
    }
}
