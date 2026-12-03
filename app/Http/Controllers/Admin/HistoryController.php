<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ClearHistoryRequest;
use App\Services\Dashboards\BuildsEnergyDashboard;
use App\Services\Dashboards\ClearsEnergyHistory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HistoryController extends Controller
{
    public function __invoke(Request $request, BuildsEnergyDashboard $dashboard): Response
    {
        $range = $request->string('range')->toString() ?: 'today';
        $user = $request->user();
        $device = $dashboard->resolveDevice($request->string('device')->toString() ?: null, $user);
        $channelId = $request->filled('channel') ? $request->integer('channel') : null;

        return Inertia::render('history/index', $dashboard->history(
            range: $range,
            from: $request->string('from')->toString() ?: null,
            to: $request->string('to')->toString() ?: null,
            device: $device,
            channelId: $channelId,
        ));
    }

    public function destroy(
        ClearHistoryRequest $request,
        BuildsEnergyDashboard $dashboard,
        ClearsEnergyHistory $clearsEnergyHistory,
    ): RedirectResponse {
        $range = $request->validated('range');
        $from = $request->validated('from');
        $to = $request->validated('to');

        [$start, $end, $resolvedRange] = $dashboard->resolveRange($range, $from, $to);

        $deviceUuid = $request->string('device')->toString() ?: null;
        $device = $dashboard->resolveDevice(
            $deviceUuid !== '' ? $deviceUuid : null,
            $request->user(),
        );

        if ($device !== null) {
            $clearsEnergyHistory->handle($device, $start, $end);
        }

        $query = ['range' => $resolvedRange];

        if ($deviceUuid !== null && $deviceUuid !== '' && $device !== null) {
            $query['device'] = $device->device_uuid;
        }

        if ($resolvedRange === 'custom') {
            $query['from'] = $start->toDateString();
            $query['to'] = $end->toDateString();
        }

        return redirect()
            ->route('history', $query)
            ->with('success', 'History for the selected range was cleared.');
    }
}
