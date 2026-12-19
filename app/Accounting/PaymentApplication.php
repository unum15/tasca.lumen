<?php

namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;

class PaymentApplication extends Model
{
    protected $table = 'payment_applications';

    protected $guarded = ['id'];

    public function payment()
    {
        return $this->belongsTo(AccountingDocument::class, 'payment_document_id');
    }

    public function applied()
    {
        return $this->belongsTo(AccountingDocument::class, 'applied_document_id');
    }
}
