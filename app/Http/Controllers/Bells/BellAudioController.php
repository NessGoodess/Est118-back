<?php

namespace App\Http\Controllers\Bells;

use App\Http\Controllers\Controller;
use App\Http\Requests\Bells\StoreBellAudioRequest;
use App\Models\BellAudioFile;
use App\Services\Bells\BellScheduleService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BellAudioController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly BellScheduleService $bells) {}

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', BellAudioFile::class);

        return response()->json([
            'success' => true,
            'data' => $this->bells->listAudio(),
        ]);
    }

    public function store(StoreBellAudioRequest $request): JsonResponse
    {
        $this->authorize('create', BellAudioFile::class);

        $audio = $this->bells->storeAudio(
            $request->file('file'),
            (string) ($request->validated('name') ?? ''),
            (int) $request->user()->id,
        );

        return response()->json([
            'success' => true,
            'data' => $this->bells->serializeAudio($audio),
        ], 201);
    }

    public function stream(BellAudioFile $bellAudio): BinaryFileResponse
    {
        $this->authorize('stream', $bellAudio);

        $path = $this->bells->audioAbsolutePath($bellAudio);
        if ($path === null) {
            abort(404);
        }

        $response = response()->file($path, [
            'Content-Type' => $bellAudio->mime ?: 'audio/mpeg',
            'Content-Disposition' => 'inline; filename="bell-'.$bellAudio->id.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    public function destroy(BellAudioFile $bellAudio): JsonResponse
    {
        $this->authorize('delete', $bellAudio);

        $this->bells->deleteAudio($bellAudio);

        return response()->json([
            'success' => true,
            'data' => null,
        ]);
    }
}
