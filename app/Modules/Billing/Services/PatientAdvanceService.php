<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Billing\Models\FinancialLedgerEntry;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\PatientAdvance;
use App\Modules\Lis\Services\DiagnosticSequenceService;
use App\Modules\Patient\Models\Patient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class PatientAdvanceService
{
    public function __construct(
        private readonly DiagnosticSequenceService $sequenceService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function getPatientBalance(Patient $patient): float
    {
        $canonical = $patient->canonicalPatient();

        return round((float) PatientAdvance::query()
            ->where('patient_id', $canonical->id)
            ->sum('amount_pkr'), 2);
    }

    public function collectAdvance(
        Patient $patient,
        float $amountPkr,
        string $paymentMethod,
        ?string $referenceNote,
        User $cashier,
        ?int $ipdAdmissionId = null,
    ): PatientAdvance {
        $amount = round($amountPkr, 2);
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Advance deposit amount must be greater than zero.');
        }

        $canonical = $patient->canonicalPatient();

        return DB::transaction(function () use ($canonical, $amount, $paymentMethod, $referenceNote, $cashier, $ipdAdmissionId): PatientAdvance {
            $now = Carbon::now('UTC');

            $advance = PatientAdvance::query()->create([
                'receipt_number' => $this->sequenceService->next('ADV'),
                'patient_id' => $canonical->id,
                'ipd_admission_id' => $ipdAdmissionId,
                'invoice_id' => null,
                'entry_type' => PatientAdvance::TYPE_DEPOSIT,
                'payment_method' => $paymentMethod,
                'amount_pkr' => $amount,
                'reference_note' => $referenceNote ? trim($referenceNote) : 'Patient advance deposit',
                'recorded_by_user_id' => $cashier->id,
                'recorded_at' => $now,
            ]);

            $this->auditLogger->log(
                action: 'billing.advance.collected',
                actor: $cashier,
                subject: $advance,
                patientId: $canonical->id,
                newValues: [
                    'receipt_number' => $advance->receipt_number,
                    'amount_pkr' => $amount,
                    'payment_method' => $paymentMethod,
                    'ipd_admission_id' => $ipdAdmissionId,
                ],
            );

            return $advance;
        });
    }

    /**
     * Apply available patient advance funds toward an open invoice.
     *
     * @return array{advance: PatientAdvance, ledger: FinancialLedgerEntry}
     */
    public function applyAdvanceToInvoice(
        Invoice $invoice,
        float $amountPkr,
        User $cashier,
        ?string $referenceNote = null,
    ): array {
        $amount = round($amountPkr, 2);
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Advance application amount must be greater than zero.');
        }

        return DB::transaction(function () use ($invoice, $amount, $cashier, $referenceNote): array {
            $lockedInvoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if (in_array($lockedInvoice->status, [Invoice::STATUS_PAID, Invoice::STATUS_VOIDED], true)) {
                throw new \DomainException("Cannot apply advance to invoice with status '{$lockedInvoice->status}'.");
            }

            if ($amount > round($lockedInvoice->balance_pkr + 0.001, 2)) {
                throw new \DomainException("Advance amount PKR {$amount} exceeds invoice balance of PKR {$lockedInvoice->balance_pkr}.");
            }

            $availableBalance = round((float) PatientAdvance::query()
                ->where('patient_id', $lockedInvoice->patient_id)
                ->lockForUpdate()
                ->sum('amount_pkr'), 2);

            if ($amount > round($availableBalance + 0.001, 2)) {
                throw new \DomainException("Insufficient patient advance balance (Available: PKR {$availableBalance}, Requested: PKR {$amount}).");
            }

            $now = Carbon::now('UTC');

            $advanceEntry = PatientAdvance::query()->create([
                'receipt_number' => $this->sequenceService->next('AVA'),
                'patient_id' => $lockedInvoice->patient_id,
                'invoice_id' => $lockedInvoice->id,
                'entry_type' => PatientAdvance::TYPE_APPLIED,
                'payment_method' => 'advance',
                'amount_pkr' => -$amount,
                'reference_note' => $referenceNote ?: "Applied to Invoice {$lockedInvoice->invoice_number}",
                'recorded_by_user_id' => $cashier->id,
                'recorded_at' => $now,
            ]);

            $ledger = FinancialLedgerEntry::query()->create([
                'entry_number' => $this->sequenceService->next('RCP'),
                'invoice_id' => $lockedInvoice->id,
                'patient_id' => $lockedInvoice->patient_id,
                'entry_type' => 'payment',
                'payment_method' => 'advance',
                'amount_pkr' => -$amount,
                'reference_note' => "Advance Settlement ({$advanceEntry->receipt_number})".($referenceNote ? " — {$referenceNote}" : ''),
                'recorded_by_user_id' => $cashier->id,
                'recorded_at' => $now,
            ]);

            $lockedInvoice->paid_pkr = round($lockedInvoice->paid_pkr + $amount, 2);
            $lockedInvoice->balance_pkr = round(max(0.0, $lockedInvoice->net_payable_pkr - $lockedInvoice->paid_pkr), 2);
            $lockedInvoice->status = $lockedInvoice->balance_pkr <= 0.0 ? Invoice::STATUS_PAID : Invoice::STATUS_PARTIALLY_PAID;
            $lockedInvoice->version++;
            $lockedInvoice->save();

            $this->auditLogger->log(
                action: 'billing.advance.applied',
                actor: $cashier,
                subject: $lockedInvoice,
                patientId: $lockedInvoice->patient_id,
                newValues: [
                    'advance_receipt' => $advanceEntry->receipt_number,
                    'ledger_receipt' => $ledger->entry_number,
                    'amount_pkr' => $amount,
                    'remaining_balance_pkr' => $lockedInvoice->balance_pkr,
                ],
            );

            return [
                'advance' => $advanceEntry,
                'ledger' => $ledger,
            ];
        });
    }

    public function refundAdvance(
        Patient $patient,
        float $amountPkr,
        string $paymentMethod,
        string $reason,
        User $cashier,
        ?int $ipdAdmissionId = null,
    ): PatientAdvance {
        $amount = round($amountPkr, 2);
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Refund amount must be greater than zero.');
        }

        if (trim($reason) === '') {
            throw new \InvalidArgumentException('A reason is required to refund patient advance funds.');
        }

        $canonical = $patient->canonicalPatient();

        return DB::transaction(function () use ($canonical, $amount, $paymentMethod, $reason, $cashier, $ipdAdmissionId): PatientAdvance {
            $availableBalance = round((float) PatientAdvance::query()
                ->where('patient_id', $canonical->id)
                ->lockForUpdate()
                ->sum('amount_pkr'), 2);

            if ($amount > round($availableBalance + 0.001, 2)) {
                throw new \DomainException("Refund PKR {$amount} exceeds available advance balance of PKR {$availableBalance}.");
            }

            $refund = PatientAdvance::query()->create([
                'receipt_number' => $this->sequenceService->next('REF'),
                'patient_id' => $canonical->id,
                'ipd_admission_id' => $ipdAdmissionId,
                'invoice_id' => null,
                'entry_type' => PatientAdvance::TYPE_REFUND,
                'payment_method' => $paymentMethod,
                'amount_pkr' => -$amount,
                'reference_note' => trim($reason),
                'recorded_by_user_id' => $cashier->id,
                'recorded_at' => Carbon::now('UTC'),
            ]);

            $this->auditLogger->log(
                action: 'billing.advance.refunded',
                actor: $cashier,
                subject: $refund,
                patientId: $canonical->id,
                newValues: [
                    'receipt_number' => $refund->receipt_number,
                    'amount_pkr' => $amount,
                    'payment_method' => $paymentMethod,
                    'reason' => trim($reason),
                ],
            );

            return $refund;
        });
    }
}
