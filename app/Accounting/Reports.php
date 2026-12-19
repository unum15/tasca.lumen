<?php

namespace App\Accounting;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Read-only reports from the ledger (PHREEBOOKS_PLAN.md, step 2). Balances are summed
 * from ledger lines; nothing is stored per period.
 *
 * Income, cost of sales, expense and "equity - gets closed" accounts start each fiscal
 * year at zero: what they added up to in earlier years is shown in retained earnings,
 * the way PhreeBooks does it (it posts no closing entries either).
 *
 * Amounts are returned as strings with 2 decimals. A balance is debits minus credits;
 * reports that show a "natural" sign say so.
 */
class Reports
{
    const ASSETS = ['cash', 'receivables', 'inventory', 'other_current_assets', 'fixed_assets',
        'accumulated_depreciation', 'other_assets'];
    const LIABILITIES = ['payables', 'other_current_liabilities', 'long_term_liabilities'];
    const EQUITY = ['equity', 'equity_closing', 'retained_earnings'];
    /** Accounts that start each fiscal year at zero. */
    const CLOSING = ['income', 'cost_of_sales', 'expenses', 'equity_closing'];
    const INCOME_STATEMENT = ['income', 'cost_of_sales', 'expenses'];

    const INVOICE_TYPES = ['invoice', 'customer_credit'];
    const BILL_TYPES = ['bill', 'vendor_credit'];

    /** The first day of the fiscal year a date is in. */
    public static function fiscalYearStart(string $date): string
    {
        $period = AccountingPeriod::forDate($date);
        if (!$period) {
            throw new InvalidArgumentException("There is no accounting period for $date.");
        }
        return AccountingPeriod::where('fiscal_year', $period->fiscal_year)->min('start_date');
    }

    /** Debits minus credits per account id, in cents, for lines dated in [from, to]. */
    private static function sums(?string $from, string $to, ?array $types = null): array
    {
        $query = DB::table('ledger_lines')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.ledger_account_id')
            ->where('ledger_lines.entry_date', '<=', $to)
            ->groupBy('ledger_lines.ledger_account_id')
            ->select('ledger_lines.ledger_account_id', DB::raw('SUM(ledger_lines.debit) - SUM(ledger_lines.credit) AS net'));
        if ($from !== null) {
            $query->where('ledger_lines.entry_date', '>=', $from);
        }
        if ($types !== null) {
            $query->whereIn('ledger_accounts.type', $types);
        }
        $sums = [];
        foreach ($query->get() as $row) {
            $sums[$row->ledger_account_id] = Money::cents((string) $row->net);
        }
        return $sums;
    }

    /**
     * Balance of every account on a date: balance sheet accounts since the beginning,
     * closing accounts since the start of the fiscal year, and retained earnings plus
     * everything the closing accounts added up to in earlier years.
     *
     * @return array account id => cents
     */
    public static function balances(string $asOf): array
    {
        $yearStart = self::fiscalYearStart($asOf);
        $before = date('Y-m-d', strtotime("$yearStart -1 day"));
        $closing = LedgerAccount::whereIn('type', self::CLOSING)->pluck('id')->all();

        $balances = self::sums(null, $asOf);
        foreach ($closing as $id) {
            unset($balances[$id]);
        }
        foreach (self::sums($yearStart, $asOf, self::CLOSING) as $id => $cents) {
            $balances[$id] = $cents;
        }
        $earlier = array_sum(self::sums(null, $before, self::CLOSING));
        if ($earlier !== 0) {
            $retained = self::retainedEarningsAccount();
            $balances[$retained->id] = ($balances[$retained->id] ?? 0) + $earlier;
        }
        return $balances;
    }

    public static function retainedEarningsAccount(): LedgerAccount
    {
        $account = LedgerAccount::where('type', 'retained_earnings')->orderBy('number')->first();
        if (!$account) {
            throw new InvalidArgumentException('There is no retained earnings account.');
        }
        return $account;
    }

