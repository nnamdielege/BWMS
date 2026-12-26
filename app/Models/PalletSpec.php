<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** How a supplier's pallet is built: layers, and the layer types that go on it. The weight is for reference only. */
class PalletSpec extends Model
{
    use Auditable;

    protected $fillable = ['supplier_id', 'name', 'layers', 'max_weight_kg', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['layers' => 'integer', 'max_weight_kg' => 'decimal:2', 'is_active' => 'boolean'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function layerTypes(): HasMany
    {
        return $this->hasMany(PalletLayerType::class)->orderBy('id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(PalletProductAssignment::class);
    }
}
