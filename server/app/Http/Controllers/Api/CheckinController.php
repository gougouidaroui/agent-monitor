<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CheckinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckinController extends Controller
{
    public function __invoke(Request $request, CheckinService $service): JsonResponse
    {
        $request->validate([
            'agent_id' => ['required', 'uuid'],
            'boot_id' => ['required', 'uuid'],
            'agent_version' => ['nullable', 'string', 'max:32'],
            'sent_at' => ['required', 'date'],
            'backlog' => ['nullable', 'integer', 'min:0'],
            'config_version' => ['nullable', 'integer', 'min:0'],
            'samples' => ['present', 'array', 'max:'.config('lanmon.max_samples_per_checkin')],
            'samples.*.seq' => ['required', 'integer', 'min:1'],
            'samples.*.ts' => ['required', 'date'],
            'samples.*.kind' => ['required', 'in:raw,hourly'],
            'samples.*.m' => ['present', 'array'],
            'results' => ['present', 'array', 'max:'.config('lanmon.max_results_per_checkin')],
            'results.*.command_id' => ['required', 'integer'],
            'results.*.status' => ['required', 'string', 'max:16'],
            'results.*.data' => ['nullable', 'array'],
            'results.*.error' => ['nullable', 'string'],
            'results.*.finished_at' => ['nullable', 'date'],
        ]);

        return response()->json(
            $service->handle($request->attributes->get('agent'), $request->json()->all(), $request->ip())
        );
    }
}
