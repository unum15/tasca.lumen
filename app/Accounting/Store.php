<?php

namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;

class Store extends Model
{
    protected $table = 'stores';

    protected $guarded = ['id'];

    protected $casts = ['inactive' => 'boolean'];
}
