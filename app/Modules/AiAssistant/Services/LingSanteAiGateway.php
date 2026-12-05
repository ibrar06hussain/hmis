<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Services;

use App\Modules\AiAssistant\Contracts\AiGatewayInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * LingSante AI Gateway (External / Private VPC OpenAI-Compatible Endpoint).
 *
 * Receives ONLY HIPAA Safe Harbor de-identified clinical context from
 * PhiRedactionService. Never transmits direct patient identifiers.
 */
final class LingSanteAiGateway implements AiGatewayInterface
{
    private const DRAFT_PREFIX = '[DRAFT — REQUIRES AUTHORIZED CLINICIAN REVIEW]';

    public function isEnabled(): bool
    {
        return (bool) config('hmis.ai.enabled', false)
            && ! empty(config('hmis.ai.lingsante.base_url'));
    }

    public function providerName(): string
    {
        return 'lingsante_api';
    }

    public function modelVersion(): string
    {
        return (string) config('hmis.ai.lingsante.text_model', 'LingSante-3.1-flash');
    }

    public function generateDraft(string $toolName, array $scopedContext): string
    {
        $baseUrl = rtrim((string) config('hmis.ai.lingsante.base_url', ''), '/');
        $apiKey = (string) config('hmis.ai.lingsante.api_key', '');
        $timeout = max(5, (int) config('hmis.ai.lingsante.timeout_seconds', 30));
        $zeroRetention = (bool) config('hmis.ai.lingsante.zero_retention', true);

        if ($baseUrl === '') {
            return self::DRAFT_PREFIX.' LingSante endpoint URL is not configured.';
        }

        $headers = [
            'Accept' => 'application/json',
        ];
        if ($zeroRetention) {
            $headers['Cache-Control'] = 'no-store';
            $headers['X-Zero-Retention'] = 'true';
        }

        $payload = [
            'model' => $this->modelVersion(),
            'temperature' => 0.2,
            'max_tokens' => 4096,
            'messages' => [
                [
                    'role' => 'system',
                    'content' => $this->buildSystemPrompt(),
                ],
                [
                    'role' => 'user',
                    'content' => $this->buildUserPrompt($toolName, $scopedContext),
                ],
            ],
        ];

        try {
            $caBundle = config('hmis.ai.lingsante.ca_bundle');
            $verifySsl = (is_string($caBundle) && $caBundle !== '')
                ? $caBundle
                : (bool) config('hmis.ai.lingsante.verify_ssl', true);

            $request = Http::withHeaders($headers)
                ->withOptions(['verify' => $verifySsl])
                ->timeout($timeout);
            if ($apiKey !== '') {
                $request = $request->withToken($apiKey);
            }

            $response = $request->post("{$baseUrl}/chat/completions", $payload);

            if (! $response->successful()) {
                Log::warning('LingSante API returned non-success status', [
                    'status' => $response->status(),
                    'tool' => $toolName,
                ]);

                return self::DRAFT_PREFIX." LingSante AI service returned HTTP {$response->status()}. Please draft manually.";
            }

            $content = trim((string) data_get($response->json(), 'choices.0.message.content', ''));
            if ($content === '') {
                return self::DRAFT_PREFIX.' LingSante AI returned an empty response. Please draft manually.';
            }

            return str_starts_with($content, self::DRAFT_PREFIX)
                ? $content
                : self::DRAFT_PREFIX.' '.$content;
        } catch (ConnectionException $e) {
            Log::warning('LingSante API connection failed', [
                'tool' => $toolName,
                'error' => $e->getMessage(),
            ]);

            return self::DRAFT_PREFIX.' Unable to reach LingSante AI service (connection/timeout). Please draft manually.';
        } catch (Throwable $e) {
            Log::error('LingSante API unexpected error', [
                'tool' => $toolName,
                'error' => $e->getMessage(),
            ]);

            return self::DRAFT_PREFIX.' LingSante AI service encountered an error. Please draft manually.';
        }
    }

    private function buildSystemPrompt(): string
    {
        return implode("\n", [
            'You are LingSante, a clinical documentation and reasoning assistant for licensed physicians and medical staff.',
            'STRICT GOVERNANCE RULES:',
            '1. You must NEVER autonomously diagnose, prescribe medications, verify lab results, sign medical reports, authorize surgery, or discharge patients.',
            '2. Every output is an editable DRAFT requiring review and sign-off by an authorized clinician.',
            '3. Input data is de-identified (ephemeral session token, generalized age, coded clinical facts). Do not attempt to re-identify the patient.',
            '4. Be concise, structured, and clinically accurate. Highlight allergies and red flags clearly.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $scopedContext
     */
    private function buildUserPrompt(string $toolName, array $scopedContext): string
    {
        $taskInstruction = match ($toolName) {
            'summarize_patient_history' => 'Provide a concise clinical summary of this de-identified patient history for physician review.',
            'draft_discharge_summary' => 'Draft a structured hospital discharge summary outline (Hospital Course, Allergies, Diagnoses, Follow-up Checklist) for physician review.',
            'summarize_lab_trends' => 'Summarize key clinical/laboratory trends and highlight any critical values requiring clinician attention.',
            'check_missing_documentation' => 'Review the provided clinical metadata and list potential documentation gaps (e.g., missing allergy status, unsigned notes, uncoded diagnoses).',
            default => "Execute clinical drafting task '{$toolName}' based strictly on the provided de-identified context.",
        };

        $contextJson = json_encode($scopedContext, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}';

        return "{$taskInstruction}\n\nDe-identified Clinical Context:\n{$contextJson}";
    }
}
