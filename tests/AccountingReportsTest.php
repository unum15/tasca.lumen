<?php

use App\Accounting\AccountingDocument;
use App\Accounting\AccountingPeriod;
use App\Accounting\LedgerAccount;
use App\Accounting\Money;
use App\Accounting\PostingService;
use App\Accounting\Reports;
use App\Client;
use App\Contact;
use App\Permission;
use App\Role;
use Illuminate\Support\Facades\DB;

// The reports and the API behind them. The tables may hold imported books, so this works
// in fiscal years 2198 and 2199 with accounts of its own, and compares balances with a
// baseline taken before posting.
//
// 2198-06-01 invoice 100.00 (sales); 2198-07-01 rent 30.00 paid from cash;
// 2199-01-10 invoice 50.00; 2199-02-01 receipt of 80.00 against the first invoice.
class AccountingReportsTest extends TestCase
{
    private $cash;
    private $receivables;
    private $sales;
    private $rent;
    private $client;
    private $first;
    private $second;
    private $receipt;
    private $baseline;

    public function setUp(): void
    {
        parent::setUp();
        $number = (int) AccountingPeriod::max('number');
        foreach ([2198, 2199] as $year) {
            foreach (['01' => '01-31', '02' => '02-28', '03' => '06-30', '04' => '12-31'] as $q => $end) {
                $start = ['01' => '01-01', '02' => '02-01', '03' => '03-01', '04' => '07-01'][$q];
                AccountingPeriod::create(['number' => ++$number, 'fiscal_year' => $year,
                    'start_date' => "$year-$start", 'end_date' => "$year-$end"]);
            }
        }
        $this->cash = $this->account('cash');
        $this->receivables = $this->account('receivables');
        $this->sales = $this->account('income');
        $this->rent = $this->account('expenses');
        if (!LedgerAccount::where('type', 'retained_earnings')->exists()) {
            $this->account('retained_earnings');
        }
        $this->client = Client::factory()->create(['name' => 'Ledger Test Client']);
        $this->baseline = Reports::balances('2199-02-28');

        $posting = new PostingService();
        $this->first = $this->document('invoice', '2198-06-01', '100.00', ['number' => 'T-1']);
        $posting->post($this->first, [
            ['ledger_account_id' => $this->receivables->id, 'debit' => '100.00'],
            ['ledger_account_id' => $this->sales->id, 'credit' => '100.00'],
        ]);
        $rent = $this->document('journal_entry', '2198-07-01', '30.00');
        $posting->post($rent, [
            ['ledger_account_id' => $this->rent->id, 'debit' => '30.00'],
            ['ledger_account_id' => $this->cash->id, 'credit' => '30.00'],
        ]);
        $this->second = $this->document('invoice', '2199-01-10', '50.00', ['number' => 'T-2']);
        $posting->post($this->second, [
            ['ledger_account_id' => $this->receivables->id, 'debit' => '50.00'],
            ['ledger_account_id' => $this->sales->id, 'credit' => '50.00'],
        ]);
        $this->receipt = $this->document('receipt', '2199-02-01', '80.00', ['number' => 'CHK 9']);
        $posting->post($this->receipt, [
            ['ledger_account_id' => $this->cash->id, 'debit' => '80.00'],
            ['ledger_account_id' => $this->receivables->id, 'credit' => '80.00'],
        ]);
        DB::table('payment_applications')->insert(['payment_document_id' => $this->receipt->id,
            'applied_document_id' => $this->first->id, 'amount' => '80.00', 'discount' => '0.00']);
    }

    private function account(string $type)
    {
        return LedgerAccount::create(['number' => 'T' . random_int(10000000, 99999999), 'name' => "Test $type", 'type' => $type]);
    }

    private function document(string $type, string $date, string $total, array $extra = [])
    {
        return AccountingDocument::create($extra + ['type' => $type, 'document_date' => $date, 'total' => $total,
            'client_id' => $this->client->id, 'ledger_account_id' => $this->receivables->id]);
    }

