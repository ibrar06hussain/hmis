<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Models\User;
use App\Modules\Ipd\Models\IpdAdmission;
use App\Modules\Patient\Models\Patient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Append-only immutable Patient Advance Wallet ledger (deposits, invoice applications, refunds).
 */
class PatientAdvance extends Model
{
    public const TYPE_DEPOSIT = 'deposit';

    public const TYPE_APPLIED = 'applied';

    public const TYPE_REFUND = 'refund';

    public $timestamps = false;

    protected $fillable = [
        'uuid',
        'receipt_number',
        'patient_id',
        'ipd_admission_id',
        'invoice_id',
        'entry_type',
        'payment_method',
        'amount_pkr',
        'reference_note',
        'recorded_by_user_id',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_pkr' => 'float',
            'recorded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $entry): void {
            if (empty($entry->uuid)) {
                $entry->uuid = (string) Str::uuid7();
            }
        });

        static::updating(function (): void {
            throw new \LogicException('Patient advance ledger entries are immutable. Record a compensating refund or adjustment instead.');
        });

        static::deleting(function (): void {
            throw new \LogicException('Patient advance ledger entries cannot be deleted.');
        });
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function admission(): BelongsTo
    {
        return $this->belongsTo(IpdAdmission::class, 'ipd_admission_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}
