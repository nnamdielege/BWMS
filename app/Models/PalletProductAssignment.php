<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A product's place on a supplier's pallet: its layer type, and which of its packs is one carton. */
class PalletProductAssignment extends Model
{
    use Auditable;

    protected $fillable = ['pallet_spec_id', 'product_id', 'pallet_layer_type_id', 'carton_unit_id'];

    public function spec(): BelongsTo
    {
        return $this->belongsTo(PalletSpec::class, 'pallet_spec_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function layerType(): BelongsTo
    {
        return $this->belongsTo(PalletLayerType::class, 'pallet_layer_type_id');
    }

    public function cartonUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'carton_unit_id');
    }
}
