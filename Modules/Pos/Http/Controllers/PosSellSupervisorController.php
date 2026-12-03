<?php

namespace Modules\Pos\Http\Controllers;

use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Pos\Services\PosSupervisorSearchService;

class PosSellSupervisorController extends Controller
{
    public function search(Request $request, PosSupervisorSearchService $searchService): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
            'action_type' => ['nullable', 'string', 'max:100'],
        ]);

        $settingId = (int) session('setting_id');
        abort_if($settingId <= 0, 403, 'Setting context is required.');

        try {
            $payload = $searchService->search(
                $settingId,
                (string) ($validated['q'] ?? ''),
                (int) ($validated['limit'] ?? 10),
                isset($validated['action_type']) ? (string) $validated['action_type'] : null
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($payload);
    }
}
