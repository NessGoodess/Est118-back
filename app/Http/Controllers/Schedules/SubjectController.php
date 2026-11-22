<?php

namespace App\Http\Controllers\Schedules;

use App\Http\Controllers\Controller;
use App\Models\Subject;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubjectController extends Controller
{
    use AuthorizesRequests;

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', Subject::class);

        $subjects = Subject::query()
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'description', 'weekly_hours', 'aliases']);

        return response()->json([
            'status' => 'success',
            'data' => $subjects,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Subject::class);

        $data = $this->validated($request);
        $subject = Subject::query()->create($data);

        return response()->json([
            'status' => 'success',
            'data' => $subject,
        ], 201);
    }

    public function update(Request $request, Subject $subject): JsonResponse
    {
        $this->authorize('update', $subject);

        $subject->update($this->validated($request, $subject));

        return response()->json([
            'status' => 'success',
            'data' => $subject->fresh(),
        ]);
    }

    public function destroy(Subject $subject): JsonResponse
    {
        $this->authorize('delete', $subject);

        if ($subject->code === 'TECNOLOGIA') {
            return response()->json([
                'status' => 'error',
                'message' => 'La materia Tecnología es requerida por el import de horarios.',
            ], 422);
        }

        if ($subject->schoolClasses()->exists()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Hay clases usando esta materia; no se puede eliminar.',
            ], 422);
        }

        $subject->delete();

        return response()->json(['status' => 'success']);
    }

    /**
     * @return array{name: string, code: ?string, description: ?string, weekly_hours: ?int, aliases: ?list<string>}
     */
    private function validated(Request $request, ?Subject $subject = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => [
                'nullable',
                'string',
                'max:40',
                Rule::unique('subjects', 'code')->ignore($subject?->id),
            ],
            'description' => ['nullable', 'string', 'max:255'],
            'weekly_hours' => ['nullable', 'integer', 'min:1', 'max:40'],
            'aliases' => ['nullable', 'array'],
            'aliases.*' => ['string', 'max:80'],
        ]);

        if (isset($data['aliases']) && is_array($data['aliases'])) {
            $data['aliases'] = array_values(array_filter(array_map(
                fn ($alias) => trim((string) $alias),
                $data['aliases']
            ), fn ($alias) => $alias !== ''));
            if ($data['aliases'] === []) {
                $data['aliases'] = null;
            }
        }

        return $data;
    }
}
