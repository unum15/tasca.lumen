<?php

namespace App\Accounting;

use Illuminate\Support\Facades\DB;

/**
 * Compares the imported books with PhreeBooks (PHREEBOOKS_PLAN.md, step 1): counts,
 * account balances per period (against PhreeBooks' journal and its own period totals),
 * open invoices and bills, stock quantity and value per item and store, and bank
 * reconciliations. Amounts are compared in cents.
 *
 * Some differences are known and expected; they are returned as explained, with the
 * reason, and don't count as failures:
 * - amounts with fractions of a cent in PhreeBooks, rounded to cents on import;
 * - PhreeBooks' period totals disagreeing with its own journal;
 * - stock values a cent apart, as unit costs are kept to 6 decimals.
 */
class PhreeBooksVerifier
{
    private $pb;
    private array $results = [];
    private array $journalBalances = [];   // PhreeBooks journal, account/period => cents
    private array $centFractions = [];     // account/period => lines with fractions of a cent

    public function __construct(string $connection = 'phreebooks_import')
    {
        $this->pb = DB::connection($connection);
    }

    /**
     * @return array check name => ['compared' => n, 'differences' => [[key, phreebooks, tasca], ...],
     *               'explained' => [[key, phreebooks, tasca, reason], ...]]
     */
    public function run(): array
    {
        $this->results = [];
        $this->counts();
        $this->balancesAgainstJournal();
        $this->balancesAgainstPeriodTotals();
        $this->openDocuments();
        $this->stock();
        $this->reconciliations();
        return $this->results;
    }

    private function result(string $check, int $compared, array $differences, array $explained = []): void
    {
        $this->results[$check] = ['compared' => $compared, 'differences' => $differences, 'explained' => $explained];
    }

    /**
     * @param callable|null $explain fn(key, phreebooks, tasca): ?string, the reason a difference is expected
     */
    private function compareMaps(string $check, array $phreebooks, array $tasca, callable $format = null, callable $explain = null): void
    {
        $format = $format ?: function ($value) {
            return $value === null ? 'none' : (string) $value;
        };
        $differences = [];
        $explained = [];
        $keys = array_unique(array_merge(array_keys($phreebooks), array_keys($tasca)));
        sort($keys);
        foreach ($keys as $key) {
            $a = $phreebooks[$key] ?? null;
            $b = $tasca[$key] ?? null;
            if (($a ?? 0) != ($b ?? 0)) {
                $reason = $explain ? $explain($key, $a, $b) : null;
                if ($reason !== null) {
                    $explained[] = [$key, $format($a), $format($b), $reason];
                } else {
                    $differences[] = [$key, $format($a), $format($b)];
                }
            }
        }
        $this->result($check, count($keys), $differences, $explained);
    }

    private function counts(): void
    {
        $journals = array_keys(PhreeBooksImporter::JOURNAL_TYPES);
        $pairs = [
            'accounts' => [$this->pb->table('chart_of_accounts')->count(), DB::table('ledger_accounts')->count()],
            'periods' => [$this->pb->table('accounting_periods')->count(), DB::table('accounting_periods')->count()],
            'vendors' => [$this->pb->table('contacts')->where('type', 'v')->count(), DB::table('vendors')->count()],
            'items' => [$this->pb->table('inventory')->count(), DB::table('inventory_items')->count()],
            'entries' => [$this->pb->table('journal_main')->whereIn('journal_id', $journals)->count(), DB::table('accounting_documents')->count()],
            'entry lines' => [
                $this->pb->table('journal_item')->join('journal_main', 'journal_main.id', '=', 'journal_item.ref_id')
                    ->whereIn('journal_main.journal_id', $journals)->count(),
                DB::table('accounting_document_lines')->count(),
            ],
            'bank reconciliations' => [$this->pb->table('reconciliation')->count(), DB::table('bank_reconciliations')->count()],
            'stock layers' => [$this->pb->table('inventory_history')->count(), DB::table('inventory_layers')->count()],
            'stock layer uses' => [$this->pb->table('inventory_cogs_usage')->count(), DB::table('inventory_layer_uses')->count()],
            'stock shortfalls' => [$this->pb->table('inventory_cogs_owed')->count(), DB::table('inventory_shortfalls')->count()],
        ];
        $this->compareMaps('row counts', array_map(function ($p) {
            return $p[0];
        }, $pairs), array_map(function ($p) {
            return $p[1];
        }, $pairs));
    }

