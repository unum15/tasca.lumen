<?php

namespace App\Accounting;

use Illuminate\Support\Facades\DB;

/**
 * The only writer of ledger lines (apart from the PhreeBooks import, which copies history
 * as it is). Posting replaces all of a document's ledger lines, in one transaction:
 * the entry must balance, have an account on every amount, and neither the new date's
 * period nor the period of lines already posted may be locked.
 */
class PostingService
{
    /**
     * @param array $lines each ['ledger_account_id' => id, 'debit' => amount, 'credit' => amount,
     *                     optional 'description', 'accounting_document_line_id']
     * @return \Illuminate\Support\Collection the ledger lines written
     */
    public function post(AccountingDocument $document, array $lines)
    {
        if (!$document->posts()) {
            throw new PostingException("A {$document->type} doesn't post to the ledger.");
        }
        if (!$document->exists) {
            throw new PostingException('Save the document before posting it.');
        }

        return DB::transaction(function () use ($document, $lines) {
            $period = $this->openPeriodFor($document->document_date);
            $this->assertExistingLinesUnlocked($document);
            $rows = $this->checkedRows($document, $period, $lines);

            $document->ledgerLines()->delete();
            foreach ($rows as $row) {
                LedgerLine::create($row);
            }
            if ($document->accounting_period_id !== $period->id) {
                $document->accounting_period_id = $period->id;
                $document->save();
            }
            return $document->ledgerLines()->orderBy('id')->get();
        });
    }

    /** Remove a document's ledger lines, e.g. before deleting or voiding it. */
    public function unpost(AccountingDocument $document): void
    {
        DB::transaction(function () use ($document) {
            $this->assertExistingLinesUnlocked($document);
            $document->ledgerLines()->delete();
        });
    }

    private function openPeriodFor($date): AccountingPeriod
    {
        if (empty($date)) {
            throw new PostingException('The document has no date.');
        }
        $period = AccountingPeriod::forDate($date);
        if (!$period) {
            throw new PostingException('There is no accounting period for ' . substr((string) $date, 0, 10) . '.');
        }
        if ($period->isLocked()) {
            throw new PostingException("Period {$period->number} ({$period->start_date->format('Y-m-d')}) is locked.");
        }
        return $period;
    }

    private function assertExistingLinesUnlocked(AccountingDocument $document): void
    {
        $locked = AccountingPeriod::whereNotNull('locked_at')
            ->whereIn('id', $document->ledgerLines()->select('accounting_period_id'))
            ->orderBy('number')
            ->first();
        if ($locked) {
            throw new PostingException("The document is already posted in period {$locked->number}, which is locked.");
        }
    }

    private function checkedRows(AccountingDocument $document, AccountingPeriod $period, array $lines): array
    {
        $rows = [];
        $debits = 0;
        $credits = 0;
        $accountIds = [];
        foreach ($lines as $i => $line) {
            $debit = Money::cents($line['debit'] ?? 0);
            $credit = Money::cents($line['credit'] ?? 0);
            if ($debit < 0 || $credit < 0) {
                throw new PostingException('Line ' . ($i + 1) . ' has a negative amount.');
            }
            if ($debit && $credit) {
                throw new PostingException('Line ' . ($i + 1) . ' has both a debit and a credit.');
            }
            if (!$debit && !$credit) {
                continue;
            }
            if (empty($line['ledger_account_id'])) {
                throw new PostingException('Line ' . ($i + 1) . ' has an amount but no account.');
            }
            $accountIds[] = $line['ledger_account_id'];
            $debits += $debit;
            $credits += $credit;
            $rows[] = [
                'accounting_document_id' => $document->id,
                'accounting_document_line_id' => $line['accounting_document_line_id'] ?? null,
                'ledger_account_id' => $line['ledger_account_id'],
                'accounting_period_id' => $period->id,
                'entry_date' => substr((string) $document->document_date, 0, 10),
                'debit' => Money::format($debit),
                'credit' => Money::format($credit),
                'description' => $line['description'] ?? null,
            ];
        }
        if (!$rows) {
            throw new PostingException('The entry has no amounts.');
        }
        if ($debits !== $credits) {
            throw new PostingException('The entry does not balance: debits ' . Money::format($debits)
                . ', credits ' . Money::format($credits) . '.');
        }
        $accounts = LedgerAccount::whereIn('id', array_unique($accountIds))->get()->keyBy('id');
        foreach (array_unique($accountIds) as $id) {
            if (!isset($accounts[$id])) {
                throw new PostingException("Account {$id} does not exist.");
            }
            if ($accounts[$id]->heading_only) {
                throw new PostingException("Account {$accounts[$id]->number} is a heading; post to one of its accounts.");
            }
        }
        return $rows;
    }
}
