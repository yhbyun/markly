<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AiBudget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiUsageController extends Controller
{
    /** Tokens the signed-in user spent in the last 24 hours, and the limit. */
    public function show(Request $request): JsonResponse
    {
        return response()->json(AiBudget::summary($request->user()));
    }
}
