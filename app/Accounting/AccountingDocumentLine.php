<?php

namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;

class AccountingDocumentLine extends Model
{
    protected $table = 'accounting_document_lines';

    protected $guarded = ['id'];

    protected $casts = ['line_date' => 'date:Y-m-d'];

    public function document()
    {
        return $this->belongsTo(AccountingDocument::class, 'accounting_document_id');
    }

    public function account()
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }

    public function item()
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
