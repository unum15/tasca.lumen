<?php

namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;

class InventoryLayer extends Model
{
    protected $table = 'inventory_layers';

    protected $guarded = ['id'];

    protected $casts = ['received_on' => 'date:Y-m-d'];

    public function item()
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function uses()
    {
        return $this->hasMany(InventoryLayerUse::class);
    }
}
