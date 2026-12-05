<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    protected $fillable = [
        'invoice_id',
        'service_tariff_id',
        'performing_doctor_user_id',
        'description',
        'quantity',
        'base_unit_price_pkr',
        'unit_price_pkr',
        'line_total_pkr',
        'doctor_share_pkr',
        'hospital_share_pkr',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'base_unit_price_pkr' => 'float',
            'unit_price_pkr' => 'float',
            'line_total_pkr' => 'float',
            'doctor_share_pkr' => 'float',
            'hospital_share_pkr' => 'float',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function tariff(): BelongsTo
    {
        return $this->belongsTo(ServiceTariff::class, 'service_tariff_id');
    }

    public function performingDoctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performing_doctor_user_id');
    }
}
