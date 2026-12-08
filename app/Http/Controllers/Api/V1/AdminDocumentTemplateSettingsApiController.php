<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Administrators\UpdateDocumentTemplateSettingsRequest;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\Documents\DocumentTemplateRegistry;
use App\Services\Documents\DocumentTemplateSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminDocumentTemplateSettingsApiController extends Controller
{
    public function __construct(
        private readonly DocumentTemplateSettingsService $settingsService,
        private readonly DocumentTemplateRegistry $registry,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->can('viewDocumentTemplates', GeneralSetting::class)) {
            return $this->forbidden();
        }

        return response()->json([
            'settings' => $this->settingsService->get(),
            'providers' => $this->registry->providers(),
            'document_types' => $this->registry->documentTypes(),
            'audit_logs' => $this->settingsService->auditHistory(20),
        ]);
    }

    public function update(UpdateDocumentTemplateSettingsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $reason = is_string($validated['change_reason'] ?? null) ? $validated['change_reason'] : null;
        unset($validated['change_reason']);

        $updated = $this->settingsService->update($validated, $request->user(), $reason);

        return response()->json([
            'message' => 'Document template provider settings updated successfully.',
            'settings' => $updated,
            'audit_logs' => $this->settingsService->auditHistory(20),
        ]);
    }

    public function reset(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->can('updateDocumentTemplates', GeneralSetting::class)) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'change_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $reset = $this->settingsService->resetToDefaults(
            $user,
            is_string($validated['change_reason'] ?? null) ? $validated['change_reason'] : null,
        );

        return response()->json([
            'message' => 'Document template settings reset to KoAkademy Assessment Classic defaults.',
            'settings' => $reset,
            'audit_logs' => $this->settingsService->auditHistory(20),
        ]);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->can('viewDocumentTemplates', GeneralSetting::class)) {
            return $this->forbidden();
        }

        $perPage = max(1, min(50, (int) $request->integer('per_page', 20)));
        $paginated = $this->settingsService->paginatedAuditHistory($perPage);

        return response()->json([
            'data' => $paginated->items(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ]);
    }

    private function forbidden(): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => 'You do not have permission to manage document template settings.',
        ], 403);
    }
}
