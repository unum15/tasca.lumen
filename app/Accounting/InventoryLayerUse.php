<?php

namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;

class InventoryLayerUse extends Model
{
    protected $table = 'inventory_layer_uses';

    protected $guarded = ['id'];

    const UPDATED_AT = null;

    public function layer()
    {
        return $this->belongsTo(InventoryLayer::class, 'inventory_layer_id');
    }
}