    /** Every account with its balance on a date, debits and credits side by side. */
    public static function trialBalance(string $asOf): array
    {
        $balances = self::balances($asOf);
        $accounts = [];
        $debits = 0;
        $credits = 0;
        foreach (LedgerAccount::orderBy('number')->get() as $account) {
            $cents = $balances[$account->id] ?? 0;
            $debits += max($cents, 0);
            $credits += max(-$cents, 0);
            $accounts[] = [
                'id' => $account->id,
                'number' => $account->number,
                'name' => $account->name,
                'type' => $account->type,
                'heading_only' => $account->heading_only,
                'inactive' => $account->inactive,
                'parent_id' => $account->parent_id,
                'debit' => Money::format(max($cents, 0)),
                'credit' => Money::format(max(-$cents, 0)),
            ];
        }
        return [
            'as_of' => $asOf,
            'fiscal_year_start' => self::fiscalYearStart($asOf),
            'accounts' => $accounts,
            'total_debit' => Money::format($debits),
            'total_credit' => Money::format($credits),
        ];
    }

    /** Income and costs between two dates, shown with their natural sign (income positive). */
    public static function incomeStatement(string $from, string $to): array
    {
        if ($from > $to) {
            throw new InvalidArgumentException('The start date is after the end date.');
        }
        $sums = self::sums($from, $to, self::INCOME_STATEMENT);
        $sections = [];
        $totals = [];
        foreach (self::INCOME_STATEMENT as $type) {
            $sign = $type === 'income' ? -1 : 1;
            [$sections[$type], $totals[$type]] = self::section($type, $sums, $sign);
        }
        $gross = $totals['income'] - $totals['cost_of_sales'];
        return [
            'from' => $from,
            'to' => $to,
            'sections' => $sections,
            'total_income' => Money::format($totals['income']),
            'total_cost_of_sales' => Money::format($totals['cost_of_sales']),
            'gross_profit' => Money::format($gross),
            'total_expenses' => Money::format($totals['expenses']),
            'net_income' => Money::format($gross - $totals['expenses']),
        ];
    }

    /** @return array [accounts with a balance, total in cents] */
    private static function section(string $type, array $balances, int $sign, array $extra = []): array
    {
        $rows = [];
        $total = 0;
        foreach (LedgerAccount::where('type', $type)->orderBy('number')->get() as $account) {
            $cents = $sign * ($balances[$account->id] ?? 0);
            if ($cents === 0) {
                continue;
            }
            $total += $cents;
            $rows[] = ['id' => $account->id, 'number' => $account->number, 'name' => $account->name,
                'amount' => Money::format($cents)];
        }
        foreach ($extra as $row) {
            $total += $row['cents'];
            unset($row['cents']);
            $rows[] = $row;
        }
        return [$rows, $total];
    }

    /**
     * Assets, liabilities and equity on a date, with their natural sign. The current
     * year's profit so far is a line of its own under equity.
     */
    public static function balanceSheet(string $asOf): array
    {
        $balances = self::balances($asOf);
        $yearStart = self::fiscalYearStart($asOf);
        $profit = -array_sum(self::sums($yearStart, $asOf, self::CLOSING));

        $groups = [];
        $totals = ['assets' => 0, 'liabilities' => 0, 'equity' => 0];
        foreach (['assets' => self::ASSETS, 'liabilities' => self::LIABILITIES, 'equity' => self::EQUITY] as $group => $types) {
            $sign = $group === 'assets' ? 1 : -1;
            foreach ($types as $type) {
                $extra = [];
                if ($type === 'retained_earnings') {
                    $extra[] = ['id' => null, 'number' => null, 'name' => 'Net income this year', 'amount' => Money::format($profit), 'cents' => $profit];
                }
                [$rows, $total] = self::section($type, $balances, $sign, $extra);
                if ($rows) {
                    $groups[$group][] = ['type' => $type, 'accounts' => $rows, 'total' => Money::format($total)];
                }
                $totals[$group] += $total;
            }
        }
        return [
            'as_of' => $asOf,
            'assets' => $groups['assets'] ?? [],
            'liabilities' => $groups['liabilities'] ?? [],
            'equity' => $groups['equity'] ?? [],
            'total_assets' => Money::format($totals['assets']),
            'total_liabilities' => Money::format($totals['liabilities']),
            'total_equity' => Money::format($totals['equity']),
            'total_liabilities_and_equity' => Money::format($totals['liabilities'] + $totals['equity']),
        ];
    }

