<?php

namespace App\Http\Controllers\AI;

use App\Http\Controllers\Controller;
use App\Models\Entities\Business;
use App\Services\AI\AiUserContextService;
use Illuminate\Http\Request;

class AiUserContextController extends Controller
{
    public function __construct(private readonly AiUserContextService $contextService) {}

    public function context(Request $request)
    {
        $validated = $request->validate([
            'business_id' => 'nullable|integer|exists:businesses,id',
        ]);

        $user = $request->user();
        $businessId = isset($validated['business_id']) ? (int) $validated['business_id'] : null;

        if ($businessId) {
            $business = Business::find($businessId);
            if (!$business || $user->cannot('view', $business)) {
                return response()->json(['error' => 'Forbidden'], 403);
            }
        }

        return response()->json($this->contextService->remember($user, $businessId));
    }
}
