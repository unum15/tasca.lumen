<?php

namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;

class InventoryItemVendor extends Model
{
    protected $table = 'inventory_item_vendors';

    protected $guarded = ['id'];

    public function item()
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }
}
