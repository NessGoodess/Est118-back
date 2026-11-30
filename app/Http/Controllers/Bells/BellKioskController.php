<?php

namespace App\Http\Controllers\Bells;

use App\Http\Controllers\Controller;
use App\Models\BellSchedule;
use App\Services\Bells\BellScheduleService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;

class BellKioskController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly BellScheduleService $bells) {}

    public function today(): JsonResponse
    {
        $this->authorize('runKiosk', BellSchedule::class);

        return response()->json([
            'success' => true,
            'data' => $this->bells->kioskToday(),
        ]);
    }
}
