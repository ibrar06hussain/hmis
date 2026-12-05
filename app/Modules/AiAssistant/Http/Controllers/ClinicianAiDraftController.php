<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\AiAssistant\Contracts\AiGatewayInterface;
use App\Modules\AiAssistant\Services\AiGovernanceService;
use App\Modules\Emr\Models\Encounter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Point-of-care AI Draft endpoint for doctors & medical staff inside EMR workspaces.
 *
 * Strictly enforces patient-scoped RBAC, HIPAA Safe Harbor de-identification,
 * prompt-injection scanning, and human-review-required draft watermarking.
 */
class ClinicianAiDraftController extends Controller
{
    public function __construct(
        private readonly AiGovernanceService $governanceService,
        private readonly AiGatewayInterface $gateway,
    ) {}

    public function __invoke(Request $request, Encounter $encounter): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $patient = $encounter->patient;

        if (! $user->can('viewClinicalProfile', $patient)) {
            return response()->json([
                'allowed' => false,
                'status' => 'blocked_unauthorized',
                'draft' => null,
                'message' => 'You are not authorized to access clinical AI drafts for this patient.',
            ], 403);
        }

        $validated = $request->validate([
            'tool_name' => ['required', 'string', 'max:80'],
            'additional_prompt' => ['nullable', 'string', 'max:500'],
        ]);

        $result = $this->governanceService->invokeDraftTool(
            actor: $user,
            toolName: (string) $validated['tool_name'],
            patient: $patient,
            additionalPrompt: $validated['additional_prompt'] ?? null,
        );

        $statusCode = $result['allowed'] ? 200 : match ($result['status']) {
            'blocked_unauthorized' => 403,
            'blocked_disabled' => 503,
            default => 422,
        };

        return response()->json([
            'allowed' => $result['allowed'],
            'status' => $result['status'],
            'draft' => $result['draft'],
            'message' => $result['message'],
            'provider' => $this->gateway->providerName(),
            'model' => $this->gateway->modelVersion(),
        ], $statusCode);
    }
}
