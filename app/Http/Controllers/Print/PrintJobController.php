<?php

namespace App\Http\Controllers\Print;

use App\Enums\CredentialHolderKind;
use App\Enums\PrintBatchStrategy;
use App\Enums\ServiceAbility;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Print\Concerns\LogsPrintActions;
use App\Http\Requests\Print\StorePrintJobsRequest;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\Print\CredentialPrintService;
use App\Services\Print\PrintJobService;
use App\Services\Print\StudentCardRenderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PrintJobController extends Controller
{
    use LogsPrintActions;

    public function __construct(
        private readonly PrintJobService $printJobs,
        private readonly StudentCardRenderService $renderer,
        private readonly CredentialPrintService $credentialPrints
    ) {}

    public function preview(Request $request): Response|JsonResponse
    {
        $data = $request->validate([
            'kind' => ['sometimes', 'nullable', Rule::in(['students', 'teachers', 'staff', 'guardians'])],
            'id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'student_id' => ['sometimes', 'nullable', 'integer', 'exists:students,id'],
            'template_key' => ['sometimes', 'nullable', 'string', 'max:64'],
            'grade_id' => ['sometimes', 'nullable', 'integer', 'exists:grade_levels,id'],
        ]);

        $kindValue = $data['kind'] ?? 'students';
        $holderId = (int) ($data['id'] ?? $data['student_id'] ?? 0);
        if ($holderId < 1) {
            throw ValidationException::withMessages([
                'id' => ['Indica id (o student_id para alumnos).'],
            ]);
        }

        $kind = CredentialHolderKind::from($kindValue);
        $templateKey = $data['template_key'] ?? null;
        $gradeId = isset($data['grade_id']) ? (int) $data['grade_id'] : null;

        try {
            $png = $kind === CredentialHolderKind::Students
                ? $this->renderer->previewPng($holderId, $templateKey ?? 'student-card-v1')
                : $this->renderer->previewPersonPng($kind, $holderId, $templateKey, $gradeId);
        } catch (\Throwable $e) {
            Log::warning('[print] preview falló', [
                'user_id' => $request->user()?->id,
                'kind' => $kind->value,
                'id' => $holderId,
                'template_key' => $templateKey,
                'exception' => $e::class,
                'error' => $e->getMessage(),
                'file' => $e->getFile().':'.$e->getLine(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response($png, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, private',
        ]);
    }
    public function index(Request $request): JsonResponse
    {
        $filters = [
            'status' => $request->query('status'),
            'active_only' => $request->boolean('active_only'),
        ];

        if ($request->filled('student_ids')) {
            $raw = $request->query('student_ids');
            $filters['student_ids'] = is_array($raw)
                ? $raw
                : preg_split('/\s*,\s*/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY);
        }

        $paginator = $this->printJobs->listFiltered(
            (int) $request->integer('per_page', 20),
            $filters
        );

        $paginator->getCollection()->load([
            'student.profile:id,first_name,last_name,second_last_name',
            'profile:id,first_name,last_name,second_last_name',
            'creator:id,name',
            'canceller:id,name',
            'credentialPrint',
        ]);

        return response()->json([
            'success' => true,
            'data' => collect($paginator->items())->map(fn (PrintJob $j) => $this->serialize($j))->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function latestByStudents(Request $request): JsonResponse
    {
        $raw = $request->query('student_ids', []);
        $ids = is_array($raw)
            ? $raw
            : preg_split('/\s*,\s*/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY);

        $yearId = $this->queryAcademicYearId($request);
        $latest = $this->printJobs->latestByStudentIds($ids, $yearId);
        $data = [];
        foreach ($latest as $studentId => $job) {
            $data[(string) $studentId] = $this->serialize($job);
        }

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    public function store(StorePrintJobsRequest $request): JsonResponse
    {
        $data = $request->validated();
        if (($data['side_mode'] ?? 'front') === 'back') {
            throw ValidationException::withMessages([
                'side_mode' => ['Los reversos se encolan desde /credential-prints/enqueue.'],
            ]);
        }

        $templateKey = $data['template_key'] ?? 'student-card-v1';
        $printerId = $data['printer_id'] ?? PrintJobService::DEFAULT_PRINTER_ID;

        $batch = $this->logPrintAction(
            'encolar trabajos',
            [
                'printer_id' => $printerId,
                'template_key' => $templateKey,
                'student_ids' => $data['student_ids'],
            ],
            fn () => $this->credentialPrints->createBatch(
                $data['student_ids'],
                $request->user(),
                $templateKey,
                PrintBatchStrategy::FrontsThenBacks,
                $printerId
            ),
            fn (array $batch) => [
                'batch_uuid' => $batch['batch_uuid'],
                'cards' => $batch['cards']->count(),
                'skipped' => count($batch['skipped'] ?? []),
            ]
        );

        $jobs = $batch['cards']
            ->flatMap(fn ($card) => $card->printJobs)
            ->values();

        return response()->json([
            'success' => true,
            'data' => $jobs->map(fn (PrintJob $j) => $this->serialize($j))->values(),
        ], 201);
    }

    public function resolve(StorePrintJobsRequest $request): JsonResponse
    {
        $data = $request->validated();
        $rows = $this->printJobs->resolveDesigns(
            $data['student_ids'],
            $data['template_key'] ?? null
        );

        return response()->json([
            'success' => true,
            'data' => $rows,
        ]);
    }

    public function queue(Request $request): JsonResponse
    {
        $printerId = (string) $request->query('printer_id', PrintJobService::DEFAULT_PRINTER_ID);
        $snapshot = $this->printJobs->queueSnapshot($printerId);

        return response()->json([
            'success' => true,
            'data' => [
                'printer_id' => $snapshot['printer_id'],
                'paused' => $snapshot['paused'],
                'pause_reason' => $snapshot['pause_reason'],
                'agent' => $snapshot['agent'],
                'jobs' => collect($snapshot['jobs'])->map(fn (PrintJob $j) => $this->serialize($j))->values(),
            ],
        ]);
    }

    public function cancelQueue(Request $request): JsonResponse
    {
        $printerId = (string) $request->input('printer_id', PrintJobService::DEFAULT_PRINTER_ID);
        $jobs = $this->logPrintAction(
            'cancelar cola',
            ['printer_id' => $printerId],
            fn () => $this->printJobs->cancelQueue($printerId, $request->user()),
            fn (array $jobs) => [
                'cancelled' => count($jobs),
                'print_job_uuids' => collect($jobs)->pluck('uuid')->values()->all(),
            ]
        );

        return response()->json([
            'success' => true,
            'data' => collect($jobs)->map(fn (PrintJob $j) => $this->serialize($j))->values(),
        ]);
    }

    public function resume(Request $request): JsonResponse
    {
        $printerId = (string) $request->input('printer_id', PrintJobService::DEFAULT_PRINTER_ID);
        $jobs = $this->logPrintAction(
            'reanudar cola',
            ['printer_id' => $printerId],
            fn () => $this->printJobs->resumeQueue($printerId),
            fn (array $jobs) => ['jobs' => count($jobs)]
        );

        return response()->json([
            'success' => true,
            'data' => collect($jobs)->map(fn (PrintJob $j) => $this->serialize($j))->values(),
        ]);
    }

    public function show(PrintJob $printJob): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->serialize($printJob->load(['student.profile', 'profile'])),
        ]);
    }

    public function cancel(Request $request, PrintJob $printJob): JsonResponse
    {
        $job = $this->logPrintAction(
            'cancelar trabajo',
            [
                'print_job_id' => $printJob->id,
                'print_job_uuid' => $printJob->uuid,
                'student_id' => $printJob->student_id,
                'status' => $printJob->status?->value,
            ],
            fn () => $this->printJobs->cancel($printJob, $request->user())
        );

        return response()->json([
            'success' => true,
            'data' => $this->serialize($job),
        ]);
    }

    public function agentStatus(Request $request): JsonResponse
    {
        $printerId = (string) $request->query('printer_id', PrintJobService::DEFAULT_PRINTER_ID);

        return response()->json([
            'success' => true,
            'data' => $this->printJobs->heartbeatStatus($printerId),
        ]);
    }

    /**
     * Issue a ZC300 print-agent service token (admin + password confirmation).
     * Revokes previous tokens with the same name on the service user.
     */
    public function issueAgentToken(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],
        ]);

        $serviceUser = User::query()
            ->where('email', 'print-agent@est118.edu.mx')
            ->first();

        if (! $serviceUser) {
            throw ValidationException::withMessages([
                'token' => 'Usuario de servicio print-agent no encontrado. Ejecuta el seeder de service users.',
            ]);
        }

        $tokenName = 'zc300-print-agent';
        $ability = ServiceAbility::PRINT_AGENT->value;
        $revoked = $serviceUser->tokens()->where('name', $tokenName)->delete();
        $token = $serviceUser->createToken($tokenName, [$ability]);

        return response()->json([
            'success' => true,
            'data' => [
                'token' => $token->plainTextToken,
                'token_name' => $tokenName,
                'ability' => $ability,
                'revoked_previous' => (int) $revoked,
                'hint' => 'Copia el token ahora. No se volverá a mostrar.',
            ],
        ], 201);
    }

    private function serialize(PrintJob $job): array
    {
        $job->loadMissing([
            'student.profile:id,first_name,last_name,second_last_name',
            'profile:id,first_name,last_name,second_last_name',
            'creator:id,name',
            'canceller:id,name',
            'credentialPrint',
        ]);

        return CredentialPrintController::serializeJob($job);
    }

    private function queryAcademicYearId(Request $request): ?int
    {
        $id = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
        ])['academic_year_id'] ?? null;

        return $id ? (int) $id : null;
    }
}
