<?php

namespace App\Http\Controllers\Bells;

use App\Http\Controllers\Controller;
use App\Http\Requests\Bells\UpdateBellScheduleRequest;
use App\Models\AcademicYear;
use App\Models\BellSchedule;
use App\Services\Bells\BellScheduleService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;

class BellScheduleController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly BellScheduleService $bells) {}

    public function show(): JsonResponse
    {
        $this->authorize('viewAny', BellSchedule::class);

        return response()->json([
            'success' => true,
            'data' => $this->bells->payload(),
        ]);
    }

    public function update(UpdateBellScheduleRequest $request): JsonResponse
    {
        $this->authorize('manage', BellSchedule::class);

        return response()->json([
            'success' => true,
            'data' => $this->bells->save($request->validated()),
        ]);
    }

    public function suggest(): JsonResponse
    {
        $this->authorize('manage', BellSchedule::class);

        $year = AcademicYear::query()->where('is_active', true)->orderByDesc('id')->first();
        if (! $year) {
            return response()->json([
                'success' => false,
                'message' => 'No hay ciclos activos.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => $this->bells->suggest($year),
        ]);
    }
}
