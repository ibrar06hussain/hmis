<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillingCategory extends Model
{
    protected $fillable = [
        'code',
        'name',
        'default_waiver_percent',
        'requires_reference',
        'is_active',
        'display_order',
    ];

    protected function casts(): array
    {
        return [
            'default_waiver_percent' => 'float',
            'requires_reference' => 'boolean',
            'is_active' => 'boolean',
            'display_order' => 'integer',
        ];
    }

    public function categoryRates(): HasMany
    {
        return $this->hasMany(ServiceTariffCategoryRate::class);
    }

    /**
     * Resolve a category code (supporting legacy codes 'general' -> 'public' and 'indigent_waiver' -> 'poor').
     */
    public static function resolveByCode(string $code): ?self
    {
        $normalized = strtolower(trim($code));
        $direct = self::query()->where('code', $normalized)->first();
        if ($direct !== null) {
            return $direct;
        }

        $alias = match ($normalized) {
            'general' => 'public',
            'indigent_waiver' => 'poor',
            default => null,
        };

        return $alias !== null ? self::query()->where('code', $alias)->first() : null;
    }
}
