<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Billing\Models\BillingCategory;
use App\Modules\Billing\Models\FinancialLedgerEntry;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\PatientAdvance;
use App\Modules\Billing\Models\ServiceTariff;
use App\Modules\Billing\Services\BillingService;
use App\Modules\Billing\Services\PatientAdvanceService;
use App\Modules\Ipd\Models\IpdAdmission;
use App\Modules\Patient\Models\Patient;
use App\Support\OfflineQrSvg;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class BillingDeskController extends Controller
{
    public function __construct(
        private readonly BillingService $billingService,
        private readonly PatientAdvanceService $advanceService,
    ) {}

    public function index(): View
    {
        Gate::authorize('manage', Invoice::class);

        $invoices = Invoice::query()
            ->with(['patient', 'items.performingDoctor', 'issuedBy'])
            ->orderByDesc('issued_at')
            ->limit(50)
            ->get();

        $ledgerEntries = FinancialLedgerEntry::query()
            ->with(['patient', 'invoice', 'recordedBy'])
            ->orderByDesc('recorded_at')
            ->limit(30)
            ->get();

        $billingCategories = BillingCategory::query()
            ->where('is_active', true)
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();

        $tariffs = ServiceTariff::query()
            ->with('categoryRates.category')
            ->where('is_active', true)
            ->orderBy('category')
            ->orderBy('name')
            ->get();

        $activePatients = Patient::query()->active()->orderByDesc('id')->limit(100)->get();

        $doctors = User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['consultant', 'medical_officer', 'resident']))
            ->orderBy('name')
            ->get(['id', 'name']);

        $recentAdvances = PatientAdvance::query()
            ->with(['patient', 'invoice', 'recordedBy'])
            ->orderByDesc('recorded_at')
            ->limit(25)
            ->get();

        $activeAdmissions = IpdAdmission::query()
            ->with(['patient', 'ward'])
            ->where('status', IpdAdmission::STATUS_ADMITTED)
            ->orderByDesc('admitted_at')
            ->limit(50)
            ->get();

        // Pre-compute client-side rate matrix JSON for instant live category pricing in the Billing Cart
        $tariffMatrix = $tariffs->map(function (ServiceTariff $t) use ($billingCategories): array {
            $perCategory = [];
            foreach ($billingCategories as $cat) {
                $perCategory[$cat->code] = $t->resolvePricingForCategory($cat);
            }

            return [
                'id' => $t->id,
                'code' => $t->code,
                'name' => $t->name,
                'category' => $t->category,
                'unit_price_pkr' => $t->unit_price_pkr,
                'pricing' => $perCategory,
            ];
        })->keyBy('id')->all();

        $categoryMeta = $billingCategories->mapWithKeys(fn (BillingCategory $cat): array => [
            $cat->code => [
                'name' => $cat->name,
                'default_waiver_percent' => $cat->default_waiver_percent,
                'requires_reference' => $cat->requires_reference,
            ],
        ])->all();

        return view('modules.billing.index', [
            'invoices' => $invoices,
            'ledgerEntries' => $ledgerEntries,
            'tariffs' => $tariffs,
            'billingCategories' => $billingCategories,
            'activePatients' => $activePatients,
            'doctors' => $doctors,
            'recentAdvances' => $recentAdvances,
            'activeAdmissions' => $activeAdmissions,
            'tariffMatrix' => $tariffMatrix,
            'categoryMeta' => $categoryMeta,
        ]);
    }

    public function pendingCharges(Patient $patient): JsonResponse
    {
        Gate::authorize('manage', Invoice::class);

        return response()->json($this->billingService->pullPendingChargesForPatient($patient));
    }

    public function storeInvoice(Request $request): RedirectResponse
    {
        Gate::authorize('manage', Invoice::class);

        $allowedCategoryCodes = BillingCategory::query()->where('is_active', true)->pluck('code')
            ->merge(['general', 'public', 'private', 'sehat_card', 'zakat', 'govt_employee', 'poor', 'indigent_waiver'])
            ->unique()
            ->values()
            ->all();

        $validated = $request->validate([
            'patient_id' => ['required', 'integer', 'exists:patients,id'],
            'billing_category' => ['required', Rule::in($allowedCategoryCodes)],
            // Legacy single-line payload support
            'tariff_id' => ['nullable', 'integer', 'exists:service_tariffs,id'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:500'],
            'performing_doctor_user_id' => ['nullable', 'integer', 'exists:users,id'],
            // Multi-item cart payload
            'items' => ['nullable', 'array', 'min:1'],
            'items.*.tariff_id' => ['required_with:items', 'integer', 'exists:service_tariffs,id'],
            'items.*.quantity' => ['required_with:items', 'integer', 'min:1', 'max:500'],
            'items.*.performing_doctor_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'exemption_pkr' => ['nullable', 'numeric', 'min:0'],
            'exemption_reason' => ['nullable', 'string', 'max:255'],
            'apply_advance_pkr' => ['nullable', 'numeric', 'min:0'],
        ]);

        $lines = [];
        if (! empty($validated['items']) && is_array($validated['items'])) {
            foreach ($validated['items'] as $item) {
                $lines[] = [
                    'tariff_id' => (int) $item['tariff_id'],
                    'quantity' => (int) $item['quantity'],
                    'performing_doctor_user_id' => ! empty($item['performing_doctor_user_id'])
                        ? (int) $item['performing_doctor_user_id']
                        : null,
                ];
            }
        } elseif (! empty($validated['tariff_id'])) {
            $lines[] = [
                'tariff_id' => (int) $validated['tariff_id'],
                'quantity' => (int) ($validated['quantity'] ?? 1),
                'performing_doctor_user_id' => ! empty($validated['performing_doctor_user_id'])
                    ? (int) $validated['performing_doctor_user_id']
                    : null,
            ];
        }

        if ($lines === []) {
            return back()->withInput()->withErrors(['invoice' => 'Please add at least one service item to the invoice.']);
        }

        $patient = Patient::query()->findOrFail((int) $validated['patient_id']);

        /** @var User $user */
        $user = $request->user();

        $explicitExemption = $request->filled('exemption_pkr') ? (float) $validated['exemption_pkr'] : null;
        $applyAdvance = (float) ($validated['apply_advance_pkr'] ?? 0);

        try {
            $invoice = $this->billingService->createInvoice(
                patient: $patient,
                lines: $lines,
                billingCategory: (string) $validated['billing_category'],
                exemptionPkr: $explicitExemption,
                exemptionReason: $validated['exemption_reason'] ?? null,
                actor: $user,
                applyAdvancePkr: $applyAdvance,
            );
        } catch (\InvalidArgumentException|\DomainException $e) {
            return back()->withInput()->withErrors(['invoice' => $e->getMessage()]);
        }

        return redirect()
            ->route('billing.index')
            ->with('status', "Invoice {$invoice->invoice_number} issued (Net Payable: PKR ".number_format($invoice->net_payable_pkr, 2).", Balance: PKR ".number_format($invoice->balance_pkr, 2).').');
    }

    public function recordPayment(Request $request, Invoice $invoice): RedirectResponse
    {
        Gate::authorize('manage', Invoice::class);

        $validated = $request->validate([
            'amount_pkr' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', Rule::in(['cash', 'card', 'bank_transfer', 'sehat_card', 'govt_waiver', 'advance'])],
            'reference_note' => ['nullable', 'string', 'max:255'],
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $receipt = $this->billingService->recordPayment(
                invoice: $invoice,
                amountPkr: (float) $validated['amount_pkr'],
                paymentMethod: (string) $validated['payment_method'],
                referenceNote: $validated['reference_note'] ?? null,
                cashier: $user,
            );
        } catch (\InvalidArgumentException|\DomainException $e) {
            return back()->withErrors(['payment' => $e->getMessage()]);
        }

        return redirect()
            ->route('billing.index')
            ->with('status', "Payment recorded — Immutable Receipt {$receipt->entry_number} (PKR ".number_format(abs($receipt->amount_pkr), 2).').');
    }

    public function storeAdvance(Request $request): RedirectResponse
    {
        Gate::authorize('manage', Invoice::class);

        $validated = $request->validate([
            'patient_id' => ['required', 'integer', 'exists:patients,id'],
            'ipd_admission_id' => ['nullable', 'integer', 'exists:ipd_admissions,id'],
            'amount_pkr' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', Rule::in(['cash', 'card', 'bank_transfer'])],
            'reference_note' => ['nullable', 'string', 'max:255'],
        ]);

        $patient = Patient::query()->findOrFail((int) $validated['patient_id']);

        /** @var User $cashier */
        $cashier = $request->user();

        try {
            $advance = $this->advanceService->collectAdvance(
                patient: $patient,
                amountPkr: (float) $validated['amount_pkr'],
                paymentMethod: (string) $validated['payment_method'],
                referenceNote: $validated['reference_note'] ?? null,
                cashier: $cashier,
                ipdAdmissionId: ! empty($validated['ipd_admission_id']) ? (int) $validated['ipd_admission_id'] : null,
            );
        } catch (\InvalidArgumentException|\DomainException $e) {
            return back()->withInput()->withErrors(['advance' => $e->getMessage()]);
        }

        return redirect()
            ->route('billing.index')
            ->with('status', "Advance deposit collected — Receipt {$advance->receipt_number} (PKR ".number_format($advance->amount_pkr, 2).').');
    }

    public function refundAdvance(Request $request): RedirectResponse
    {
        Gate::authorize('manage', Invoice::class);

        $validated = $request->validate([
            'patient_id' => ['required', 'integer', 'exists:patients,id'],
            'amount_pkr' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['required', Rule::in(['cash', 'bank_transfer'])],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $patient = Patient::query()->findOrFail((int) $validated['patient_id']);

        /** @var User $cashier */
        $cashier = $request->user();

        try {
            $refund = $this->advanceService->refundAdvance(
                patient: $patient,
                amountPkr: (float) $validated['amount_pkr'],
                paymentMethod: (string) $validated['payment_method'],
                reason: (string) $validated['reason'],
                cashier: $cashier,
            );
        } catch (\InvalidArgumentException|\DomainException $e) {
            return back()->withInput()->withErrors(['advance' => $e->getMessage()]);
        }

        return redirect()
            ->route('billing.index')
            ->with('status', "Advance refunded — Receipt {$refund->receipt_number} (PKR ".number_format(abs($refund->amount_pkr), 2).').');
    }

    public function applyAdvance(Request $request, Invoice $invoice): RedirectResponse
    {
        Gate::authorize('manage', Invoice::class);

        $validated = $request->validate([
            'amount_pkr' => ['required', 'numeric', 'gt:0'],
            'reference_note' => ['nullable', 'string', 'max:255'],
        ]);

        /** @var User $cashier */
        $cashier = $request->user();

        try {
            $res = $this->advanceService->applyAdvanceToInvoice(
                invoice: $invoice,
                amountPkr: (float) $validated['amount_pkr'],
                cashier: $cashier,
                referenceNote: $validated['reference_note'] ?? null,
            );
        } catch (\InvalidArgumentException|\DomainException $e) {
            return back()->withErrors(['advance' => $e->getMessage()]);
        }

        return redirect()
            ->route('billing.index')
            ->with('status', "Advance applied ({$res['advance']->receipt_number}) to {$invoice->invoice_number}.");
    }

    public function doctorShares(Request $request): View
    {
        Gate::authorize('manage', Invoice::class);

        $from = $request->query('from') ? (string) $request->query('from') : null;
        $to = $request->query('to') ? (string) $request->query('to') : null;
        $doctorId = $request->query('doctor_id') ? (int) $request->query('doctor_id') : null;

        $report = $this->billingService->doctorShareReport($from, $to, $doctorId);
        $doctors = User::query()
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['consultant', 'medical_officer', 'resident']))
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('modules.billing.doctor-shares', [
            'report' => $report,
            'doctors' => $doctors,
            'from' => $from,
            'to' => $to,
            'selectedDoctorId' => $doctorId,
        ]);
    }

    public function voidInvoice(Request $request, Invoice $invoice): RedirectResponse
    {
        Gate::authorize('manage', Invoice::class);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $this->billingService->voidInvoice($invoice, (string) $validated['reason'], $user);
        } catch (\DomainException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return redirect()
            ->route('billing.index')
            ->with('warning', "Invoice {$invoice->invoice_number} voided with compensating ledger reversal.");
    }

    public function receipt(Invoice $invoice): View
    {
        Gate::authorize('manage', Invoice::class);

        $invoice->load(['patient', 'items.performingDoctor', 'issuedBy', 'ledgerEntries.recordedBy', 'encounter.department']);

        $qrPayload = sprintf(
            'GCH-RCP|%s|MRN:%s|NET:%0.2f|PAID:%0.2f|BAL:%0.2f',
            $invoice->invoice_number,
            $invoice->patient->mrn,
            $invoice->net_payable_pkr,
            $invoice->paid_pkr,
            $invoice->balance_pkr,
        );

        return view('modules.billing.receipt', [
            'invoice' => $invoice,
            'qrSvg' => OfflineQrSvg::render($qrPayload, 110),
        ]);
    }
}
