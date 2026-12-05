<?php

declare(strict_types=1);

namespace App\Modules\AiAssistant\Services;

use App\Modules\Patient\Models\Patient;
use Illuminate\Support\Carbon;

/**
 * HIPAA Safe Harbor & GDPR Art. 9/25 De-Identification Gate.
 *
 * Strips direct patient identifiers, generalizes dates/ages, assigns ephemeral
 * session tokens, and scrubs free-text clinical notes/prompts before any
 * payload is transmitted to an AI gateway.
 */
final class PhiRedactionService
{
    /**
     * Build a de-identified clinical context array safe for external AI inference.
     *
     * @return array<string, mixed>
     */
    public function buildDeidentifiedContext(?Patient $patient, ?string $additionalPrompt = null): array
    {
        $sessionToken = 'PAT-'.strtoupper(bin2hex(random_bytes(4)));

        if ($patient === null) {
            return [
                'patient_session_token' => $sessionToken,
                'clinician_instruction' => $additionalPrompt !== null
                    ? $this->scrubText($additionalPrompt)
                    : null,
            ];
        }

        $ageLabel = $this->generalizeAge($patient->date_of_birth);

        $allergies = $patient->activeAllergies()
            ->limit(15)
            ->get()
            ->map(fn ($allergy): string => $this->scrubText(
                trim("{$allergy->substance_name} ({$allergy->severity})"),
                $patient
            ))
            ->values()
            ->all();

        $diagnoses = $patient->diagnoses()
            ->limit(15)
            ->get()
            ->map(fn ($diagnosis): string => $this->scrubText(
                trim("{$diagnosis->coding_system} {$diagnosis->code}: {$diagnosis->display_name}"),
                $patient
            ))
            ->values()
            ->all();

        $recentNotes = $patient->clinicalNotes()
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(function ($note) use ($patient): array {
                return array_filter([
                    'hpi' => ! empty($note->history_of_present_illness)
                        ? $this->scrubText((string) $note->history_of_present_illness, $patient)
                        : null,
                    'assessment_plan' => ! empty($note->assessment_and_plan)
                        ? $this->scrubText((string) $note->assessment_and_plan, $patient)
                        : null,
                ], fn (?string $val): bool => $val !== null && $val !== '');
            })
            ->filter(fn (array $item): bool => $item !== [])
            ->values()
            ->all();

        return [
            'patient_session_token' => $sessionToken,
            'age_years' => $ageLabel,
            'sex' => $patient->sex,
            'encounters_count' => $patient->encounters()->count(),
            'active_allergies_count' => count($allergies),
            'allergies' => $allergies,
            'diagnoses' => $diagnoses,
            'recent_notes' => $recentNotes,
            'clinician_instruction' => $additionalPrompt !== null
                ? $this->scrubText($additionalPrompt, $patient)
                : null,
        ];
    }

    /**
     * Scrub direct identifiers and PII patterns from free-text clinical content.
     */
    public function scrubText(string $text, ?Patient $patient = null): string
    {
        if (trim($text) === '') {
            return '';
        }

        $scrubbed = $text;

        if ($patient !== null) {
            $directValues = array_filter([
                $patient->mrn,
                $patient->uuid,
                $patient->cnic_normalized,
                $patient->phone_primary,
                $patient->phone_secondary,
                $patient->email,
                $patient->address_line,
                $patient->full_name,
                $patient->father_or_spouse_name,
            ], fn (?string $v): bool => is_string($v) && trim($v) !== '');

            foreach ($directValues as $value) {
                $scrubbed = str_ireplace(trim($value), '[REDACTED]', $scrubbed);
            }

            // Also scrub individual name tokens (>= 3 chars) to catch partial name mentions
            $nameTokens = preg_split('/\s+/', trim(($patient->full_name ?? '').' '.($patient->father_or_spouse_name ?? ''))) ?: [];
            foreach ($nameTokens as $token) {
                $token = trim($token);
                if (mb_strlen($token) >= 3) {
                    $scrubbed = (string) preg_replace('/\b'.preg_quote($token, '/').'\b/iu', '[REDACTED_NAME]', $scrubbed);
                }
            }
        }

        // CNIC patterns (e.g., 12345-1234567-1 or 13 consecutive digits)
        $scrubbed = (string) preg_replace('/\b\d{5}-\d{7}-\d\b/', '[REDACTED_ID]', $scrubbed);
        $scrubbed = (string) preg_replace('/\b\d{13}\b/', '[REDACTED_ID]', $scrubbed);

        // MRN patterns (e.g., CHG-2026-000899)
        $scrubbed = (string) preg_replace('/\b[A-Z]{2,5}-\d{4}-\d{4,8}\b/', '[REDACTED_MRN]', $scrubbed);

        // Email addresses
        $scrubbed = (string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[REDACTED_EMAIL]', $scrubbed);

        // Phone numbers (Pakistani mobile/landline & international formats)
        $scrubbed = (string) preg_replace('/(?:\+92|0092|0)?3\d{2}[-\s]?\d{7}\b/', '[REDACTED_PHONE]', $scrubbed);
        $scrubbed = (string) preg_replace('/\+\d{1,3}[-\s.]?\(?\d{2,4}\)?[-\s.]?\d{3,4}[-\s.]?\d{3,4}/', '[REDACTED_PHONE]', $scrubbed);

        // Specific calendar dates (YYYY-MM-DD, DD/MM/YYYY, DD-MM-YYYY)
        $scrubbed = (string) preg_replace('/\b\d{4}-\d{2}-\d{2}\b/', '[REDACTED_DATE]', $scrubbed);
        $scrubbed = (string) preg_replace('/\b\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4}\b/', '[REDACTED_DATE]', $scrubbed);

        return $scrubbed;
    }

    /**
     * HIPAA Safe Harbor age generalization: cap ages > 89 as '90+'.
     */
    private function generalizeAge(mixed $dateOfBirth): ?string
    {
        if ($dateOfBirth === null) {
            return null;
        }

        $dob = $dateOfBirth instanceof Carbon ? $dateOfBirth : Carbon::parse((string) $dateOfBirth);
        $years = (int) $dob->diffInYears(Carbon::now('UTC'));

        return $years > 89 ? '90+' : (string) max(0, $years);
    }
}
