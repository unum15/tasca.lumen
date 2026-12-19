<?php

namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;

class AccountingDocument extends Model
{
    /** Types that post to the ledger; the others (quotes, orders) only record what was agreed. */
    const POSTING_TYPES = [
        'journal_entry', 'bill', 'vendor_credit', 'invoice', 'customer_credit',
        'adjustment', 'transfer', 'receipt', 'payment',
    ];

    protected $table = 'accounting_documents';

    protected $guarded = ['id'];

    protected $casts = [
        'document_date' => 'date:Y-m-d',
        'due_date' => 'date:Y-m-d',
        'closed_date' => 'date:Y-m-d',
        'closed' => 'boolean',
        'waiting' => 'boolean',
    ];

    public function lines()
    {
        return $this->hasMany(AccountingDocumentLine::class)->orderBy('line_number')->orderBy('id');
    }

    public function ledgerLines()
    {
        return $this->hasMany(LedgerLine::class);
    }

    public function period()
    {
        return $this->belongsTo(AccountingPeriod::class, 'accounting_period_id');
    }

    public function account()
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }

    public function client()
    {
        return $this->belongsTo('App\Client');
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    /** Payments and credits applied to this invoice or bill. */
    public function applications()
    {
        return $this->hasMany(PaymentApplication::class, 'applied_document_id');
    }

    /** Invoices and bills this payment pays. */
    public function paymentApplications()
    {
        return $this->hasMany(PaymentApplication::class, 'payment_document_id');
    }

    public function posts(): bool
    {
        return in_array($this->type, self::POSTING_TYPES, true);
    }
}
