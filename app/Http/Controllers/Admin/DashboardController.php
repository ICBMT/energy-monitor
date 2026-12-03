<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Dashboards\BuildsEnergyDashboard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, BuildsEnergyDashboard $dashboard): Response
    {
        $user = $request->user();
        $device = $dashboard->resolveDevice($request->string('device')->toString() ?: null, $user);

        return Inertia::render('dashboard/index', $dashboard->home($device, $user));
    }

    public function live(Request $request, BuildsEnergyDashboard $dashboard): JsonResponse
    {
        $user = $request->user();
        $device = $dashboard->resolveDevice($request->string('device')->toString() ?: null, $user);

        return response()->json($dashboard->live($device, $user));
    }
}
