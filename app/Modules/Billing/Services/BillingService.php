<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Billing\Models\BillingCategory;
use App\Modules\Billing\Models\FinancialLedgerEntry;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceItem;
use App\Modules\Billing\Models\ServiceTariff;
use App\Modules\Ipd\Models\IpdAdmission;
use App\Modules\Lis\Models\LabOrder;
use App\Modules\Lis\Services\DiagnosticSequenceService;
use App\Modules\Patient\Models\Patient;
use App\Modules\Pharmacy\Models\Prescription;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class BillingService
{
    public function __construct(
        private readonly DiagnosticSequenceService $sequenceService,
        private readonly AuditLogger $auditLogger,
        private readonly PatientAdvanceService $advanceService,
    ) {}

    /**
     * Issue a hospital invoice with multi-item hybrid category pricing, doctor share snapshots,
     * government/Zakat/Poor/Sehat Card exemptions, optional advance application, and append-only ledger entries.
     *
     * @param  list<array{tariff_id: int, quantity: int, performing_doctor_user_id?: ?int}>  $lines
     */
    public function createInvoice(
        Patient $patient,
        array $lines,
        string $billingCategory,
        ?float $exemptionPkr,
        ?string $exemptionReason,
        User $actor,
        ?int $encounterId = null,
        float $applyAdvancePkr = 0.0,
    ): Invoice {
        $canonicalPatient = $patient->canonicalPatient();
        if ($lines === []) {
            throw new \InvalidArgumentException('An invoice must contain at least one billable service line.');
        }

        $tariffs = ServiceTariff::query()
            ->with('categoryRates')
            ->whereIn('id', array_column($lines, 'tariff_id'))
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        if ($tariffs->isEmpty()) {
            throw new \InvalidArgumentException('No valid active hospital service tariffs selected.');
        }

        $categoryModel = BillingCategory::resolveByCode($billingCategory);

        return DB::transaction(function () use ($canonicalPatient, $lines, $tariffs, $billingCategory, $categoryModel, $exemptionPkr, $exemptionReason, $actor, $encounterId, $applyAdvancePkr): Invoice {
            $now = Carbon::now('UTC');
            $subtotal = 0.0;
            $autoWaiverTotal = 0.0;
            $preparedLines = [];

            foreach ($lines as $line) {
                /** @var ServiceTariff|null $tariff */
                $tariff = $tariffs->get((int) $line['tariff_id']);
                if ($tariff === null) {
                    continue;
                }

                $qty = max(1, (int) $line['quantity']);
                $pricing = $tariff->resolvePricingForCategory($categoryModel);
                $lineTotal = round($pricing['effective_unit_price_pkr'] * $qty, 2);
                $lineAutoWaiver = round($pricing['auto_waiver_per_unit_pkr'] * $qty, 2);

                $subtotal += $lineTotal;
                $autoWaiverTotal += $lineAutoWaiver;

                $preparedLines[] = [
                    'service_tariff_id' => $tariff->id,
                    'performing_doctor_user_id' => ! empty($line['performing_doctor_user_id']) ? (int) $line['performing_doctor_user_id'] : null,
                    'description' => $tariff->name,
                    'quantity' => $qty,
                    'base_unit_price_pkr' => $pricing['base_unit_price_pkr'],
                    'unit_price_pkr' => $pricing['effective_unit_price_pkr'],
                    'line_total_pkr' => $lineTotal,
                    '_auto_waiver' => $lineAutoWaiver,
                    '_share_type' => $pricing['doctor_share_type'],
                    '_share_value' => $pricing['doctor_share_value'],
                ];
            }

            if ($preparedLines === []) {
                throw new \InvalidArgumentException('No valid active hospital service tariffs selected.');
            }

            $subtotal = round($subtotal, 2);
            $autoWaiverTotal = round(min($subtotal, $autoWaiverTotal), 2);

            // If caller did not specify an explicit exemption override, apply hybrid category default waiver
            $requestedExemption = $exemptionPkr !== null ? $exemptionPkr : $autoWaiverTotal;
            $appliedExemption = round(min($subtotal, max(0.0, $requestedExemption)), 2);

            if ($categoryModel !== null && $categoryModel->requires_reference && trim((string) $exemptionReason) === '') {
                throw new \InvalidArgumentException("Reference / approval note is required for {$categoryModel->name} billing (e.g., Zakat slip #, Employee ID, Sehat Card #, or MS approval).");
            }

            if ($appliedExemption > 0 && trim((string) $exemptionReason) === '' && in_array($billingCategory, ['general', 'public', 'private'], true)) {
                throw new \InvalidArgumentException('Exemption reason is required when applying a fee waiver.');
            }

            $netPayable = round(max(0.0, $subtotal - $appliedExemption), 2);
            $status = $netPayable <= 0.0 ? Invoice::STATUS_PAID : Invoice::STATUS_ISSUED;

            $invoice = Invoice::query()->create([
                'invoice_number' => $this->sequenceService->next('INV'),
                'patient_id' => $canonicalPatient->id,
                'encounter_id' => $encounterId,
                'billing_category' => $billingCategory,
                'status' => $status,
                'subtotal_pkr' => $subtotal,
                'exemption_pkr' => $appliedExemption,
                'net_payable_pkr' => $netPayable,
                'paid_pkr' => 0.0,
                'balance_pkr' => $netPayable,
                'exemption_reason' => $exemptionReason ? trim($exemptionReason) : null,
                'issued_by_user_id' => $actor->id,
                'issued_at' => $now,
                'version' => 1,
            ]);

            $useAutoLineWaiver = $exemptionPkr === null;

            foreach ($preparedLines as $item) {
                $lineTotal = (float) $item['line_total_pkr'];
                $netLine = $useAutoLineWaiver
                    ? round(max(0.0, $lineTotal - (float) $item['_auto_waiver']), 2)
                    : ($subtotal > 0 ? round($lineTotal * ($netPayable / $subtotal), 2) : 0.0);

                $doctorShare = ServiceTariff::calculateDoctorShare(
                    (string) $item['_share_type'],
                    (float) $item['_share_value'],
                    $netLine,
                    (int) $item['quantity'],
                );
                $hospitalShare = round(max(0.0, $netLine - $doctorShare), 2);

                InvoiceItem::query()->create([
                    'invoice_id' => $invoice->id,
                    'service_tariff_id' => $item['service_tariff_id'],
                    'performing_doctor_user_id' => $item['performing_doctor_user_id'],
                    'description' => $item['description'],
                    'quantity' => $item['quantity'],
                    'base_unit_price_pkr' => $item['base_unit_price_pkr'],
                    'unit_price_pkr' => $item['unit_price_pkr'],
                    'line_total_pkr' => $lineTotal,
                    'doctor_share_pkr' => $doctorShare,
                    'hospital_share_pkr' => $hospitalShare,
                ]);
            }

            // Append immutable charge entry
            FinancialLedgerEntry::query()->create([
                'entry_number' => $this->sequenceService->next('CHG'),
                'invoice_id' => $invoice->id,
                'patient_id' => $canonicalPatient->id,
                'entry_type' => 'charge',
                'payment_method' => null,
                'amount_pkr' => $subtotal,
                'reference_note' => "Invoice {$invoice->invoice_number} issued ({$billingCategory})",
                'recorded_by_user_id' => $actor->id,
                'recorded_at' => $now,
            ]);

            if ($appliedExemption > 0) {
                FinancialLedgerEntry::query()->create([
                    'entry_number' => $this->sequenceService->next('EXM'),
                    'invoice_id' => $invoice->id,
                    'patient_id' => $canonicalPatient->id,
                    'entry_type' => 'exemption',
                    'payment_method' => $billingCategory === 'sehat_card' ? 'sehat_card' : 'govt_waiver',
                    'amount_pkr' => -$appliedExemption,
                    'reference_note' => $exemptionReason ?: "Government / {$billingCategory} exemption",
                    'recorded_by_user_id' => $actor->id,
                    'recorded_at' => $now,
                ]);
            }

            $this->auditLogger->log(
                action: 'billing.invoice.issued',
                actor: $actor,
                subject: $invoice,
                patientId: $canonicalPatient->id,
                newValues: [
                    'invoice_number' => $invoice->invoice_number,
                    'billing_category' => $billingCategory,
                    'items_count' => count($preparedLines),
                    'subtotal_pkr' => $subtotal,
                    'exemption_pkr' => $appliedExemption,
                    'net_payable_pkr' => $netPayable,
                ],
            );

            // Optionally apply patient advance funds immediately at invoice issuance
            if ($applyAdvancePkr > 0 && $invoice->balance_pkr > 0) {
                $advanceToApply = round(min($applyAdvancePkr, $invoice->balance_pkr), 2);
                if ($advanceToApply > 0) {
                    $this->advanceService->applyAdvanceToInvoice(
                        invoice: $invoice,
                        amountPkr: $advanceToApply,
                        cashier: $actor,
                        referenceNote: 'Applied at invoice issuance',
                    );
                }
            }

            return $invoice->fresh(['items.performingDoctor', 'ledgerEntries', 'patient']);
        });
    }

    /**
     * Collect full or partial payment against an issued invoice and append an immutable receipt entry.
     */
    public function recordPayment(
        Invoice $invoice,
        float $amountPkr,
        string $paymentMethod,
        ?string $referenceNote,
        User $cashier,
    ): FinancialLedgerEntry {
        $amount = round($amountPkr, 2);
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Payment amount must be greater than zero.');
        }

        if ($paymentMethod === 'advance') {
            $result = $this->advanceService->applyAdvanceToInvoice($invoice, $amount, $cashier, $referenceNote);

            return $result['ledger'];
        }

        return DB::transaction(function () use ($invoice, $amount, $paymentMethod, $referenceNote, $cashier): FinancialLedgerEntry {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, [Invoice::STATUS_PAID, Invoice::STATUS_VOIDED], true)) {
                throw new \DomainException("Cannot record payment against an invoice with status '{$locked->status}'.");
            }

            if ($amount > round($locked->balance_pkr + 0.001, 2)) {
                throw new \DomainException("Payment of PKR {$amount} exceeds remaining balance of PKR {$locked->balance_pkr}.");
            }

            $now = Carbon::now('UTC');
            $entry = FinancialLedgerEntry::query()->create([
                'entry_number' => $this->sequenceService->next('RCP'),
                'invoice_id' => $locked->id,
                'patient_id' => $locked->patient_id,
                'entry_type' => 'payment',
                'payment_method' => $paymentMethod,
                'amount_pkr' => -$amount,
                'reference_note' => $referenceNote ?: "Payment received for {$locked->invoice_number}",
                'recorded_by_user_id' => $cashier->id,
                'recorded_at' => $now,
            ]);

            $locked->paid_pkr = round($locked->paid_pkr + $amount, 2);
            $locked->balance_pkr = round(max(0.0, $locked->net_payable_pkr - $locked->paid_pkr), 2);
            $locked->status = $locked->balance_pkr <= 0.0 ? Invoice::STATUS_PAID : Invoice::STATUS_PARTIALLY_PAID;
            $locked->version = $locked->version + 1;
            $locked->save();

            $this->auditLogger->log(
                action: 'billing.payment.recorded',
                actor: $cashier,
                subject: $entry,
                patientId: $locked->patient_id,
                newValues: [
                    'receipt_number' => $entry->entry_number,
                    'invoice_number' => $locked->invoice_number,
                    'amount_pkr' => $amount,
                    'payment_method' => $paymentMethod,
                    'remaining_balance_pkr' => $locked->balance_pkr,
                ],
            );

            return $entry;
        });
    }

    /**
     * Void an invoice by appending a compensating ledger reversal (never deleting original ledger rows).
     */
    public function voidInvoice(Invoice $invoice, string $reason, User $actor): Invoice
    {
        return DB::transaction(function () use ($invoice, $reason, $actor): Invoice {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === Invoice::STATUS_VOIDED) {
                throw new \DomainException('Invoice is already voided.');
            }

            $now = Carbon::now('UTC');

            if ($locked->balance_pkr > 0) {
                FinancialLedgerEntry::query()->create([
                    'entry_number' => $this->sequenceService->next('REV'),
                    'invoice_id' => $locked->id,
                    'patient_id' => $locked->patient_id,
                    'entry_type' => 'void_reversal',
                    'payment_method' => null,
                    'amount_pkr' => -$locked->balance_pkr,
                    'reference_note' => "Void reversal: {$reason}",
                    'recorded_by_user_id' => $actor->id,
                    'recorded_at' => $now,
                ]);
            }

            $locked->status = Invoice::STATUS_VOIDED;
            $locked->balance_pkr = 0.0;
            $locked->version = $locked->version + 1;
            $locked->save();

            $this->auditLogger->log(
                action: 'billing.invoice.voided',
                actor: $actor,
                subject: $locked,
                patientId: $locked->patient_id,
                newValues: ['invoice_number' => $locked->invoice_number],
                reason: $reason,
            );

            return $locked;
        });
    }

    /**
     * Gather 1-click suggested billable lines for a patient from active IPD stay, recent Lab orders, and dispensed Medicines.
     *
     * @return array{
     *     advance_balance_pkr: float,
     *     items: list<array{tariff_id: int, code: string, name: string, quantity: int, source: string, performing_doctor_user_id: ?int}>
     * }
     */
    public function pullPendingChargesForPatient(Patient $patient): array
    {
        $canonical = $patient->canonicalPatient();
        $suggested = [];

        // 1. Active IPD admission -> Ward daily room rent
        $activeAdmission = IpdAdmission::query()
            ->with(['ward', 'attendingStaff'])
            ->where('patient_id', $canonical->id)
            ->where('status', IpdAdmission::STATUS_ADMITTED)
            ->latest('admitted_at')
            ->first();

        if ($activeAdmission !== null && $activeAdmission->ward !== null) {
            $wardTariff = ServiceTariff::query()
                ->where('ward_id', $activeAdmission->ward_id)
                ->where('is_active', true)
                ->first();

            if ($wardTariff !== null) {
                $days = max(1, (int) ceil($activeAdmission->admitted_at->diffInHours(Carbon::now('UTC')) / 24));
                $suggested[] = [
                    'tariff_id' => $wardTariff->id,
                    'code' => $wardTariff->code,
                    'name' => $wardTariff->name,
                    'quantity' => $days,
                    'source' => "IPD Stay ({$activeAdmission->admission_number}, {$days} day(s))",
                    'performing_doctor_user_id' => $activeAdmission->attendingStaff?->user_id,
                ];
            }
        }

        // 2. Recent Lab Orders (last 14 days) -> synced Lab Test tariffs
        $recentLabOrders = LabOrder::query()
            ->with('items')
            ->where('patient_id', $canonical->id)
            ->where('ordered_at', '>=', Carbon::now('UTC')->subDays(14))
            ->orderByDesc('ordered_at')
            ->limit(10)
            ->get();

        $labTestIds = $recentLabOrders->flatMap(fn (LabOrder $o) => $o->items->pluck('lab_test_catalog_id'))->filter()->unique()->values();
        if ($labTestIds->isNotEmpty()) {
            $labTariffs = ServiceTariff::query()
                ->whereIn('lab_test_catalog_id', $labTestIds)
                ->where('is_active', true)
                ->get()
                ->keyBy('lab_test_catalog_id');

            foreach ($recentLabOrders as $order) {
                foreach ($order->items as $labItem) {
                    $tariff = $labTariffs->get($labItem->lab_test_catalog_id);
                    if ($tariff !== null) {
                        $suggested[] = [
                            'tariff_id' => $tariff->id,
                            'code' => $tariff->code,
                            'name' => $tariff->name,
                            'quantity' => 1,
                            'source' => "Lab Order {$order->order_number}",
                            'performing_doctor_user_id' => $order->ordered_by_user_id,
                        ];
                    }
                }
            }
        }

        // 3. Recent Dispensed Prescriptions (last 14 days) -> synced Medicine tariffs
        $recentPrescriptions = Prescription::query()
            ->with(['items' => fn ($q) => $q->where('dispensed_quantity', '>', 0)])
            ->where('patient_id', $canonical->id)
            ->where('created_at', '>=', Carbon::now('UTC')->subDays(14))
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        $medIds = $recentPrescriptions->flatMap(fn (Prescription $rx) => $rx->items->pluck('medication_id'))->filter()->unique()->values();
        if ($medIds->isNotEmpty()) {
            $medTariffs = ServiceTariff::query()
                ->whereIn('medication_id', $medIds)
                ->where('is_active', true)
                ->get()
                ->keyBy('medication_id');

            foreach ($recentPrescriptions as $rx) {
                foreach ($rx->items as $rxItem) {
                    $tariff = $medTariffs->get($rxItem->medication_id);
                    if ($tariff !== null && (int) $rxItem->dispensed_quantity > 0) {
                        $suggested[] = [
                            'tariff_id' => $tariff->id,
                            'code' => $tariff->code,
                            'name' => $tariff->name,
                            'quantity' => (int) $rxItem->dispensed_quantity,
                            'source' => "Pharmacy Rx {$rx->prescription_number}",
                            'performing_doctor_user_id' => null,
                        ];
                    }
                }
            }
        }

        return [
            'advance_balance_pkr' => $this->advanceService->getPatientBalance($canonical),
            'items' => $suggested,
        ];
    }

    /**
     * Aggregate Doctor Share Payable & Hospital Share across non-voided paid/partially-paid invoices.
     *
     * @return array{
     *     summary_by_doctor: list<array{doctor_id: int, doctor_name: string, lines_count: int, gross_billed_pkr: float, doctor_share_pkr: float, hospital_share_pkr: float}>,
     *     items: \Illuminate\Database\Eloquent\Collection<int, InvoiceItem>,
     *     totals: array{doctor_share_pkr: float, hospital_share_pkr: float, gross_billed_pkr: float}
     * }
     */
    public function doctorShareReport(?string $fromDate = null, ?string $toDate = null, ?int $doctorUserId = null): array
    {
        $query = InvoiceItem::query()
            ->with(['invoice.patient', 'performingDoctor', 'tariff'])
            ->whereNotNull('performing_doctor_user_id')
            ->where('doctor_share_pkr', '>', 0)
            ->whereHas('invoice', function ($q) use ($fromDate, $toDate): void {
                $q->whereIn('status', [Invoice::STATUS_PAID, Invoice::STATUS_PARTIALLY_PAID]);
                if ($fromDate) {
                    $q->where('issued_at', '>=', Carbon::parse($fromDate)->startOfDay()->utc());
                }
                if ($toDate) {
                    $q->where('issued_at', '<=', Carbon::parse($toDate)->endOfDay()->utc());
                }
            });

        if ($doctorUserId !== null) {
            $query->where('performing_doctor_user_id', $doctorUserId);
        }

        $items = $query->orderByDesc('id')->limit(200)->get();

        $summary = $items
            ->groupBy('performing_doctor_user_id')
            ->map(function ($group, $docId): array {
                $first = $group->first();

                return [
                    'doctor_id' => (int) $docId,
                    'doctor_name' => (string) ($first?->performingDoctor?->name ?? 'Unknown Clinician'),
                    'lines_count' => $group->count(),
                    'gross_billed_pkr' => round((float) $group->sum('line_total_pkr'), 2),
                    'doctor_share_pkr' => round((float) $group->sum('doctor_share_pkr'), 2),
                    'hospital_share_pkr' => round((float) $group->sum('hospital_share_pkr'), 2),
                ];
            })
            ->sortByDesc('doctor_share_pkr')
            ->values()
            ->all();

        return [
            'summary_by_doctor' => $summary,
            'items' => $items,
            'totals' => [
                'gross_billed_pkr' => round((float) $items->sum('line_total_pkr'), 2),
                'doctor_share_pkr' => round((float) $items->sum('doctor_share_pkr'), 2),
                'hospital_share_pkr' => round((float) $items->sum('hospital_share_pkr'), 2),
            ],
        ];
    }
}