    /** Balance change of an account since the baseline, in cents. */
    private function change(array $balances, $account): int
    {
        return ($balances[$account->id] ?? 0) - ($this->baseline[$account->id] ?? 0);
    }

    private function viewer()
    {
        $user = Contact::factory()->create();
        $role = Role::firstOrCreate(['name' => 'accounting-test'], ['display_name' => 'Accounting test']);
        $role->permissions()->syncWithoutDetaching([Permission::firstOrCreate(['name' => 'view-accounting'],
            ['display_name' => 'View Accounting'])->id]);
        $user->roles()->attach($role);
        return $user;
    }

    public function testClosingAccountsStartTheYearAtZeroAndRollIntoRetainedEarnings()
    {
        $balances = Reports::balances('2199-02-28');
        $this->assertSame(5000, $this->change($balances, $this->cash));          // -30 + 80
        $this->assertSame(7000, $this->change($balances, $this->receivables));   // 100 + 50 - 80
        $this->assertSame(-5000, $this->change($balances, $this->sales));        // only 2199's invoice
        $this->assertSame(0, $this->change($balances, $this->rent));
        $this->assertSame(-7000, $this->change($balances, Reports::retainedEarningsAccount())); // 2198: 100 - 30

        $trial = Reports::trialBalance('2199-02-28');
        $this->assertSame('2199-01-01', $trial['fiscal_year_start']);
        $this->assertSame($trial['total_debit'], $trial['total_credit']);
        $row = collect($trial['accounts'])->firstWhere('id', $this->sales->id);
        $this->assertSame(['0.00', '50.00'], [$row['debit'], $row['credit']]);
    }

    public function testIncomeStatement()
    {
        $statement = Reports::incomeStatement('2198-01-01', '2198-12-31');
        $this->assertSame('100.00', $statement['total_income']);
        $this->assertSame('30.00', $statement['total_expenses']);
        $this->assertSame('70.00', $statement['net_income']);
        $this->assertSame([['id' => $this->sales->id, 'number' => $this->sales->number, 'name' => 'Test income', 'amount' => '100.00']],
            $statement['sections']['income']);
    }

    public function testBalanceSheetBalances()
    {
        $before = Reports::balanceSheet('2199-02-28');
        $this->assertSame($before['total_assets'], $before['total_liabilities_and_equity']);
        $equity = collect($before['equity'])->firstWhere('type', 'retained_earnings')['accounts'];
        $this->assertContains(['id' => null, 'number' => null, 'name' => 'Net income this year', 'amount' => '50.00'],
            array_filter($equity, function ($row) {
                return $row['id'] === null;
            }));
    }

    public function testRegister()
    {
        $register = Reports::register($this->receivables, '2199-01-01', '2199-02-28');
        $this->assertSame('100.00', $register['opening_balance']);
        $this->assertSame('70.00', $register['closing_balance']);
        $this->assertSame(['T-2', 'CHK 9'], array_column($register['lines'], 'document_number'));
        $this->assertSame(['150.00', '70.00'], array_column($register['lines'], 'balance'));
        $this->assertSame('Ledger Test Client', $register['lines'][0]['name']);

        // An income account's opening balance counts from the start of the fiscal year.
        $this->assertSame('0.00', Reports::register($this->sales, '2199-01-01', '2199-02-28')['opening_balance']);
    }

