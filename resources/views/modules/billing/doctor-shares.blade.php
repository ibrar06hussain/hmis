@extends('layouts.app')

@section('title', 'Doctor Share Payable Report')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 no-print">
    <div>
        <h1 class="h4 fw-bold mb-0"><i class="bi bi-person-badge-fill me-2 text-success"></i>Doctor Share Payable Report</h1>
        <small class="text-muted">Calculated immutably from paid &amp; partially paid hospital invoices (voided invoices excluded)</small>
    </div>
    <div class="d-flex gap-2">
        <button type="button" class="btn btn-sm btn-primary fw-semibold" onclick="window.print()">
            <i class="bi bi-printer me-1"></i>Print Report
        </button>
        <a href="{{ route('billing.index') }}" class="btn btn-sm btn-outline-secondary">Back to Billing Desk</a>
    </div>
</div>

<form method="GET" action="{{ route('billing.doctor-shares.index') }}" class="hmis-card p-3 mb-4 no-print">
    <div class="row g-2 align-items-end">
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">From Date</label>
            <input type="date" name="from" value="{{ $from }}" class="form-control form-control-sm">
        </div>
        <div class="col-md-3">
            <label class="form-label small fw-semibold mb-1">To Date</label>
            <input type="date" name="to" value="{{ $to }}" class="form-control form-control-sm">
        </div>
        <div class="col-md-4">
            <label class="form-label small fw-semibold mb-1">Performing Doctor</label>
            <select name="doctor_id" class="form-select form-select-sm">
                <option value="">All Doctors</option>
                @foreach($doctors as $doc)
                    <option value="{{ $doc->id }}" {{ (int) $selectedDoctorId === $doc->id ? 'selected' : '' }}>{{ $doc->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2 d-grid">
            <button type="submit" class="btn btn-sm btn-primary fw-semibold">Filter Report</button>
        </div>
    </div>
</form>

<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="hmis-card p-3">
            <div class="small text-muted">Gross Billed (Tagged Items)</div>
            <div class="h4 fw-bold font-monospace mb-0">PKR {{ number_format($report['totals']['gross_billed_pkr'], 2) }}</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="hmis-card p-3 border-success">
            <div class="small text-success fw-semibold">Total Doctor Share Payable</div>
            <div class="h4 fw-bold font-monospace text-success mb-0">PKR {{ number_format($report['totals']['doctor_share_pkr'], 2) }}</div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="hmis-card p-3">
            <div class="small text-muted">Hospital Share Retained</div>
            <div class="h4 fw-bold font-monospace text-primary mb-0">PKR {{ number_format($report['totals']['hospital_share_pkr'], 2) }}</div>
        </div>
    </div>
</div>

<div class="hmis-card p-3 mb-4">
    <h2 class="h6 fw-bold border-bottom pb-2 mb-3">Summary by Doctor</h2>
    <div class="table-responsive">
        <table class="table table-sm align-middle small mb-0">
            <thead class="table-light">
                <tr>
                    <th>Doctor</th>
                    <th class="text-center">Billable Lines</th>
                    <th class="text-end">Gross Billed (PKR)</th>
                    <th class="text-end">Doctor Share Payable (PKR)</th>
                    <th class="text-end">Hospital Share (PKR)</th>
                </tr>
            </thead>
            <tbody>
                @forelse($report['summary_by_doctor'] as $row)
                    <tr>
                        <td class="fw-semibold">{{ $row['doctor_name'] }}</td>
                        <td class="text-center">{{ $row['lines_count'] }}</td>
                        <td class="text-end font-monospace">{{ number_format($row['gross_billed_pkr'], 2) }}</td>
                        <td class="text-end font-monospace fw-bold text-success">{{ number_format($row['doctor_share_pkr'], 2) }}</td>
                        <td class="text-end font-monospace">{{ number_format($row['hospital_share_pkr'], 2) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-muted py-3">No paid doctor-share items found for this period.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="hmis-card p-3">
    <h2 class="h6 fw-bold border-bottom pb-2 mb-3">Itemized Doctor Share Ledger</h2>
    <div class="table-responsive">
        <table class="table table-sm align-middle small mb-0">
            <thead class="table-light">
                <tr>
                    <th>Invoice #</th>
                    <th>Patient</th>
                    <th>Category</th>
                    <th>Service</th>
                    <th>Doctor</th>
                    <th class="text-end">Line Total</th>
                    <th class="text-end">Doctor Share</th>
                    <th class="text-end">Hospital Share</th>
                </tr>
            </thead>
            <tbody>
                @forelse($report['items'] as $item)
                    <tr>
                        <td class="font-monospace">{{ $item->invoice?->invoice_number }}</td>
                        <td>{{ $item->invoice?->patient?->full_name }}</td>
                        <td><span class="badge bg-light text-dark border text-uppercase">{{ str_replace('_', ' ', (string) $item->invoice?->billing_category) }}</span></td>
                        <td>{{ $item->description }} &times; {{ $item->quantity }}</td>
                        <td class="fw-semibold">{{ $item->performingDoctor?->name }}</td>
                        <td class="text-end font-monospace">{{ number_format($item->line_total_pkr, 2) }}</td>
                        <td class="text-end font-monospace fw-bold text-success">{{ number_format($item->doctor_share_pkr, 2) }}</td>
                        <td class="text-end font-monospace">{{ number_format($item->hospital_share_pkr, 2) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-center text-muted py-3">No itemized records yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
