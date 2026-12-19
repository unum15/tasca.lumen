<?php

namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;

class LedgerLine extends Model
{
    protected $table = 'ledger_lines';

    protected $guarded = ['id'];

    const UPDATED_AT = null;

    protected $casts = ['entry_date' => 'date:Y-m-d'];

    public function document()
    {
        return $this->belongsTo(AccountingDocument::class, 'accounting_document_id');
    }

    public function account()
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }

    public function period()
    {
        return $this->belongsTo(AccountingPeriod::class, 'accounting_period_id');
    }
}
