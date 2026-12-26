<?php

namespace App\Models;

use App\Enums\PurchaseOrderStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PurchaseOrder extends Model
{
    use Auditable;

    protected $fillable = ['supplier_id', 'site_id', 'order_date', 'expected_date', 'supplier_ref', 'notes'];

    protected function casts(): array
    {
        return [
            'status' => PurchaseOrderStatus::class,
            'order_date' => 'date',
            'expected_date' => 'date',
            'payment_due_date' => 'date',
            'approved_at' => 'datetime',
            'paid_at' => 'datetime',
            'sent_at' => 'datetime',
            'closed_at' => 'datetime',
            'pallet_check' => 'array',
            'pallet_override_at' => 'datetime',
            'pallet_top_up' => 'array',
            'subtotal' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'site_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class)->orderBy('sort_order')->orderBy('id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class)->latest('id');
    }

    public function emails(): HasMany
    {
        return $this->hasMany(PurchaseOrderEmail::class)->latest('id');
    }

    public function latestEmail(): HasOne
    {
        return $this->hasOne(PurchaseOrderEmail::class)->latestOfMany();
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function palletOverrider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pallet_override_by');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
