@extends('layouts.app')

@section('title', 'Billing, Category Rates, Advances & Ledger')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 fw-bold mb-0"><i class="bi bi-receipt-cutoff me-2 text-primary"></i>Hospital Billing, Category Tariffs, Advances &amp; Ledger</h1>
        <small class="text-muted">Hybrid Government Hospital pricing (Public, Private, Govt Employee, Poor, Zakat, Sehat Card), Advance Wallet &amp; Doctor's Share tracking</small>
    </div>
    <div class="d-flex flex-wrap gap-2">
        @can('billing.manage_tariffs')
            <a href="{{ route('billing.tariffs.index') }}" class="btn btn-sm btn-primary fw-semibold">
                <i class="bi bi-sliders me-1"></i>Admin Rate Master
            </a>
        @endcan
        <a href="{{ route('billing.doctor-shares.index') }}" class="btn btn-sm btn-outline-success fw-semibold">
            <i class="bi bi-person-badge me-1"></i>Doctor Share Report
        </a>
    </div>
</div>

@if($errors->any())
    <div class="alert alert-danger small">
        <ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
    </div>
@endif

<div class="row g-4">
    {{-- Left Column: Multi-Item Billing Cart + Issued Invoices + Ledger --}}
    <div class="col-xl-7">
        {{-- Multi-Item Billing Cart --}}
        <div class="hmis-card p-3 mb-4 border-primary border-opacity-25">
            <div class="d-flex flex-wrap justify-content-between align-items-center border-bottom pb-2 mb-3 gap-2">
                <h2 class="h6 fw-bold mb-0"><i class="bi bi-cart-plus me-1 text-primary"></i>Issue Multi-Item Hospital Invoice</h2>
                <div class="d-flex align-items-center gap-2">
                    <span id="cart-advance-badge" class="badge bg-info-subtle text-info border d-none">Advance Available: PKR 0.00</span>
                    <button type="button" id="btn-pull-charges" class="btn btn-sm btn-outline-primary fw-semibold" disabled>
                        <i class="bi bi-cloud-download me-1"></i>Pull Patient Charges (IPD/Lab/Med)
                    </button>
                </div>
            </div>

            <form method="POST" action="{{ route('billing.invoices.store') }}" id="multi-invoice-form">
                @csrf
                <div class="row g-2 mb-3">
                    <div class="col-md-6">
                        <label for="patient_id" class="form-label small fw-semibold mb-1">Patient <span class="text-danger">*</span></label>
                        <select id="patient_id" name="patient_id" class="form-select form-select-sm" required>
                            <option value="">Select patient...</option>
                            @foreach($activePatients as $p)
                                <option value="{{ $p->id }}">{{ $p->mrn }} — {{ $p->full_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label for="billing_category" class="form-label small fw-semibold mb-1">Patient Category <span class="text-danger">*</span></label>
                        <select id="billing_category" name="billing_category" class="form-select form-select-sm" required>
                            @foreach($billingCategories as $cat)
                                <option value="{{ $cat->code }}">
                                    {{ $cat->name }}@if($cat->default_waiver_percent > 0) (Default -{{ number_format($cat->default_waiver_percent, 0) }}%)@endif
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>

                {{-- Cart Lines Table --}}
                <div class="table-responsive mb-2">
                    <table class="table table-sm align-middle small mb-0" id="billing-cart-table">
                        <thead class="table-light">
                            <tr>
                                <th style="min-width: 220px;">Service / Ward Rent / Lab / Med / Operation</th>
                                <th style="width: 72px;">Qty</th>
                                <th style="min-width: 145px;">Performing Doctor</th>
                                <th class="text-end" style="width: 90px;">Rate</th>
                                <th class="text-end" style="width: 95px;">Line Total</th>
                                <th style="width: 36px;"></th>
                            </tr>
                        </thead>
                        <tbody id="billing-cart-body"></tbody>
                    </table>
                </div>

                <div class="d-flex justify-content-between align-items-center mb-3">
                    <button type="button" id="btn-add-cart-row" class="btn btn-sm btn-outline-secondary">
                        <i class="bi bi-plus-lg me-1"></i>Add Service Line
                    </button>
                    <small id="pull-status-msg" class="text-muted"></small>
                </div>

                {{-- Live Summary & Exemption / Advance Row --}}
                <div class="bg-light border rounded p-2 px-3 mb-3 small">
                    <div class="row g-2 align-items-center">
                        <div class="col-sm-3">
                            <div class="text-muted">Subtotal</div>
                            <div class="fw-bold font-monospace" id="sum-subtotal">PKR 0.00</div>
                        </div>
                        <div class="col-sm-3">
                            <div class="text-muted">Auto Waiver</div>
                            <div class="fw-bold font-monospace text-success" id="sum-waiver">PKR 0.00</div>
                        </div>
                        <div class="col-sm-3">
                            <div class="text-muted">Doctor Share</div>
                            <div class="fw-bold font-monospace text-info" id="sum-doc-share">PKR 0.00</div>
                        </div>
                        <div class="col-sm-3 text-sm-end">
                            <div class="text-muted">Est. Net Payable</div>
                            <div class="fw-bold font-monospace fs-6 text-primary" id="sum-net">PKR 0.00</div>
                        </div>
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-md-3">
                        <label for="exemption_pkr" class="form-label small fw-semibold mb-1">Custom Waiver (Optional)</label>
                        <input type="number" step="0.01" min="0" id="exemption_pkr" name="exemption_pkr" class="form-control form-control-sm" placeholder="Auto by category">
                    </div>
                    <div class="col-md-5">
                        <label for="exemption_reason" class="form-label small fw-semibold mb-1">
                            Approval / Category Ref <span id="ref-required-star" class="text-danger d-none">*</span>
                        </label>
                        <input type="text" id="exemption_reason" name="exemption_reason" class="form-control form-control-sm" placeholder="Zakat slip # / Employee ID / Sehat Card # / MS note">
                    </div>
                    <div class="col-md-4">
                        <label for="apply_advance_pkr" class="form-label small fw-semibold mb-1">Apply Advance (PKR)</label>
                        <input type="number" step="0.01" min="0" id="apply_advance_pkr" name="apply_advance_pkr" value="0" class="form-control form-control-sm">
                    </div>
                </div>

                <div class="d-grid">
                    <button type="submit" class="btn btn-primary fw-semibold btn-touch">
                        <i class="bi bi-check2-circle me-1"></i>Issue Audited Invoice
                    </button>
                </div>
            </form>
        </div>

        {{-- Issued Invoices --}}
        <div class="hmis-card p-3 mb-4">
            <h2 class="h6 fw-bold border-bottom pb-2 mb-3">Issued Invoices ({{ $invoices->count() }})</h2>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0 small">
                    <thead class="table-light">
                        <tr>
                            <th>Invoice #</th>
                            <th>Patient</th>
                            <th>Category</th>
                            <th class="text-end">Net (PKR)</th>
                            <th class="text-end">Balance</th>
                            <th>Status</th>
                            <th class="text-end">Cashier Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($invoices as $inv)
                            <tr>
                                <td class="font-monospace fw-semibold">
                                    {{ $inv->invoice_number }}
                                    <div class="text-muted" style="font-size: 0.7rem;">{{ $inv->items->count() }} item(s)</div>
                                </td>
                                <td>
                                    <div class="fw-semibold">{{ $inv->patient->full_name }}</div>
                                    <span class="text-muted hmis-mrn-badge">{{ $inv->patient->mrn }}</span>
                                </td>
                                <td><span class="badge bg-light text-dark border text-uppercase">{{ str_replace('_', ' ', $inv->billing_category) }}</span></td>
                                <td class="text-end font-monospace">{{ number_format($inv->net_payable_pkr, 2) }}</td>
                                <td class="text-end font-monospace fw-bold {{ $inv->balance_pkr > 0 ? 'text-danger' : 'text-success' }}">{{ number_format($inv->balance_pkr, 2) }}</td>
                                <td>
                                    <span class="badge {{ $inv->status === 'paid' ? 'bg-success' : ($inv->status === 'voided' ? 'bg-dark' : 'bg-warning text-dark') }} text-uppercase">
                                        {{ str_replace('_', ' ', $inv->status) }}
                                    </span>
                                </td>
                                <td class="text-end text-nowrap">
                                    <a href="{{ route('billing.invoices.receipt', $inv) }}" class="btn btn-sm btn-outline-secondary me-1" title="Print Bilingual Receipt">
                                        <i class="bi bi-printer"></i>
                                    </a>
                                    @if(in_array($inv->status, ['issued', 'partially_paid'], true))
                                        <form method="POST" action="{{ route('billing.invoices.pay', $inv) }}" class="d-inline-flex gap-1 align-items-center">
                                            @csrf
                                            <input type="number" step="0.01" name="amount_pkr" value="{{ $inv->balance_pkr }}" max="{{ $inv->balance_pkr }}" class="form-control form-control-sm" style="width: 85px;" required>
                                            <select name="payment_method" class="form-select form-select-sm" style="width: 92px;">
                                                <option value="cash">Cash</option>
                                                <option value="card">Card</option>
                                                <option value="bank_transfer">Bank</option>
                                                <option value="advance">Advance</option>
                                                <option value="sehat_card">Sehat Card</option>
                                            </select>
                                            <button type="submit" class="btn btn-sm btn-success">Pay</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center text-muted py-4">No invoices issued yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- Right Column: Patient Advance Wallet + Immutable Ledger --}}
    <div class="col-xl-5">
        {{-- Patient Advance Deposit & Refund Wallet --}}
        <div class="hmis-card p-3 mb-4">
            <h2 class="h6 fw-bold border-bottom pb-2 mb-3"><i class="bi bi-wallet2 me-1 text-info"></i>Patient Advance Wallet (Deposits &amp; Refunds)</h2>

            <ul class="nav nav-tabs nav-fill small mb-3" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active fw-semibold" data-bs-toggle="tab" data-bs-target="#tab-collect-advance" type="button">Collect Advance</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#tab-refund-advance" type="button">Refund Surplus</button>
                </li>
            </ul>

            <div class="tab-content mb-3">
                <div class="tab-pane fade show active" id="tab-collect-advance">
                    <form method="POST" action="{{ route('billing.advances.store') }}">
                        @csrf
                        <div class="mb-2">
                            <label class="form-label small fw-semibold mb-1">Patient <span class="text-danger">*</span></label>
                            <select name="patient_id" class="form-select form-select-sm" required>
                                <option value="">Select patient...</option>
                                @foreach($activePatients as $p)
                                    <option value="{{ $p->id }}">{{ $p->mrn }} — {{ $p->full_name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-semibold mb-1">Linked IPD Admission (Optional)</label>
                            <select name="ipd_admission_id" class="form-select form-select-sm">
                                <option value="">General Patient Advance</option>
                                @foreach($activeAdmissions as $adm)
                                    <option value="{{ $adm->id }}">{{ $adm->admission_number }} — {{ $adm->patient?->full_name }} ({{ $adm->ward?->name }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label small fw-semibold mb-1">Amount (PKR) <span class="text-danger">*</span></label>
                                <input type="number" step="0.01" min="1" name="amount_pkr" class="form-control form-control-sm" required>
                            </div>
                            <div class="col-6">
                                <label class="form-label small fw-semibold mb-1">Method</label>
                                <select name="payment_method" class="form-select form-select-sm">
                                    <option value="cash">Cash</option>
                                    <option value="card">Card</option>
                                    <option value="bank_transfer">Bank Transfer</option>
                                </select>
                            </div>
                        </div>
                        <div class="mb-2">
                            <input type="text" name="reference_note" class="form-control form-control-sm" placeholder="e.g. Admission advance / Surgery deposit">
                        </div>
                        <div class="d-grid">
                            <button type="submit" class="btn btn-sm btn-info text-white fw-semibold">Collect Advance Receipt</button>
                        </div>
                    </form>
                </div>

                <div class="tab-pane fade" id="tab-refund-advance">
                    <form method="POST" action="{{ route('billing.advances.refund') }}">
                        @csrf
                        <div class="mb-2">
                            <label class="form-label small fw-semibold mb-1">Patient <span class="text-danger">*</span></label>
                            <select name="patient_id" class="form-select form-select-sm" required>
                                <option value="">Select patient...</option>
                                @foreach($activePatients as $p)
                                    <option value="{{ $p->id }}">{{ $p->mrn }} — {{ $p->full_name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label small fw-semibold mb-1">Refund (PKR) <span class="text-danger">*</span></label>
                                <input type="number" step="0.01" min="1" name="amount_pkr" class="form-control form-control-sm" required>
                            </div>
                            <div class="col-6">
                                <label class="form-label small fw-semibold mb-1">Method</label>
                                <select name="payment_method" class="form-select form-select-sm">
                                    <option value="cash">Cash</option>
                                    <option value="bank_transfer">Bank Transfer</option>
                                </select>
                            </div>
                        </div>
                        <div class="mb-2">
                            <input type="text" name="reason" class="form-control form-control-sm" placeholder="Mandatory refund reason (e.g. Excess deposit on discharge)" required>
                        </div>
                        <div class="d-grid">
                            <button type="submit" class="btn btn-sm btn-outline-danger fw-semibold">Issue Audited Refund</button>
                        </div>
                    </form>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-sm mb-0 small">
                    <thead class="table-light">
                        <tr><th>Receipt #</th><th>Patient</th><th>Type</th><th class="text-end">Amount</th></tr>
                    </thead>
                    <tbody>
                        @forelse($recentAdvances as $adv)
                            <tr>
                                <td class="font-monospace">{{ $adv->receipt_number }}</td>
                                <td>{{ $adv->patient?->full_name }}</td>
                                <td><span class="badge {{ $adv->entry_type === 'deposit' ? 'bg-success' : ($adv->entry_type === 'refund' ? 'bg-danger' : 'bg-info text-dark') }} text-uppercase">{{ $adv->entry_type }}</span></td>
                                <td class="text-end font-monospace fw-semibold">{{ number_format($adv->amount_pkr, 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center text-muted py-2">No advance entries yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        {{-- Immutable Financial Ledger --}}
        <div class="hmis-card p-3">
            <h2 class="h6 fw-bold border-bottom pb-2 mb-3"><i class="bi bi-journal-check me-2 text-success"></i>Append-Only Financial Ledger (Immutable)</h2>
            <div class="table-responsive">
                <table class="table table-sm mb-0 small">
                    <thead class="table-light">
                        <tr><th>Entry #</th><th>Type</th><th>Invoice</th><th>Method</th><th class="text-end">Amount</th></tr>
                    </thead>
                    <tbody>
                        @forelse($ledgerEntries as $entry)
                            <tr>
                                <td class="font-monospace">{{ $entry->entry_number }}</td>
                                <td><span class="badge bg-secondary text-uppercase">{{ str_replace('_', ' ', $entry->entry_type) }}</span></td>
                                <td class="font-monospace">{{ $entry->invoice?->invoice_number }}</td>
                                <td class="text-uppercase">{{ $entry->payment_method ?? '—' }}</td>
                                <td class="text-end font-monospace fw-semibold">{{ number_format($entry->amount_pkr, 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-3">No ledger entries recorded yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    const tariffMatrix = @json($tariffMatrix);
    const categoryMeta = @json($categoryMeta);
    const tariffsList = Object.values(tariffMatrix);
    const doctorsList = @json($doctors);
    const pendingUrlTemplate = @json(route('billing.patients.pending-charges', ['patient' => '__PID__']));

    const cartBody = document.getElementById('billing-cart-body');
    const patientSelect = document.getElementById('patient_id');
    const categorySelect = document.getElementById('billing_category');
    const pullBtn = document.getElementById('btn-pull-charges');
    const pullMsg = document.getElementById('pull-status-msg');
    const advanceBadge = document.getElementById('cart-advance-badge');
    const customExemptionInput = document.getElementById('exemption_pkr');
    const refInput = document.getElementById('exemption_reason');
    const refStar = document.getElementById('ref-required-star');

    let rowCounter = 0;

    function buildTariffOptions(selectedId) {
        return tariffsList.map(function (t) {
            const sel = String(t.id) === String(selectedId) ? 'selected' : '';
            return `<option value="${t.id}" ${sel}>[${t.category.toUpperCase()}] ${t.name} (${t.code})</option>`;
        }).join('');
    }

    function buildDoctorOptions(selectedId) {
        const opts = ['<option value="">None</option>'];
        doctorsList.forEach(function (d) {
            const sel = String(d.id) === String(selectedId) ? 'selected' : '';
            opts.push(`<option value="${d.id}" ${sel}>${d.name}</option>`);
        });
        return opts.join('');
    }

    function addCartRow(tariffId = null, qty = 1, doctorId = null) {
        const idx = rowCounter++;
        const tr = document.createElement('tr');
        tr.dataset.rowIdx = idx;
        tr.innerHTML = `
            <td><select name="items[${idx}][tariff_id]" class="form-select form-select-sm cart-tariff" required>${buildTariffOptions(tariffId)}</select></td>
            <td><input type="number" name="items[${idx}][quantity]" value="${qty}" min="1" max="500" class="form-control form-control-sm cart-qty" required></td>
            <td><select name="items[${idx}][performing_doctor_user_id]" class="form-select form-select-sm cart-doctor">${buildDoctorOptions(doctorId)}</select></td>
            <td class="text-end font-monospace cart-rate">0.00</td>
            <td class="text-end font-monospace fw-semibold cart-line-total">0.00</td>
            <td class="text-end"><button type="button" class="btn btn-sm btn-outline-danger py-0 px-1 cart-remove" title="Remove">&times;</button></td>
        `;
        cartBody.appendChild(tr);
        tr.querySelector('.cart-tariff').addEventListener('change', recalculateCart);
        tr.querySelector('.cart-qty').addEventListener('input', recalculateCart);
        tr.querySelector('.cart-remove').addEventListener('click', function () {
            if (cartBody.querySelectorAll('tr').length > 1) {
                tr.remove();
                recalculateCart();
            }
        });
        recalculateCart();
    }

    function recalculateCart() {
        const catCode = categorySelect.value;
        const meta = categoryMeta[catCode] || { default_waiver_percent: 0, requires_reference: false };
        if (meta.requires_reference) {
            refStar.classList.remove('d-none');
            refInput.required = true;
        } else {
            refStar.classList.add('d-none');
            refInput.required = false;
        }

        let subtotal = 0;
        let autoWaiver = 0;
        let totalDocShare = 0;

        cartBody.querySelectorAll('tr').forEach(function (tr) {
            const tariffId = tr.querySelector('.cart-tariff').value;
            const qty = Math.max(1, parseInt(tr.querySelector('.cart-qty').value || '1', 10));
            const t = tariffMatrix[tariffId];
            if (!t) return;

            const p = (t.pricing && t.pricing[catCode]) ? t.pricing[catCode] : {
                effective_unit_price_pkr: t.unit_price_pkr,
                auto_waiver_per_unit_pkr: 0,
                doctor_share_type: 'none',
                doctor_share_value: 0
            };

            const rate = Number(p.effective_unit_price_pkr || 0);
            const lineTotal = rate * qty;
            const lineWaiver = Number(p.auto_waiver_per_unit_pkr || 0) * qty;
            const netLine = Math.max(0, lineTotal - lineWaiver);

            let docShare = 0;
            if (p.doctor_share_type === 'percentage') {
                docShare = netLine * (Math.min(100, Number(p.doctor_share_value || 0)) / 100);
            } else if (p.doctor_share_type === 'fixed') {
                docShare = Math.min(netLine, Number(p.doctor_share_value || 0) * qty);
            }

            subtotal += lineTotal;
            autoWaiver += lineWaiver;
            totalDocShare += docShare;

            tr.querySelector('.cart-rate').textContent = rate.toFixed(2);
            tr.querySelector('.cart-line-total').textContent = lineTotal.toFixed(2);
        });

        const explicitExemption = customExemptionInput.value !== '' ? Math.min(subtotal, Math.max(0, Number(customExemptionInput.value))) : autoWaiver;
        const netPayable = Math.max(0, subtotal - explicitExemption);

        document.getElementById('sum-subtotal').textContent = 'PKR ' + subtotal.toFixed(2);
        document.getElementById('sum-waiver').textContent = 'PKR ' + explicitExemption.toFixed(2);
        document.getElementById('sum-doc-share').textContent = 'PKR ' + totalDocShare.toFixed(2);
        document.getElementById('sum-net').textContent = 'PKR ' + netPayable.toFixed(2);
    }

    async function fetchPatientPending(populateRows) {
        const pid = patientSelect.value;
        if (!pid) {
            pullBtn.disabled = true;
            advanceBadge.classList.add('d-none');
            return;
        }
        pullBtn.disabled = false;
        const url = pendingUrlTemplate.replace('__PID__', pid);
        try {
            const resp = await fetch(url, { headers: { 'Accept': 'application/json' } });
            if (!resp.ok) return;
            const data = await resp.json();
            const bal = Number(data.advance_balance_pkr || 0);
            advanceBadge.textContent = 'Advance Available: PKR ' + bal.toFixed(2);
            advanceBadge.classList.remove('d-none');

            if (populateRows) {
                if (Array.isArray(data.items) && data.items.length > 0) {
                    cartBody.innerHTML = '';
                    data.items.forEach(function (item) {
                        addCartRow(item.tariff_id, item.quantity, item.performing_doctor_user_id);
                    });
                    pullMsg.textContent = `Loaded ${data.items.length} charge(s) from patient IPD/Lab/Pharmacy records.`;
                } else {
                    pullMsg.textContent = 'No recent IPD stay, Lab orders, or dispensed Pharmacy items found for this patient.';
                }
            }
        } catch (e) {
            pullMsg.textContent = 'Unable to load pending charges.';
        }
    }

    document.getElementById('btn-add-cart-row').addEventListener('click', function () {
        addCartRow();
    });
    patientSelect.addEventListener('change', function () {
        pullMsg.textContent = '';
        fetchPatientPending(false);
    });
    pullBtn.addEventListener('click', function () {
        fetchPatientPending(true);
    });
    categorySelect.addEventListener('change', recalculateCart);
    customExemptionInput.addEventListener('input', recalculateCart);

    if (tariffsList.length > 0) {
        addCartRow(tariffsList[0].id, 1, null);
    }
})();
</script>
@endsection
