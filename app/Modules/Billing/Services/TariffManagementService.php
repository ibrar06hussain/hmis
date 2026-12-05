<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Billing\Models\BillingCategory;
use App\Modules\Billing\Models\ServiceTariff;
use App\Modules\Billing\Models\ServiceTariffCategoryRate;
use App\Modules\Lis\Models\LabTestCatalog;
use App\Modules\Organization\Models\Ward;
use App\Modules\Pharmacy\Models\Medication;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TariffManagementService
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Create or update a government hospital patient billing category (e.g., Public, Private, Govt Employee, Poor, Zakat).
     *
     * @param  array{id?: ?int, code: string, name: string, default_waiver_percent: float, requires_reference: bool, is_active: bool, display_order?: int}  $data
     */
    public function saveBillingCategory(array $data, User $actor): BillingCategory
    {
        return DB::transaction(function () use ($data, $actor): BillingCategory {
            $existing = ! empty($data['id'])
                ? BillingCategory::query()->find((int) $data['id'])
                : BillingCategory::query()->where('code', strtolower(trim($data['code'])))->first();

            $oldValues = $existing?->only(['code', 'name', 'default_waiver_percent', 'requires_reference', 'is_active']);

            $category = BillingCategory::query()->updateOrCreate(
                ['id' => $existing?->id],
                [
                    'code' => strtolower(trim(Str::slug($data['code'], '_'))),
                    'name' => trim($data['name']),
                    'default_waiver_percent' => round(min(100.0, max(0.0, (float) $data['default_waiver_percent'])), 2),
                    'requires_reference' => (bool) $data['requires_reference'],
                    'is_active' => (bool) ($data['is_active'] ?? true),
                    'display_order' => (int) ($data['display_order'] ?? ($existing?->display_order ?? 50)),
                ]
            );

            $this->auditLogger->log(
                action: $existing ? 'billing.category.updated' : 'billing.category.created',
                actor: $actor,
                subject: $category,
                oldValues: $oldValues,
                newValues: $category->only(['code', 'name', 'default_waiver_percent', 'requires_reference', 'is_active']),
            );

            return $category;
        });
    }

    /**
     * Create or update a hospital service tariff and sync linked Lab Test / Medicine catalog prices.
     *
     * @param  array{
     *     id?: ?int,
     *     code: string,
     *     name: string,
     *     category: string,
     *     unit_price_pkr: float,
     *     doctor_share_type?: string,
     *     doctor_share_value?: float,
     *     ward_id?: ?int,
     *     lab_test_catalog_id?: ?int,
     *     medication_id?: ?int,
     *     is_active?: bool,
     *     notes?: ?string
     * }  $data
     */
    public function saveTariff(array $data, User $actor): ServiceTariff
    {
        return DB::transaction(function () use ($data, $actor): ServiceTariff {
            $existing = ! empty($data['id'])
                ? ServiceTariff::query()->find((int) $data['id'])
                : ServiceTariff::query()->where('code', strtoupper(trim($data['code'])))->first();

            $oldValues = $existing?->only([
                'code', 'name', 'category', 'unit_price_pkr', 'doctor_share_type', 'doctor_share_value', 'is_active',
            ]);

            $price = round(max(0.0, (float) $data['unit_price_pkr']), 2);
            $shareType = in_array($data['doctor_share_type'] ?? 'none', ServiceTariff::DOCTOR_SHARE_TYPES, true)
                ? (string) ($data['doctor_share_type'] ?? 'none')
                : 'none';
            $shareValue = $shareType === 'none' ? 0.0 : round(max(0.0, (float) ($data['doctor_share_value'] ?? 0)), 2);
            if ($shareType === 'percentage') {
                $shareValue = min(100.0, $shareValue);
            }

            $tariff = ServiceTariff::query()->updateOrCreate(
                ['id' => $existing?->id],
                [
                    'code' => strtoupper(trim($data['code'])),
                    'name' => trim($data['name']),
                    'category' => trim($data['category']),
                    'ward_id' => $data['ward_id'] ?? $existing?->ward_id,
                    'lab_test_catalog_id' => $data['lab_test_catalog_id'] ?? $existing?->lab_test_catalog_id,
                    'medication_id' => $data['medication_id'] ?? $existing?->medication_id,
                    'unit_price_pkr' => $price,
                    'doctor_share_type' => $shareType,
                    'doctor_share_value' => $shareValue,
                    'is_active' => (bool) ($data['is_active'] ?? true),
                    'notes' => isset($data['notes']) ? trim((string) $data['notes']) : $existing?->notes,
                ]
            );

            // Sync price back to LIS catalog or Pharmacy catalog when linked
            if ($tariff->lab_test_catalog_id !== null) {
                LabTestCatalog::query()
                    ->whereKey($tariff->lab_test_catalog_id)
                    ->update(['price_pkr' => $price]);
            }

            if ($tariff->medication_id !== null) {
                Medication::query()
                    ->whereKey($tariff->medication_id)
                    ->update(['unit_price_pkr' => $price]);
            }

            $this->auditLogger->log(
                action: $existing ? 'billing.tariff.updated' : 'billing.tariff.created',
                actor: $actor,
                subject: $tariff,
                oldValues: $oldValues,
                newValues: $tariff->only([
                    'code', 'name', 'category', 'unit_price_pkr', 'doctor_share_type', 'doctor_share_value', 'is_active',
                ]),
            );

            return $tariff;
        });
    }

    /**
     * Save or remove an explicit rate / doctor-share override for a specific ServiceTariff x BillingCategory.
     */
    public function saveCategoryRateOverride(
        ServiceTariff $tariff,
        BillingCategory $category,
        ?float $overridePricePkr,
        ?string $doctorShareType,
        ?float $doctorShareValue,
        User $actor,
    ): ?ServiceTariffCategoryRate {
        return DB::transaction(function () use ($tariff, $category, $overridePricePkr, $doctorShareType, $doctorShareValue, $actor): ?ServiceTariffCategoryRate {
            $existing = ServiceTariffCategoryRate::query()
                ->where('service_tariff_id', $tariff->id)
                ->where('billing_category_id', $category->id)
                ->first();

            $normalizedShareType = ($doctorShareType !== null && $doctorShareType !== '' && $doctorShareType !== 'inherit')
                ? $doctorShareType
                : null;

            // If both price override and doctor share override are cleared, remove the override row
            if ($overridePricePkr === null && $normalizedShareType === null) {
                if ($existing !== null) {
                    $old = $existing->only(['override_price_pkr', 'doctor_share_type', 'doctor_share_value']);
                    $existing->delete();
                    $this->auditLogger->log(
                        action: 'billing.tariff_category_rate.deleted',
                        actor: $actor,
                        subject: $tariff,
                        oldValues: ['category' => $category->code, ...$old],
                    );
                }

                return null;
            }

            $oldValues = $existing?->only(['override_price_pkr', 'doctor_share_type', 'doctor_share_value']);

            $cleanPrice = $overridePricePkr !== null ? round(max(0.0, $overridePricePkr), 2) : null;
            $cleanShareValue = null;
            if ($normalizedShareType !== null) {
                $cleanShareValue = $normalizedShareType === 'none'
                    ? 0.0
                    : round(max(0.0, (float) ($doctorShareValue ?? 0.0)), 2);
                if ($normalizedShareType === 'percentage') {
                    $cleanShareValue = min(100.0, $cleanShareValue);
                }
            }

            $rate = ServiceTariffCategoryRate::query()->updateOrCreate(
                [
                    'service_tariff_id' => $tariff->id,
                    'billing_category_id' => $category->id,
                ],
                [
                    'override_price_pkr' => $cleanPrice,
                    'doctor_share_type' => $normalizedShareType,
                    'doctor_share_value' => $cleanShareValue,
                ]
            );

            $this->auditLogger->log(
                action: 'billing.tariff_category_rate.saved',
                actor: $actor,
                subject: $tariff,
                oldValues: $oldValues ? ['category' => $category->code, ...$oldValues] : null,
                newValues: [
                    'category' => $category->code,
                    'override_price_pkr' => $rate->override_price_pkr,
                    'doctor_share_type' => $rate->doctor_share_type,
                    'doctor_share_value' => $rate->doctor_share_value,
                ],
            );

            return $rate;
        });
    }

    /**
     * Sync all active Wards (14 wards), Lab Tests, and Medications into unified service_tariffs.
     *
     * @return array{wards_synced: int, labs_synced: int, meds_synced: int}
     */
    public function syncCatalogTariffs(?User $actor = null): array
    {
        $wardsSynced = 0;
        $labsSynced = 0;
        $medsSynced = 0;

        $defaultWardRates = [
            'icu' => 3000.00,
            'ccu' => 2500.00,
            'hdu' => 2000.00,
            'private' => 5000.00,
            'cath' => 1500.00,
            'dialysis' => 2500.00,
            'emergency' => 500.00,
            'pediatric' => 500.00,
            'general' => 500.00,
        ];

        // 1. Sync all active Wards -> ward_rent tariffs
        foreach (Ward::query()->where('is_active', true)->orderBy('id')->get() as $ward) {
            $code = 'RENT-'.strtoupper(Str::limit(preg_replace('/[^A-Za-z0-9\-]/', '', str_replace('WARD-', '', $ward->code)) ?: (string) $ward->id, 24, ''));
            $existing = ServiceTariff::query()->where('ward_id', $ward->id)->first()
                ?? ServiceTariff::query()->where('code', $code)->first();

            if ($existing === null) {
                ServiceTariff::query()->create([
                    'code' => $code,
                    'name' => "{$ward->name} — Daily Room/Bed Rent",
                    'category' => 'ward_rent',
                    'ward_id' => $ward->id,
                    'unit_price_pkr' => $defaultWardRates[$ward->ward_type] ?? 800.00,
                    'doctor_share_type' => 'none',
                    'doctor_share_value' => 0,
                    'is_active' => true,
                ]);
                $wardsSynced++;
            } else {
                $existing->update([
                    'ward_id' => $ward->id,
                    'name' => "{$ward->name} — Daily Room/Bed Rent",
                ]);
            }
        }

        // 2. Sync all active Lab Tests -> lab tariffs
        foreach (LabTestCatalog::query()->where('is_active', true)->orderBy('id')->get() as $test) {
            $code = 'LAB-'.strtoupper(Str::limit(preg_replace('/[^A-Za-z0-9\-]/', '', $test->code) ?: (string) $test->id, 26, ''));
            $existing = ServiceTariff::query()->where('lab_test_catalog_id', $test->id)->first()
                ?? ServiceTariff::query()->where('code', $code)->first();

            if ($existing === null) {
                ServiceTariff::query()->create([
                    'code' => $code,
                    'name' => "Lab: {$test->name}",
                    'category' => 'lab',
                    'lab_test_catalog_id' => $test->id,
                    'unit_price_pkr' => round((float) $test->price_pkr, 2),
                    'doctor_share_type' => 'none',
                    'doctor_share_value' => 0,
                    'is_active' => true,
                ]);
                $labsSynced++;
            } elseif ($existing->lab_test_catalog_id === null) {
                $existing->update(['lab_test_catalog_id' => $test->id]);
            }
        }

        // 3. Sync all active Medications -> pharmacy tariffs
        foreach (Medication::query()->where('is_active', true)->orderBy('id')->get() as $med) {
            $code = 'MED-'.strtoupper(Str::limit(preg_replace('/[^A-Za-z0-9\-]/', '', $med->code) ?: (string) $med->id, 26, ''));
            $existing = ServiceTariff::query()->where('medication_id', $med->id)->first()
                ?? ServiceTariff::query()->where('code', $code)->first();

            if ($existing === null) {
                ServiceTariff::query()->create([
                    'code' => $code,
                    'name' => trim("Med: {$med->generic_name} {$med->strength} ({$med->dosage_form})"),
                    'category' => 'pharmacy',
                    'medication_id' => $med->id,
                    'unit_price_pkr' => round((float) $med->unit_price_pkr, 2),
                    'doctor_share_type' => 'none',
                    'doctor_share_value' => 0,
                    'is_active' => true,
                ]);
                $medsSynced++;
            } elseif ($existing->medication_id === null) {
                $existing->update(['medication_id' => $med->id]);
            }
        }

        if ($actor !== null) {
            $this->auditLogger->log(
                action: 'billing.tariffs.catalog_synced',
                actor: $actor,
                newValues: [
                    'wards_synced' => $wardsSynced,
                    'labs_synced' => $labsSynced,
                    'meds_synced' => $medsSynced,
                ],
            );
        }

        return [
            'wards_synced' => $wardsSynced,
            'labs_synced' => $labsSynced,
            'meds_synced' => $medsSynced,
        ];
    }
}
