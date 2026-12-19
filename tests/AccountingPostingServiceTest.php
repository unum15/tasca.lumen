<?php

use App\Accounting\AccountingDocument;
use App\Accounting\AccountingPeriod;
use App\Accounting\LedgerAccount;
use App\Accounting\PostingException;
use App\Accounting\PostingService;

// The tables may hold imported books, so everything here lives in its own accounts and
// in periods far in the future.
class AccountingPostingServiceTest extends TestCase
{
    private $cash;
    private $sales;
    private $heading;
    private $january;
    private $february;
    private $service;

    public function setUp(): void
    {
        parent::setUp();
        $this->heading = $this->account('expenses', true);
        $this->cash = $this->account('cash');
        $this->sales = $this->account('income');
        $number = (int) AccountingPeriod::max('number') + 1;
        $this->january = AccountingPeriod::create(['number' => $number, 'fiscal_year' => 2199,
            'start_date' => '2199-01-01', 'end_date' => '2199-01-31']);
        $this->february = AccountingPeriod::create(['number' => $number + 1, 'fiscal_year' => 2199,
            'start_date' => '2199-02-01', 'end_date' => '2199-02-28']);
        $this->service = new PostingService();
    }

    private function account(string $type, bool $heading = false)
    {
        return LedgerAccount::create(['number' => 'T' . random_int(10000000, 99999999), 'name' => "Test $type",
            'type' => $type, 'heading_only' => $heading]);
    }

    private function invoice(string $date = '2199-01-15')
    {
        return AccountingDocument::create(['type' => 'journal_entry', 'document_date' => $date]);
    }

    private function lines($amount = '100.00', $creditAmount = null)
    {
        return [
            ['ledger_account_id' => $this->cash->id, 'debit' => $amount, 'description' => 'cash in'],
            ['ledger_account_id' => $this->sales->id, 'credit' => $creditAmount ?? $amount],
        ];
    }

    private function assertRefused(callable $post, string $message)
    {
        try {
            $post();
            $this->fail('Posting was not refused');
        } catch (PostingException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testPostsABalancedEntryInTheDatesPeriod()
    {
        $document = $this->invoice();
        $lines = $this->service->post($document, $this->lines('100.10'));

        $this->assertCount(2, $lines);
        $this->assertSame($this->january->id, $document->fresh()->accounting_period_id);
        $this->seeInDatabase('ledger_lines', ['accounting_document_id' => $document->id, 'ledger_account_id' => $this->cash->id,
            'debit' => '100.10', 'credit' => '0.00', 'accounting_period_id' => $this->january->id, 'entry_date' => '2199-01-15',
            'description' => 'cash in']);
        $this->seeInDatabase('ledger_lines', ['accounting_document_id' => $document->id, 'ledger_account_id' => $this->sales->id,
            'debit' => '0.00', 'credit' => '100.10']);
    }

    public function testPostingAgainReplacesTheLines()
    {
        $document = $this->invoice();
        $this->service->post($document, $this->lines('100.00'));
        $document->document_date = '2199-02-03';
        $document->save();
        $this->service->post($document, $this->lines('80.00'));

        $this->assertSame(2, $document->ledgerLines()->count());
        $this->assertSame($this->february->id, $document->fresh()->accounting_period_id);
        $this->seeInDatabase('ledger_lines', ['accounting_document_id' => $document->id, 'debit' => '80.00',
            'accounting_period_id' => $this->february->id]);
        $this->notSeeInDatabase('ledger_lines', ['accounting_document_id' => $document->id, 'debit' => '100.00']);
    }

    public function testRefusesAnUnbalancedEntryAndKeepsTheOldLines()
    {
        $document = $this->invoice();
        $this->service->post($document, $this->lines('100.00'));
        $this->assertRefused(function () use ($document) {
            $this->service->post($document, $this->lines('100.00', '99.99'));
        }, 'does not balance: debits 100.00, credits 99.99');
        $this->seeInDatabase('ledger_lines', ['accounting_document_id' => $document->id, 'debit' => '100.00']);
    }

    public function testComparesInCentsNotFloats()
    {
        $document = $this->invoice();
        $this->service->post($document, [
            ['ledger_account_id' => $this->cash->id, 'debit' => '0.10'],
            ['ledger_account_id' => $this->cash->id, 'debit' => '0.20'],
            ['ledger_account_id' => $this->sales->id, 'credit' => '0.30'],
        ]);
        $this->assertSame(3, $document->ledgerLines()->count());
    }

    public function testRefusesALockedPeriod()
    {
        $this->january->update(['locked_at' => now()]);
        $document = $this->invoice();
        $this->assertRefused(function () use ($document) {
            $this->service->post($document, $this->lines());
        }, "Period {$this->january->number} (2199-01-01) is locked");
        $this->assertSame(0, $document->ledgerLines()->count());
    }

    public function testRefusesMovingAnEntryOutOfALockedPeriod()
    {
        $document = $this->invoice();
        $this->service->post($document, $this->lines());
        $this->january->update(['locked_at' => now()]);
        $document->document_date = '2199-02-03';
        $document->save();
        $this->assertRefused(function () use ($document) {
            $this->service->post($document, $this->lines());
        }, 'already posted in period');
        $this->assertRefused(function () use ($document) {
            $this->service->unpost($document);
        }, 'already posted in period');
        $this->assertSame(2, $document->ledgerLines()->count());
    }

    public function testRefusesADateWithoutAPeriod()
    {
        $this->assertRefused(function () {
            $this->service->post($this->invoice('2199-03-01'), $this->lines());
        }, 'no accounting period for 2199-03-01');
    }

    public function testRefusesBadLines()
    {
        $document = $this->invoice();
        $cases = [
            'has a negative amount' => [['ledger_account_id' => $this->cash->id, 'debit' => '-5'], ['ledger_account_id' => $this->sales->id, 'debit' => '5']],
            'has both a debit and a credit' => [['ledger_account_id' => $this->cash->id, 'debit' => '5', 'credit' => '5']],
            'has an amount but no account' => [['debit' => '5'], ['ledger_account_id' => $this->sales->id, 'credit' => '5']],
            'has no amounts' => [['ledger_account_id' => $this->cash->id, 'debit' => '0']],
            'is a heading' => [['ledger_account_id' => $this->heading->id, 'debit' => '5'], ['ledger_account_id' => $this->sales->id, 'credit' => '5']],
        ];
        foreach ($cases as $message => $lines) {
            $this->assertRefused(function () use ($document, $lines) {
                $this->service->post($document, $lines);
            }, $message);
        }
    }

    public function testDocumentsThatDontPost()
    {
        $quote = AccountingDocument::create(['type' => 'quote', 'document_date' => '2199-01-15']);
        $this->assertRefused(function () use ($quote) {
            $this->service->post($quote, $this->lines());
        }, "A quote doesn't post");
    }

    public function testUnpost()
    {
        $document = $this->invoice();
        $this->service->post($document, $this->lines());
        $this->service->unpost($document);
        $this->assertSame(0, $document->ledgerLines()->count());
    }
}
