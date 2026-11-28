<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        return view('dashboard.index', [
            'user' => $user,
            'devices' => $user->devices()->latest()->get(),
            'channelCount' => $user->channels()->count(),
            'ruleCount' => $user->rules()->count(),
            'logs' => $user->messageLogs()->latest()->limit(20)->get(),
        ]);
    }
}