    /**
     * One account's lines between two dates, with the balance before them and after each.
     * For accounts that start each year at zero, the opening balance counts from the
     * start of the fiscal year `from` is in.
     */
    public static function register(LedgerAccount $account, string $from, string $to): array
    {
        if ($from > $to) {
            throw new InvalidArgumentException('The start date is after the end date.');
        }
        $openingFrom = in_array($account->type, self::CLOSING, true) ? self::fiscalYearStart($from) : null;
        $query = DB::table('ledger_lines')->where('ledger_account_id', $account->id)->where('entry_date', '<', $from);
        if ($openingFrom !== null) {
            $query->where('entry_date', '>=', $openingFrom);
        }
        $balance = Money::cents((string) ($query->sum(DB::raw('debit - credit')) ?: '0'));
        $opening = $balance;

        $lines = DB::table('ledger_lines')
            ->join('accounting_documents', 'accounting_documents.id', '=', 'ledger_lines.accounting_document_id')
            ->leftJoin('clients', 'clients.id', '=', 'accounting_documents.client_id')
            ->leftJoin('vendors', 'vendors.id', '=', 'accounting_documents.vendor_id')
            ->leftJoin('accounting_periods', 'accounting_periods.id', '=', 'ledger_lines.reconciled_period_id')
            ->where('ledger_lines.ledger_account_id', $account->id)
            ->whereBetween('ledger_lines.entry_date', [$from, $to])
            ->orderBy('ledger_lines.entry_date')->orderBy('ledger_lines.accounting_document_id')->orderBy('ledger_lines.id')
            ->select('ledger_lines.id', 'ledger_lines.entry_date', 'ledger_lines.debit', 'ledger_lines.credit',
                'ledger_lines.description', 'accounting_documents.id as document_id', 'accounting_documents.type as document_type',
                'accounting_documents.number as document_number', 'accounting_documents.description as document_description',
                'accounting_documents.client_id', 'accounting_documents.vendor_id',
                DB::raw('COALESCE(clients.name, vendors.name, accounting_documents.bill_name) AS name'),
                'accounting_periods.end_date as reconciled_on')
            ->get();
        $rows = [];
        foreach ($lines as $line) {
            $balance += Money::cents((string) $line->debit) - Money::cents((string) $line->credit);
            $rows[] = [
                'id' => $line->id,
                'entry_date' => substr($line->entry_date, 0, 10),
                'document_id' => $line->document_id,
                'document_type' => $line->document_type,
                'document_number' => $line->document_number,
                'name' => $line->name,
                'client_id' => $line->client_id,
                'vendor_id' => $line->vendor_id,
                'description' => $line->description ?? $line->document_description,
                'debit' => Money::format(Money::cents((string) $line->debit)),
                'credit' => Money::format(Money::cents((string) $line->credit)),
                'balance' => Money::format($balance),
                'reconciled_on' => $line->reconciled_on ? substr($line->reconciled_on, 0, 10) : null,
            ];
        }
        return [
            'account' => ['id' => $account->id, 'number' => $account->number, 'name' => $account->name, 'type' => $account->type],
            'from' => $from,
            'to' => $to,
            'opening_balance' => Money::format($opening),
            'closing_balance' => Money::format($balance),
            'lines' => $rows,
        ];
    }