    /** Debits minus credits per account and period, in cents, from Tasca's ledger. */
    private function tascaBalances(): array
    {
        $rows = DB::table('ledger_lines')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.ledger_account_id')
            ->join('accounting_periods', 'accounting_periods.id', '=', 'ledger_lines.accounting_period_id')
            ->groupBy('ledger_accounts.number', 'accounting_periods.number')
            ->select('ledger_accounts.number as account', 'accounting_periods.number as period',
                DB::raw('SUM(ledger_lines.debit) - SUM(ledger_lines.credit) as net'))
            ->get();
        $map = [];
        foreach ($rows as $row) {
            $map[self::key($row->account, $row->period)] = Money::cents((string) $row->net);
        }
        return $map;
    }

    private static function key($account, $period): string
    {
        return trim((string) $account) . ' / period ' . str_pad((string) $period, 3, '0', STR_PAD_LEFT);
    }

    private function balancesAgainstJournal(): void
    {
        $rows = $this->pb->table('journal_item')
            ->join('journal_main', 'journal_main.id', '=', 'journal_item.ref_id')
            ->whereIn('journal_main.journal_id', PhreeBooksImporter::POSTING_JOURNALS)
            ->groupBy('journal_item.gl_account', 'journal_main.period')
            ->select('journal_item.gl_account as account', 'journal_main.period as period',
                DB::raw('SUM(journal_item.debit_amount) - SUM(journal_item.credit_amount) as net'),
                // Lines of entries with amounts in fractions of a cent: rounding them, and the
                // fix that keeps such an entry balanced, may move a cent on any of its lines.
                DB::raw('SUM(CASE WHEN journal_item.ref_id IN (SELECT f.ref_id FROM journal_item f'
                    . ' WHERE ABS(f.debit_amount * 100 - ROUND(f.debit_amount * 100)) > 0.0001'
                    . ' OR ABS(f.credit_amount * 100 - ROUND(f.credit_amount * 100)) > 0.0001)'
                    . ' THEN 1 ELSE 0 END) as fractions'))
            ->get();
        $phreebooks = [];
        foreach ($rows as $row) {
            $cents = Money::cents((float) $row->net);
            $key = self::key($row->account, $row->period);
            if ((int) $row->fractions) {
                $this->centFractions[$key] = (int) $row->fractions;
            }
            if ($cents !== 0 && trim((string) $row->account) !== '') {
                $phreebooks[$key] = $cents;
            }
        }
        $this->journalBalances = $phreebooks;
        $tasca = array_filter($this->tascaBalances());
        $this->compareMaps('account balances per period, against the PhreeBooks journal', $phreebooks, $tasca, [self::class, 'money'],
            function ($key, $a, $b) {
                return $this->roundingExplains($key, $a, $b);
            });
    }

    private function balancesAgainstPeriodTotals(): void
    {
        $phreebooks = [];
        foreach ($this->pb->table('chart_of_accounts_history')->get() as $row) {
            $cents = Money::cents((float) $row->debit_amount - (float) $row->credit_amount);
            if ($cents !== 0) {
                $phreebooks[self::key($row->account_id, $row->period)] = $cents;
            }
        }
        $tasca = array_filter($this->tascaBalances());
        $this->compareMaps('account balances per period, against PhreeBooks\' period totals', $phreebooks, $tasca, [self::class, 'money'],
            function ($key, $a, $b) {
                $journal = $this->journalBalances[$key] ?? null;
                if (($journal ?? 0) !== ($a ?? 0)) {
                    if (($journal ?? 0) === ($b ?? 0) || $this->roundingExplains($key, $journal, $b)) {
                        return 'PhreeBooks\' period total disagrees with its own journal ('
                            . self::money($journal) . ')';
                    }
                    return null;
                }
                return $this->roundingExplains($key, $a, $b);
            });
    }

