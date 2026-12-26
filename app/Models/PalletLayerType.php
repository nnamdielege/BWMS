<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A kind of layer on a pallet, e.g. "Sodas", 26 cartons. Products of one type can share a layer. */
class PalletLayerType extends Model
{
    use Auditable;

    protected $fillable = ['pallet_spec_id', 'name', 'cartons_per_layer'];

    protected function casts(): array
    {
        return ['cartons_per_layer' => 'integer'];
    }

    public function spec(): BelongsTo
    {
        return $this->belongsTo(PalletSpec::class, 'pallet_spec_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(PalletProductAssignment::class);
    }
}
