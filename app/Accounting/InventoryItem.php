<?php

namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;

class InventoryItem extends Model
{
    protected $table = 'inventory_items';

    protected $guarded = ['id'];

    protected $casts = ['inactive' => 'boolean'];

    public function stores()
    {
        return $this->hasMany(InventoryItemStore::class);
    }

    public function vendors()
    {
        return $this->hasMany(InventoryItemVendor::class);
    }

    public function layers()
    {
        return $this->hasMany(InventoryLayer::class);
    }
}
