@extends('layouts.app')

@section('title', 'Admin Tariff & Rate Master')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 fw-bold mb-0"><i class="bi bi-sliders me-2 text-primary"></i>Admin Tariff &amp; Government Rate Master</h1>
        <small class="text-muted">Assign hospital rates for Registration, Admission, all 14 Ward Rents, Operations, Labs, Medicines &amp; Doctor's Share with per-category overrides</small>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <form method="POST" action="{{ route('billing.tariffs.sync') }}">
            @csrf
            <button type="submit" class="btn btn-sm btn-outline-primary fw-semibold">
                <i class="bi bi-arrow-repeat me-1"></i>Sync Wards, Labs &amp; Medicines
            </button>
        </form>
        @can('billing.manage')
            <a href="{{ route('billing.doctor-shares.index') }}" class="btn btn-sm btn-outline-success fw-semibold">
                <i class="bi bi-person-badge me-1"></i>Doctor Shares
            </a>
            <a href="{{ route('billing.index') }}" class="btn btn-sm btn-outline-secondary fw-semibold">
                <i class="bi bi-receipt-cutoff me-1"></i>Billing Desk
            </a>
        @endcan
    </div>
</div>

@if($errors->any())
    <div class="alert alert-danger small">
        <ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
    </div>
@endif

{{-- 1. Patient Billing Categories (Public, Private, Govt Employee, Poor, Zakat, Sehat Card) --}}
<div class="hmis-card p-3 mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center border-bottom pb-2 mb-3 gap-2">
        <h2 class="h6 fw-bold mb-0"><i class="bi bi-tags-fill me-1 text-info"></i>Government Hospital Patient Categories &amp; Default Waiver Rules</h2>
        <small class="text-muted">Default waiver applies when no explicit category price override is set on a service</small>
    </div>

    <div class="table-responsive mb-3">
        <table class="table table-sm align-middle small mb-0">
            <thead class="table-light">
                <tr>
                    <th>Code</th>
                    <th>Category Name</th>
                    <th class="text-end">Default Waiver %</th>
                    <th class="text-center">Requires Reference / Approval</th>
                    <th class="text-center">Status</th>
                    <th class="text-end">Quick Edit</th>
                </tr>
            </thead>
            <tbody>
                @foreach($categories as $cat)
                    <tr>
                        <td class="font-monospace fw-semibold">{{ $cat->code }}</td>
                        <td class="fw-semibold">{{ $cat->name }}</td>
                        <td class="text-end font-monospace">{{ number_format($cat->default_waiver_percent, 0) }}%</td>
                        <td class="text-center">
                            @if($cat->requires_reference)
                                <span class="badge bg-warning text-dark">Required</span>
                            @else
                                <span class="badge bg-light text-muted border">Optional</span>
                            @endif
                        </td>
                        <td class="text-center">
                            <span class="badge {{ $cat->is_active ? 'bg-success' : 'bg-secondary' }}">{{ $cat->is_active ? 'Active' : 'Inactive' }}</span>
                        </td>
                        <td class="text-end">
                            <form method="POST" action="{{ route('billing.categories.store') }}" class="d-inline-flex flex-wrap gap-1 justify-content-end align-items-center">
                                @csrf
                                <input type="hidden" name="id" value="{{ $cat->id }}">
                                <input type="hidden" name="code" value="{{ $cat->code }}">
                                <input type="text" name="name" value="{{ $cat->name }}" class="form-control form-control-sm" style="width: 170px;" required>
                                <input type="number" step="0.01" min="0" max="100" name="default_waiver_percent" value="{{ $cat->default_waiver_percent }}" class="form-control form-control-sm" style="width: 75px;" title="Default Waiver %" required>
                                <div class="form-check form-check-inline mb-0 mx-1">
                                    <input class="form-check-input" type="checkbox" name="requires_reference" value="1" {{ $cat->requires_reference ? 'checked' : '' }} title="Require approval/slip reference">
                                    <label class="form-check-label small">Ref</label>
                                </div>
                                <input type="hidden" name="is_active" value="{{ $cat->is_active ? 1 : 0 }}">
                                <button type="submit" class="btn btn-sm btn-outline-primary">Save</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <form method="POST" action="{{ route('billing.categories.store') }}" class="row g-2 align-items-end border-top pt-2">
        @csrf
        <div class="col-md-2">
            <label class="form-label small fw-semibold mb-1">New Category Code</label>
            <input type="text" name="code" class="form-control form-control-sm" placeholder="e.g. army_retired" required>
        </div>
        <div class="col-md-4">
            <label class="form-label small fw-semibold mb-1">Category Name</label>
            <input type="text" name="name" class="form-control form-control-sm" placeholder="e.g. Retired Govt / Armed Forces" required>
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-semibold mb-1">Default Waiver %</label>
            <input type="number" step="0.01" min="0" max="100" name="default_waiver_percent" value="0" class="form-control form-control-sm" required>
        </div>
        <div class="col-md-2">
            <div class="form-check mb-1">
                <input class="form-check-input" type="checkbox" id="new_cat_ref" name="requires_reference" value="1">
                <label class="form-check-label small" for="new_cat_ref">Requires Ref / Slip</label>
            </div>
        </div>
        <div class="col-md-2 d-grid">
            <button type="submit" class="btn btn-sm btn-primary fw-semibold"><i class="bi bi-plus-circle me-1"></i>Add Category</button>
        </div>
    </form>
