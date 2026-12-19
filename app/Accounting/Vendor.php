<?php

namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;

class Vendor extends Model
{
    protected $table = 'vendors';

    protected $guarded = ['id'];

    protected $casts = ['inactive' => 'boolean', 'first_date' => 'date:Y-m-d'];

    public function documents()
    {
        return $this->hasMany(AccountingDocument::class);
    }
}
