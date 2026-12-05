<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceTariffCategoryRate extends Model
{
    protected $fillable = [
        'service_tariff_id',
        'billing_category_id',
        'override_price_pkr',
        'doctor_share_type',
        'doctor_share_value',
    ];

    protected function casts(): array
    {
        return [
            'override_price_pkr' => 'float',
            'doctor_share_value' => 'float',
        ];
    }

    public function tariff(): BelongsTo
    {
        return $this->belongsTo(ServiceTariff::class, 'service_tariff_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(BillingCategory::class, 'billing_category_id');
    }
}