    /**
     * What is still owed on invoices and credits (or bills and vendor credits) on a date.
     * A document closed by then owes nothing. Before that it owes its total less the
     * payments dated by then; one closed without any payment was paid when entered (a
     * cash or card purchase). Only documents posted to a receivables or payables
     * account count. Credits count against the balance.
     *
     * @return array of documents: id, type, number, document_date, due_date, total,
     *               client_id, vendor_id, phreebooks_contact_id, name, balance (cents)
     */
    public static function openDocuments(string $side, string $asOf, array $where = []): array
    {
        [$types, $accountType] = $side === 'receivables'
            ? [self::INVOICE_TYPES, 'receivables'] : [self::BILL_TYPES, 'payables'];
        $paid = DB::table('payment_applications')
            ->join('accounting_documents as payments', 'payments.id', '=', 'payment_applications.payment_document_id')
            ->where('payments.document_date', '<=', $asOf)
            ->groupBy('payment_applications.applied_document_id')
            ->select('payment_applications.applied_document_id', DB::raw('SUM(payment_applications.amount) AS amount'));
        $anyPayment = DB::table('payment_applications')->select('applied_document_id')->distinct();

        $query = DB::table('accounting_documents as d')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'd.ledger_account_id')
            ->leftJoinSub($paid, 'paid', 'paid.applied_document_id', '=', 'd.id')
            ->leftJoinSub($anyPayment, 'any_payment', 'any_payment.applied_document_id', '=', 'd.id')
            ->leftJoin('clients', 'clients.id', '=', 'd.client_id')
            ->leftJoin('vendors', 'vendors.id', '=', 'd.vendor_id')
            ->whereIn('d.type', $types)
            ->where('ledger_accounts.type', $accountType)
            ->where('d.document_date', '<=', $asOf)
            ->where(function ($q) use ($asOf) {
                $q->where('d.closed', false)
                    ->orWhere(function ($q) use ($asOf) {
                        $q->whereNotNull('d.closed_date')->where('d.closed_date', '>', $asOf)->whereNotNull('any_payment.applied_document_id');
                    });
            })
            ->select('d.id', 'd.type', 'd.number', 'd.document_date', 'd.due_date', 'd.total', 'd.client_id', 'd.vendor_id',
                'd.phreebooks_contact_id', DB::raw('COALESCE(clients.name, vendors.name, d.bill_name) AS name'),
                DB::raw('COALESCE(paid.amount, 0) AS paid'))
            ->orderBy('d.document_date')->orderBy('d.id');
        foreach ($where as $column => $value) {
            $query->where("d.$column", $value);
        }
        $documents = [];
        foreach ($query->get() as $row) {
            // Payments take a credit's amount off with a negative application.
            $balance = in_array($row->type, ['customer_credit', 'vendor_credit'], true)
                ? -(Money::cents((string) $row->total) + Money::cents((string) $row->paid))
                : Money::cents((string) $row->total) - Money::cents((string) $row->paid);
            if ($balance === 0) {
                continue;
            }
            $row->document_date = substr($row->document_date, 0, 10);
            $row->due_date = $row->due_date ? substr($row->due_date, 0, 10) : null;
            $row->balance = $balance;
            $documents[] = (array) $row;
        }
        return $documents;
    }

    /** Open documents by customer or vendor, in buckets by age (days since the document date). */
    public static function aging(string $side, string $asOf): array
    {
        if (!in_array($side, ['receivables', 'payables'], true)) {
            throw new InvalidArgumentException('Aging is for receivables or payables.');
        }
        $buckets = ['current' => 30, 'days_31_60' => 60, 'days_61_90' => 90, 'over_90' => PHP_INT_MAX];
        $asOfTime = strtotime($asOf);
        $parties = [];
        $totals = array_fill_keys(array_keys($buckets), 0) + ['total' => 0];
        foreach (self::openDocuments($side, $asOf) as $doc) {
            $key = $doc['client_id'] ? 'client ' . $doc['client_id']
                : ($doc['vendor_id'] ? 'vendor ' . $doc['vendor_id'] : 'contact ' . $doc['phreebooks_contact_id']);
            $days = (int) floor(($asOfTime - strtotime($doc['document_date'])) / 86400);
            foreach ($buckets as $bucket => $limit) {
                if ($days <= $limit) {
                    break;
                }
            }
            if (!isset($parties[$key])) {
                $parties[$key] = ['name' => $doc['name'], 'client_id' => $doc['client_id'], 'vendor_id' => $doc['vendor_id'],
                    'phreebooks_contact_id' => $doc['phreebooks_contact_id'], 'documents' => []]
                    + array_fill_keys(array_keys($buckets), 0) + ['total' => 0];
            }
            $parties[$key][$bucket] += $doc['balance'];
            $parties[$key]['total'] += $doc['balance'];
            $totals[$bucket] += $doc['balance'];
            $totals['total'] += $doc['balance'];
            $doc['days'] = $days;
            $doc['balance'] = Money::format($doc['balance']);
            $doc['total'] = Money::format(Money::cents((string) $doc['total']));
            unset($doc['paid']);
            $parties[$key]['documents'][] = $doc;
        }
        $money = function (array $row) use ($buckets) {
            foreach (array_merge(array_keys($buckets), ['total']) as $field) {
                $row[$field] = Money::format($row[$field]);
            }
            return $row;
        };
        $rows = array_map($money, array_values($parties));
        usort($rows, function ($a, $b) {
            return strcasecmp((string) $a['name'], (string) $b['name']);
        });
        return ['side' => $side, 'as_of' => $asOf, 'parties' => $rows, 'totals' => $money($totals)];
    }

    /** A client's balance and documents (newest first). */
    public static function clientHistory(int $clientId, string $asOf): array
    {
        $open = self::openDocuments('receivables', $asOf, ['client_id' => $clientId]);
        $balances = [];
        foreach ($open as $doc) {
            $balances[$doc['id']] = $doc['balance'];
        }
        $documents = DB::table('accounting_documents')->where('client_id', $clientId)
            ->whereIn('type', ['quote', 'sales_order', 'invoice', 'customer_credit', 'receipt', 'payment'])
            ->orderByDesc('document_date')->orderByDesc('id')
            ->get(['id', 'type', 'number', 'reference', 'document_date', 'due_date', 'total', 'closed', 'description']);
        $rows = [];
        foreach ($documents as $doc) {
            $rows[] = [
                'id' => $doc->id,
                'type' => $doc->type,
                'number' => $doc->number,
                'reference' => $doc->reference,
                'document_date' => substr($doc->document_date, 0, 10),
                'due_date' => $doc->due_date ? substr($doc->due_date, 0, 10) : null,
                'total' => Money::format(Money::cents((string) $doc->total)),
                'balance' => isset($balances[$doc->id]) ? Money::format($balances[$doc->id]) : null,
                'closed' => (bool) $doc->closed,
                'description' => $doc->description,
            ];
        }
        return ['client_id' => $clientId, 'as_of' => $asOf, 'balance' => Money::format(array_sum($balances)), 'documents' => $rows];
    }

    /** A document with its lines, ledger lines and payments. */
    public static function document(AccountingDocument $document): array
    {
        $document->load(['lines.account', 'lines.item', 'ledgerLines.account', 'client', 'vendor', 'store', 'period']);
        $data = $document->toArray();
        $data['client'] = $document->client ? ['id' => $document->client->id, 'name' => $document->client->name] : null;
        $data['paid_by'] = DB::table('payment_applications')
            ->join('accounting_documents', 'accounting_documents.id', '=', 'payment_applications.payment_document_id')
            ->where('payment_applications.applied_document_id', $document->id)
            ->orderBy('accounting_documents.document_date')
            ->get(['accounting_documents.id', 'accounting_documents.type', 'accounting_documents.number',
                'accounting_documents.document_date', 'payment_applications.amount', 'payment_applications.discount'])
            ->map(function ($row) {
                $row->document_date = substr($row->document_date, 0, 10);
                return $row;
            });
        $data['pays'] = DB::table('payment_applications')
            ->join('accounting_documents', 'accounting_documents.id', '=', 'payment_applications.applied_document_id')
            ->where('payment_applications.payment_document_id', $document->id)
            ->orderBy('accounting_documents.document_date')
            ->get(['accounting_documents.id', 'accounting_documents.type', 'accounting_documents.number',
                'accounting_documents.document_date', 'accounting_documents.total', 'payment_applications.amount',
                'payment_applications.discount'])
            ->map(function ($row) {
                $row->document_date = substr($row->document_date, 0, 10);
                return $row;
            });
        $side = in_array($document->type, self::INVOICE_TYPES, true) ? 'receivables'
            : (in_array($document->type, self::BILL_TYPES, true) ? 'payables' : null);
        $data['balance'] = null;
        if ($side !== null) {
            // What is still owed after every payment entered, whatever its date.
            $open = self::openDocuments($side, '9999-12-31', ['id' => $document->id]);
            $data['balance'] = Money::format($open ? $open[0]['balance'] : 0);
        }
        if ($document->source_document_id) {
            $source = AccountingDocument::find($document->source_document_id);
            $data['source_document'] = $source ? ['id' => $source->id, 'type' => $source->type, 'number' => $source->number] : null;
        }
        return $data;
    }
}
