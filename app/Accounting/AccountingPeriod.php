<?php

namespace App\Accounting;

use Illuminate\Database\Eloquent\Model;

class AccountingPeriod extends Model
{
    protected $table = 'accounting_periods';

    protected $guarded = ['id'];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'locked_at' => 'datetime',
    ];

    /** The period a date falls in, or null if there is none. */
    public static function forDate($date): ?AccountingPeriod
    {
        $day = substr((string) ($date instanceof \DateTimeInterface ? $date->format('Y-m-d') : $date), 0, 10);
        return static::where('start_date', '<=', $day)->where('end_date', '>=', $day)->first();
    }

    public function isLocked(): bool
    {
        return $this->locked_at !== null;
    }
}