    /** A difference of at most a cent per line there from an entry with fractions of a cent. */
    private function roundingExplains(string $key, $phreebooks, $tasca): ?string
    {
        $lines = $this->centFractions[$key] ?? 0;
        if ($lines && abs(($phreebooks ?? 0) - ($tasca ?? 0)) <= $lines) {
            return "$lines line(s) from PhreeBooks entries with fractions of a cent, rounded on import";
        }
        return null;
    }

    public static function money($cents): string
    {
        return $cents === null ? 'none' : Money::format((int) $cents);
    }

    /** Unpaid invoices, bills and credits, and what is still owed on each. */
    private function openDocuments(): void
    {
        $paid = $this->pb->table('journal_item')
            ->join('journal_main', 'journal_main.id', '=', 'journal_item.ref_id')
            ->whereIn('journal_item.gl_type', ['pmt', 'chk'])
            ->where('journal_item.so_po_item_ref_id', '>', 0)
            ->groupBy('journal_item.so_po_item_ref_id')
            ->select('journal_item.so_po_item_ref_id as document',
                DB::raw('SUM(CASE WHEN journal_main.journal_id = 18 THEN journal_item.credit_amount - journal_item.debit_amount'
                    . ' ELSE journal_item.debit_amount - journal_item.credit_amount END) as amount'))
            ->pluck('amount', 'document')->all();
        $phreebooks = [];
        foreach ($this->pb->table('journal_main')->whereIn('journal_id', [6, 7, 12, 13])->where('closed', '0')->get() as $row) {
            $phreebooks['entry ' . $row->id] = Money::cents((float) $row->total_amount) - Money::cents((float) ($paid[$row->id] ?? 0));
        }
        $applied = DB::table('payment_applications')->groupBy('applied_document_id')
            ->select('applied_document_id', DB::raw('SUM(amount) as amount'))->pluck('amount', 'applied_document_id')->all();
        $tasca = [];
        foreach (DB::table('accounting_documents')->whereIn('type', ['bill', 'vendor_credit', 'invoice', 'customer_credit'])
                     ->where('closed', false)->get() as $row) {
            $tasca['entry ' . $row->id] = Money::cents((string) $row->total) - Money::cents((string) ($applied[$row->id] ?? 0));
        }
        $this->compareMaps('open invoices and bills (balance owed)', $phreebooks, $tasca, [self::class, 'money']);
    }

