<?php

namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;

class LedgerAccount extends Model
{
    protected $table = 'ledger_accounts';

    protected $guarded = ['id'];

    protected $casts = ['heading_only' => 'boolean', 'inactive' => 'boolean'];

    public function parent()
    {
        return $this->belongsTo(LedgerAccount::class, 'parent_id');
    }

    public function ledgerLines()
    {
        return $this->hasMany(LedgerLine::class);
    }
}