</div>

<div class="row g-4">
    {{-- 2. Add New Service Rate --}}
    <div class="col-xl-4">
        <div class="hmis-card p-3">
            <h2 class="h6 fw-bold border-bottom pb-2 mb-3"><i class="bi bi-plus-circle me-1 text-primary"></i>Add / Update Service Rate</h2>
            <form method="POST" action="{{ route('billing.tariffs.store') }}">
                @csrf
                <input type="hidden" name="return_group" value="{{ $selectedGroup }}">
                <div class="mb-2">
                    <label class="form-label small fw-semibold mb-1">Service Code <span class="text-danger">*</span></label>
                    <input type="text" name="code" class="form-control form-control-sm text-uppercase" placeholder="e.g. OP-PACEMAKER" required>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold mb-1">Service / Charge Name <span class="text-danger">*</span></label>
                    <input type="text" name="name" class="form-control form-control-sm" placeholder="e.g. Permanent Pacemaker Implantation" required>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold mb-1">Service Group <span class="text-danger">*</span></label>
                    <select name="category" class="form-select form-select-sm" required>
                        @foreach($tariffGroups as $groupKey => $groupLabel)
                            <option value="{{ $groupKey }}" {{ $selectedGroup === $groupKey ? 'selected' : '' }}>{{ $groupLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold mb-1">Linked Ward (Optional — for Ward Rents)</label>
                    <select name="ward_id" class="form-select form-select-sm">
                        <option value="">None</option>
                        @foreach($wards as $ward)
                            <option value="{{ $ward->id }}">{{ $ward->name }} ({{ $ward->code }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold mb-1">Base Standard Rate (PKR) <span class="text-danger">*</span></label>
                    <input type="number" step="0.01" min="0" name="unit_price_pkr" class="form-control form-control-sm" placeholder="0.00" required>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold mb-1">Default Doctor Share</label>
                        <select name="doctor_share_type" class="form-select form-select-sm">
                            <option value="none">None (0)</option>
                            <option value="percentage">Percentage (%)</option>
                            <option value="fixed">Fixed (PKR)</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold mb-1">Share Value</label>
                        <input type="number" step="0.01" min="0" name="doctor_share_value" value="0" class="form-control form-control-sm">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold mb-1">Notes (Optional)</label>
                    <input type="text" name="notes" class="form-control form-control-sm" placeholder="Government notification / tariff order #">
                </div>
                <div class="d-grid">
                    <button type="submit" class="btn btn-primary btn-sm fw-semibold">Save Service Tariff</button>
                </div>
            </form>
        </div>
    </div>

    {{-- 3. Unified Master Rate Table --}}
    <div class="col-xl-8">
        <div class="hmis-card p-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 border-bottom pb-2 mb-3">
                <h2 class="h6 fw-bold mb-0">Hospital Service Rate Master ({{ $tariffs->count() }})</h2>
                <form method="GET" action="{{ route('billing.tariffs.index') }}" class="d-flex flex-wrap gap-2">
                    <select name="group" class="form-select form-select-sm" style="width: 190px;" onchange="this.form.submit()">
                        <option value="all" {{ $selectedGroup === 'all' ? 'selected' : '' }}>All Service Groups</option>
                        @foreach($tariffGroups as $groupKey => $groupLabel)
                            <option value="{{ $groupKey }}" {{ $selectedGroup === $groupKey ? 'selected' : '' }}>{{ $groupLabel }}</option>
                        @endforeach
                    </select>
                    <input type="search" name="q" value="{{ $search }}" class="form-control form-control-sm" style="width: 170px;" placeholder="Search code / name...">
                    <button type="submit" class="btn btn-sm btn-outline-primary">Filter</button>
                </form>
            </div>

            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle small mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Code &amp; Service</th>
                            <th>Group</th>
                            <th>Base Rate &amp; Doctor Share</th>
                            <th class="text-end">Category Overrides</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($tariffs as $tariff)
                            <tr>
                                <td>
                                    <div class="fw-semibold">{{ $tariff->name }}</div>
                                    <span class="font-monospace text-muted">{{ $tariff->code }}</span>
                                    @if($tariff->ward)
                                        <span class="badge bg-info-subtle text-info border ms-1">Ward</span>
                                    @elseif($tariff->labTest)
                                        <span class="badge bg-warning-subtle text-dark border ms-1">LIS Synced</span>
                                    @elseif($tariff->medication)
                                        <span class="badge bg-success-subtle text-success border ms-1">Pharmacy Synced</span>
                                    @endif
                                </td>
                                <td><span class="badge bg-light text-dark border">{{ $tariffGroups[$tariff->category] ?? $tariff->category }}</span></td>
                                <td>
                                    <form method="POST" action="{{ route('billing.tariffs.store') }}" class="d-flex flex-wrap gap-1 align-items-center">
                                        @csrf
                                        <input type="hidden" name="id" value="{{ $tariff->id }}">
                                        <input type="hidden" name="code" value="{{ $tariff->code }}">
                                        <input type="hidden" name="name" value="{{ $tariff->name }}">
                                        <input type="hidden" name="category" value="{{ $tariff->category }}">
                                        <input type="hidden" name="return_group" value="{{ $selectedGroup }}">
                                        <input type="hidden" name="is_active" value="1">
                                        <input type="number" step="0.01" min="0" name="unit_price_pkr" value="{{ $tariff->unit_price_pkr }}" class="form-control form-control-sm" style="width: 95px;" title="Base PKR Rate" required>
                                        <select name="doctor_share_type" class="form-select form-select-sm" style="width: 82px;" title="Doctor Share Type">
                                            <option value="none" {{ $tariff->doctor_share_type === 'none' ? 'selected' : '' }}>No Dr</option>
                                            <option value="percentage" {{ $tariff->doctor_share_type === 'percentage' ? 'selected' : '' }}>Dr %</option>
                                            <option value="fixed" {{ $tariff->doctor_share_type === 'fixed' ? 'selected' : '' }}>Dr PKR</option>
                                        </select>
                                        <input type="number" step="0.01" min="0" name="doctor_share_value" value="{{ $tariff->doctor_share_value }}" class="form-control form-control-sm" style="width: 68px;" title="Doctor Share Value">
                                        <button type="submit" class="btn btn-sm btn-outline-primary">Save</button>
                                    </form>
                                </td>
                                <td class="text-end">
                                    <button type="button" class="btn btn-sm btn-outline-dark" data-bs-toggle="collapse" data-bs-target="#cat-rates-{{ $tariff->id }}">
                                        <i class="bi bi-sliders2 me-1"></i>Categories ({{ $tariff->categoryRates->count() }})
                                    </button>
                                </td>
                            </tr>
                            <tr class="collapse bg-light" id="cat-rates-{{ $tariff->id }}">
                                <td colspan="4" class="p-3">
                                    <div class="fw-bold small mb-2">Category-Specific Rate &amp; Doctor Share Overrides for <code>{{ $tariff->code }}</code> (Leave rate blank to use Base Rate + Default Category Waiver %)</div>
                                    <div class="row g-2">
                                        @foreach($categories as $cat)
                                            @php
                                                $ov = $tariff->categoryRates->firstWhere('billing_category_id', $cat->id);
                                            @endphp
                                            <div class="col-md-6">
                                                <form method="POST" action="{{ route('billing.tariffs.category-rates.store', $tariff) }}" class="border rounded bg-white p-2">
                                                    @csrf
                                                    <input type="hidden" name="billing_category_id" value="{{ $cat->id }}">
                                                    <input type="hidden" name="return_group" value="{{ $selectedGroup }}">
                                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                                        <strong class="small">{{ $cat->name }}</strong>
                                                        <span class="badge bg-light text-muted border">Default -{{ number_format($cat->default_waiver_percent, 0) }}%</span>
                                                    </div>
                                                    <div class="d-flex flex-wrap gap-1 align-items-center">
                                                        <input type="number" step="0.01" min="0" name="override_price_pkr" value="{{ $ov?->override_price_pkr }}" class="form-control form-control-sm" style="width: 105px;" placeholder="Custom PKR">
                                                        <select name="doctor_share_type" class="form-select form-select-sm" style="width: 92px;">
                                                            <option value="inherit" {{ $ov?->doctor_share_type === null ? 'selected' : '' }}>Inherit Dr</option>
                                                            <option value="none" {{ $ov?->doctor_share_type === 'none' ? 'selected' : '' }}>No Dr</option>
                                                            <option value="percentage" {{ $ov?->doctor_share_type === 'percentage' ? 'selected' : '' }}>Dr %</option>
                                                            <option value="fixed" {{ $ov?->doctor_share_type === 'fixed' ? 'selected' : '' }}>Dr PKR</option>
                                                        </select>
                                                        <input type="number" step="0.01" min="0" name="doctor_share_value" value="{{ $ov?->doctor_share_value }}" class="form-control form-control-sm" style="width: 72px;" placeholder="Share">
                                                        <button type="submit" class="btn btn-sm btn-primary">Set</button>
                                                    </div>
                                                </form>
                                            </div>
                                        @endforeach
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center text-muted py-4">No service tariffs match this filter.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