    private function stock(): void
    {
        $stores = DB::table('stores')->pluck('phreebooks_id', 'id')->all();
        $phreebooks = [];
        $add = function (array &$map, string $key, string $what, float $value) {
            $map[$key][$what] = ($map[$key][$what] ?? 0) + $value;
        };
        foreach ($this->pb->table('inventory_history')->groupBy('sku', 'store_id')
                     ->select('sku', 'store_id', DB::raw('SUM(remaining) as qty'), DB::raw('SUM(remaining * unit_cost) as value'))
                     ->get() as $row) {
            $key = $row->sku . ' @ store ' . (int) $row->store_id;
            $add($phreebooks, $key, 'qty', (float) $row->qty);
            $add($phreebooks, $key, 'value', (float) $row->value);
        }
        foreach ($this->pb->table('inventory_cogs_owed')->groupBy('sku', 'store_id')
                     ->select('sku', 'store_id', DB::raw('SUM(qty) as qty'))->get() as $row) {
            $add($phreebooks, $row->sku . ' @ store ' . (int) $row->store_id, 'qty', -(float) $row->qty);
        }
        $tasca = [];
        foreach (DB::table('inventory_layers')->join('inventory_items', 'inventory_items.id', '=', 'inventory_layers.inventory_item_id')
                     ->groupBy('inventory_items.sku', 'inventory_layers.store_id')
                     ->select('inventory_items.sku', 'inventory_layers.store_id', DB::raw('SUM(remaining) as qty'),
                         DB::raw('SUM(remaining * unit_cost) as value'))->get() as $row) {
            $key = $row->sku . ' @ store ' . $stores[$row->store_id];
            $add($tasca, $key, 'qty', (float) $row->qty);
            $add($tasca, $key, 'value', (float) $row->value);
        }
        foreach (DB::table('inventory_shortfalls')->join('inventory_items', 'inventory_items.id', '=', 'inventory_shortfalls.inventory_item_id')
                     ->groupBy('inventory_items.sku', 'inventory_shortfalls.store_id')
                     ->select('inventory_items.sku', 'inventory_shortfalls.store_id', DB::raw('SUM(quantity) as qty'))->get() as $row) {
            $add($tasca, $row->sku . ' @ store ' . $stores[$row->store_id], 'qty', -(float) $row->qty);
        }
        $flatten = function (array $map) {
            $out = [];
            foreach ($map as $key => $sums) {
                $qty = round($sums['qty'] ?? 0, 4);
                $value = Money::cents((float) ($sums['value'] ?? 0));
                if ($qty != 0 || $value !== 0) {
                    $out[$key] = self::stockText($qty, $value);
                }
            }
            return $out;
        };
        $this->compareMaps('stock per item and store (quantity, value)', $flatten($phreebooks), $flatten($tasca), null,
            function ($key, $a, $b) {
                [$qtyA, $valueA] = explode(' for ', (string) $a) + [1 => '0'];
                [$qtyB, $valueB] = explode(' for ', (string) $b) + [1 => '0'];
                if ($a !== null && $b !== null && $qtyA === $qtyB && abs(Money::cents($valueA) - Money::cents($valueB)) <= 1) {
                    return 'a cent apart: unit costs are kept to 6 decimals';
                }
                return null;
            });

        // PhreeBooks' own quantity on hand, per item, against the layers less shortfalls.
        $onHand = [];
        foreach ($this->pb->table('inventory')->where('quantity_on_hand', '<>', 0)->get(['sku', 'quantity_on_hand']) as $row) {
            $onHand[$row->sku] = round((float) $row->quantity_on_hand, 4);
        }
        $fromLayers = [];
        foreach ($flatten($tasca) as $key => $text) {
            $sku = substr($key, 0, strrpos($key, ' @ store '));
            $fromLayers[$sku] = round(($fromLayers[$sku] ?? 0) + (float) explode(' ', $text)[0], 4);
        }
        $this->compareMaps('quantity on hand per item (PhreeBooks item record, Tasca layers)', $onHand, array_filter($fromLayers));
    }

    private static function stockText(float $qty, int $valueCents): string
    {
        return rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.') . ' for ' . Money::format($valueCents);
    }

    /**
     * Per bank reconciliation: the statement balance, and the lines it cleared on that
     * account (net, cleared in that period or before).
     */
    private function reconciliations(): void
    {
        $phreebooks = [];
        foreach ($this->pb->table('reconciliation')->get() as $row) {
            $cleared = $this->pb->table('journal_item')
                ->where('gl_account', $row->gl_account)->where('reconciled', '>', 0)->where('reconciled', '<=', $row->period)
                ->sum(DB::raw('debit_amount - credit_amount'));
            $phreebooks[self::key($row->gl_account, $row->period)] = Money::format(Money::cents((float) $row->statement_balance))
                . ', cleared ' . Money::format(Money::cents((float) $cleared));
        }
        $tasca = [];
        foreach (DB::table('bank_reconciliations')
                     ->join('ledger_accounts', 'ledger_accounts.id', '=', 'bank_reconciliations.ledger_account_id')
                     ->join('accounting_periods', 'accounting_periods.id', '=', 'bank_reconciliations.accounting_period_id')
                     ->select('bank_reconciliations.*', 'ledger_accounts.number as account', 'accounting_periods.number as period')
                     ->get() as $row) {
            $cleared = DB::table('ledger_lines')
                ->join('accounting_periods', 'accounting_periods.id', '=', 'ledger_lines.reconciled_period_id')
                ->where('ledger_lines.ledger_account_id', $row->ledger_account_id)
                ->where('accounting_periods.number', '<=', $row->period)
                ->sum(DB::raw('ledger_lines.debit - ledger_lines.credit'));
            $tasca[self::key($row->account, $row->period)] = Money::format(Money::cents((string) $row->statement_balance))
                . ', cleared ' . Money::format(Money::cents((string) $cleared));
        }
        $this->compareMaps('bank reconciliations (statement balance, cleared)', $phreebooks, $tasca);
    }
}