    public function testAgingAndClientHistory()
    {
        $aging = Reports::aging('receivables', '2199-02-28');
        $party = collect($aging['parties'])->firstWhere('client_id', $this->client->id);
        $this->assertSame('20.00', $party['over_90']);       // first invoice, 272 days old
        $this->assertSame('50.00', $party['days_31_60']);    // second, 49 days
        $this->assertSame('70.00', $party['total']);

        // Before the receipt, the first invoice still owed all of it.
        $party = collect(Reports::aging('receivables', '2199-01-31')['parties'])->firstWhere('client_id', $this->client->id);
        $this->assertSame('150.00', $party['total']);

        // Once closed, it owes nothing from its closing date on.
        $this->first->update(['closed' => true, 'closed_date' => '2199-02-15']);
        $party = collect(Reports::aging('receivables', '2199-02-28')['parties'])->firstWhere('client_id', $this->client->id);
        $this->assertSame('50.00', $party['total']);

        $history = Reports::clientHistory($this->client->id, '2199-02-10');
        $this->assertSame('70.00', $history['balance']);
        $this->assertSame(['receipt', 'invoice', 'invoice'], array_column($history['documents'], 'type'));
        $this->assertSame([null, '50.00', '20.00'], array_column($history['documents'], 'balance'));
    }

    public function testApiNeedsThePermission()
    {
        $this->get('/accounting/trial_balance')->assertStatus(401);
        $this->actingAs(Contact::factory()->create())->get('/accounting/trial_balance')->assertStatus(403);
        foreach (['/accounting/trial_balance', '/accounting/income_statement', '/accounting/balance_sheet',
                     "/accounting/account/{$this->cash->id}/register", '/accounting/aging/receivables',
                     "/accounting/client/{$this->client->id}", "/accounting/document/{$this->first->id}"] as $url) {
            $this->actingAs(Contact::factory()->create())->get($url)->assertStatus(403);
        }
    }

    public function testApi()
    {
        $user = $this->viewer();
        $this->actingAs($user)->get('/accounting/income_statement?from=2198-01-01&to=2198-12-31')
            ->assertStatus(200)->assertJsonPath('data.net_income', '70.00');
        $this->actingAs($user)->get('/accounting/trial_balance?as_of=2199-02-28')
            ->assertStatus(200)->assertJsonPath('data.fiscal_year_start', '2199-01-01');
        $this->actingAs($user)->get('/accounting/balance_sheet?as_of=2199-02-28')->assertStatus(200);
        $this->actingAs($user)->get("/accounting/account/{$this->receivables->id}/register?from=2199-01-01&to=2199-02-28")
            ->assertStatus(200)->assertJsonPath('data.closing_balance', '70.00');
        $this->actingAs($user)->get('/accounting/aging/payables?as_of=2199-02-28')->assertStatus(200);
        $this->actingAs($user)->get("/accounting/client/{$this->client->id}?as_of=2199-02-10")
            ->assertStatus(200)->assertJsonPath('data.balance', '70.00');

        $document = $this->actingAs($user)->get("/accounting/document/{$this->first->id}")->assertStatus(200)->json('data');
        $this->assertSame('T-1', $document['number']);
        $this->assertSame(['id' => $this->client->id, 'name' => 'Ledger Test Client'], $document['client']);
        $this->assertCount(2, $document['ledger_lines']);
        $this->assertSame('CHK 9', $document['paid_by'][0]['number']);
        $this->assertSame('20.00', $document['balance']);
        $receipt = $this->actingAs($user)->get("/accounting/document/{$this->receipt->id}")->json('data');
        $this->assertSame('T-1', $receipt['pays'][0]['number']);

        // Bad dates are a 422 with the reason.
        $this->actingAs($user)->get('/accounting/trial_balance?as_of=1900-01-01')->assertStatus(422)
            ->assertJsonPath('date.0', 'There is no accounting period for 1900-01-01.');
        $this->actingAs($user)->get('/accounting/income_statement?from=2199-02-01&to=2199-01-01')->assertStatus(422);
        $this->actingAs($user)->get('/accounting/trial_balance?as_of=tomorrow')->assertStatus(422);
        $this->actingAs($user)->get('/accounting/aging/other')->assertStatus(404);
    }

    public function testLoginTellsTheAppThePermissions()
    {
        $user = $this->viewer();
        $this->actingAs($user)->get('/status')->assertStatus(200)->assertJsonPath('status', 'active')
            ->assertJsonPath('permissions', ['view-accounting']);
    }
}
