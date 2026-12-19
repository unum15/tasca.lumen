<?php

namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;

class InventoryItemStore extends Model
{
    protected $table = 'inventory_item_stores';

    protected $guarded = ['id'];

    protected $casts = ['counted_on' => 'date:Y-m-d'];

    public function item()
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }
}
