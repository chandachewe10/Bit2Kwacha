<?php

namespace App\Http\Controllers;

use App\Services\StatusMonitoringService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StatusController extends Controller
{
    public function page(StatusMonitoringService $monitor): View
    {
        $snapshot = $monitor->snapshot();

        return view('status', [
            'snapshot' => $snapshot,
            'statusLabels' => [
                StatusMonitoringService::STATUS_OPERATIONAL => 'Operational',
                StatusMonitoringService::STATUS_DEGRADED => 'Degraded performance',
                StatusMonitoringService::STATUS_PARTIAL => 'Partial outage',
                StatusMonitoringService::STATUS_MAJOR => 'Major outage',
            ],
        ]);
    }

    public function health(Request $request, StatusMonitoringService $monitor): JsonResponse
    {
        $force = $request->boolean('refresh');
        $snapshot = $monitor->snapshot($force);

        return response()->json([
            'status' => $snapshot['status'],
            'updated_at' => $snapshot['updated_at'],
            'checked_at' => $snapshot['checked_at'],
            'support_url' => $snapshot['support_url'],
            'services' => $snapshot['services'],
            'incidents' => $snapshot['incidents'],
        ], $monitor->httpStatusForOverall($snapshot['status']));
    }
}
