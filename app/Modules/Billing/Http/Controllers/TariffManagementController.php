<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Billing\Models\BillingCategory;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\ServiceTariff;
use App\Modules\Billing\Services\TariffManagementService;
use App\Modules\Organization\Models\Ward;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TariffManagementController extends Controller
{
    public function __construct(
        private readonly TariffManagementService $tariffService,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize('manageTariffs', Invoice::class);

        $selectedGroup = (string) $request->query('group', 'all');
        $search = trim((string) $request->query('q', ''));

        $categories = BillingCategory::query()
            ->orderBy('display_order')
            ->orderBy('name')
            ->get();

        $tariffQuery = ServiceTariff::query()
            ->with(['ward', 'labTest', 'medication', 'categoryRates.category'])
            ->orderBy('category')
            ->orderBy('name');

        if ($selectedGroup !== '' && $selectedGroup !== 'all') {
            $tariffQuery->where('category', $selectedGroup);
        }

        if ($search !== '') {
            $tariffQuery->where(function ($q) use ($search): void {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        $tariffs = $tariffQuery->get();
        $wards = Ward::query()->where('is_active', true)->orderBy('name')->get();

        return view('modules.billing.tariffs', [
            'categories' => $categories,
            'tariffs' => $tariffs,
            'tariffGroups' => ServiceTariff::CATEGORIES,
            'selectedGroup' => $selectedGroup,
            'search' => $search,
            'wards' => $wards,
        ]);
    }

    public function storeTariff(Request $request): RedirectResponse
    {
        Gate::authorize('manageTariffs', Invoice::class);

        $validated = $request->validate([
            'id' => ['nullable', 'integer', 'exists:service_tariffs,id'],
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:160'],
            'category' => ['required', Rule::in(array_keys(ServiceTariff::CATEGORIES))],
            'unit_price_pkr' => ['required', 'numeric', 'min:0'],
            'doctor_share_type' => ['required', Rule::in(ServiceTariff::DOCTOR_SHARE_TYPES)],
            'doctor_share_value' => ['nullable', 'numeric', 'min:0'],
            'ward_id' => ['nullable', 'integer', 'exists:wards,id'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $tariff = $this->tariffService->saveTariff([
            ...$validated,
            'is_active' => $request->boolean('is_active', true),
        ], $actor);

        return redirect()
            ->route('billing.tariffs.index', ['group' => $request->input('return_group', 'all')])
            ->with('status', "Rate saved for {$tariff->code} — {$tariff->name} (PKR ".number_format($tariff->unit_price_pkr, 2).').');
    }

    public function storeCategoryRate(Request $request, ServiceTariff $tariff): RedirectResponse
    {
        Gate::authorize('manageTariffs', Invoice::class);

        $validated = $request->validate([
            'billing_category_id' => ['required', 'integer', 'exists:billing_categories,id'],
            'override_price_pkr' => ['nullable', 'numeric', 'min:0'],
            'doctor_share_type' => ['nullable', Rule::in(['inherit', 'none', 'fixed', 'percentage'])],
            'doctor_share_value' => ['nullable', 'numeric', 'min:0'],
        ]);

        $category = BillingCategory::query()->findOrFail((int) $validated['billing_category_id']);

        /** @var User $actor */
        $actor = $request->user();

        $overridePrice = $request->filled('override_price_pkr') ? (float) $validated['override_price_pkr'] : null;
        $shareType = $validated['doctor_share_type'] ?? 'inherit';
        $shareValue = $request->filled('doctor_share_value') ? (float) $validated['doctor_share_value'] : null;

        $this->tariffService->saveCategoryRateOverride(
            tariff: $tariff,
            category: $category,
            overridePricePkr: $overridePrice,
            doctorShareType: $shareType,
            doctorShareValue: $shareValue,
            actor: $actor,
        );

        return redirect()
            ->route('billing.tariffs.index', ['group' => $request->input('return_group', 'all')])
            ->with('status', "Category rate rule updated for {$tariff->code} ({$category->name}).");
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        Gate::authorize('manageTariffs', Invoice::class);

        $validated = $request->validate([
            'id' => ['nullable', 'integer', 'exists:billing_categories,id'],
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:120'],
            'default_waiver_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'requires_reference' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $category = $this->tariffService->saveBillingCategory([
            ...$validated,
            'requires_reference' => $request->boolean('requires_reference'),
            'is_active' => $request->boolean('is_active', true),
        ], $actor);

        return redirect()
            ->route('billing.tariffs.index')
            ->with('status', "Patient billing category '{$category->name}' saved (Default waiver: {$category->default_waiver_percent}%).");
    }

    public function syncCatalogs(Request $request): RedirectResponse
    {
        Gate::authorize('manageTariffs', Invoice::class);

        /** @var User $actor */
        $actor = $request->user();

        $counts = $this->tariffService->syncCatalogTariffs($actor);

        return redirect()
            ->route('billing.tariffs.index')
            ->with('status', "Catalog sync complete: {$counts['wards_synced']} ward(s), {$counts['labs_synced']} lab test(s), and {$counts['meds_synced']} medicine(s) added to Rate Master.");
    }
}
