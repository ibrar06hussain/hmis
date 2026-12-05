<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Modules\Lis\Models\LabTestCatalog;
use App\Modules\Organization\Models\Ward;
use App\Modules\Pharmacy\Models\Medication;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceTariff extends Model
{
    public const CATEGORIES = [
        'registration' => 'Patient Registration',
        'admission' => 'Patient Admission',
        'consultation' => 'OPD / Consultation',
        'ward_rent' => 'Ward / Room Rent (Per Day)',
        'bed_day' => 'Bed Charges (Per Day)',
        'operation' => 'Operation / Surgery Charges',
        'procedure' => 'Cardiac / Cath / Dialysis Procedure',
        'lab' => 'Laboratory Test',
        'imaging' => 'Radiology / Imaging',
        'pharmacy' => 'Medicine / Pharmacy',
        'other' => 'Other Charges',
    ];

    public const DOCTOR_SHARE_TYPES = ['none', 'fixed', 'percentage'];

    protected $fillable = [
        'code',
        'name',
        'category',
        'ward_id',
        'lab_test_catalog_id',
        'medication_id',
        'unit_price_pkr',
        'doctor_share_type',
        'doctor_share_value',
        'is_active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'unit_price_pkr' => 'float',
            'doctor_share_value' => 'float',
            'is_active' => 'boolean',
        ];
    }

    public function ward(): BelongsTo
    {
        return $this->belongsTo(Ward::class);
    }

    public function labTest(): BelongsTo
    {
        return $this->belongsTo(LabTestCatalog::class, 'lab_test_catalog_id');
    }

    public function medication(): BelongsTo
    {
        return $this->belongsTo(Medication::class);
    }

    public function categoryRates(): HasMany
    {
        return $this->hasMany(ServiceTariffCategoryRate::class);
    }

    /**
     * Resolve hybrid effective pricing and doctor share rule for a given billing category.
     *
     * @return array{
     *     base_unit_price_pkr: float,
     *     effective_unit_price_pkr: float,
     *     has_price_override: bool,
     *     auto_waiver_per_unit_pkr: float,
     *     doctor_share_type: string,
     *     doctor_share_value: float
     * }
     */
    public function resolvePricingForCategory(?BillingCategory $category): array
    {
        $basePrice = round((float) $this->unit_price_pkr, 2);
        $override = $category !== null
            ? $this->categoryRates->firstWhere('billing_category_id', $category->id)
            : null;

        $hasPriceOverride = $override !== null && $override->override_price_pkr !== null;
        $effectiveUnitPrice = $hasPriceOverride
            ? round((float) $override->override_price_pkr, 2)
            : $basePrice;

        $autoWaiverPerUnit = 0.0;
        if (! $hasPriceOverride && $category !== null && $category->default_waiver_percent > 0) {
            $autoWaiverPerUnit = round($effectiveUnitPrice * ($category->default_waiver_percent / 100.0), 2);
        }

        $doctorShareType = ($override !== null && $override->doctor_share_type !== null)
            ? (string) $override->doctor_share_type
            : (string) ($this->doctor_share_type ?: 'none');

        $doctorShareValue = ($override !== null && $override->doctor_share_type !== null)
            ? round((float) ($override->doctor_share_value ?? 0.0), 2)
            : round((float) ($this->doctor_share_value ?? 0.0), 2);

        return [
            'base_unit_price_pkr' => $basePrice,
            'effective_unit_price_pkr' => $effectiveUnitPrice,
            'has_price_override' => $hasPriceOverride,
            'auto_waiver_per_unit_pkr' => $autoWaiverPerUnit,
            'doctor_share_type' => $doctorShareType,
            'doctor_share_value' => $doctorShareValue,
        ];
    }

    public static function calculateDoctorShare(string $shareType, float $shareValue, float $netLineAmount, int $quantity): float
    {
        if ($shareType === 'none' || $shareValue <= 0 || $netLineAmount <= 0) {
            return 0.0;
        }

        if ($shareType === 'percentage') {
            $pct = min(100.0, max(0.0, $shareValue));

            return round($netLineAmount * ($pct / 100.0), 2);
        }

        if ($shareType === 'fixed') {
            return round(min($netLineAmount, $shareValue * max(1, $quantity)), 2);
        }

        return 0.0;
    }
}
