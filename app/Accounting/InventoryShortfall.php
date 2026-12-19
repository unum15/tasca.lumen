<?php

namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;

class InventoryShortfall extends Model
{
    protected $table = 'inventory_shortfalls';

    protected $guarded = ['id'];

    protected $casts = ['used_on' => 'date:Y-m-d'];
}
