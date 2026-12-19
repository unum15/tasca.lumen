<?php

use App\Accounting\AccountingDocument;
use App\Accounting\PhreeBooksImporter;
use App\Accounting\PhreeBooksVerifier;
use App\Client;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// phreebooks:import and phreebooks:verify against a small PhreeBooks, kept in an
// in-memory database: a purchase order and the bill for it, an invoice that uses stock,
// a receipt with a discount, a bill payment that was reconciled, an invoice for a
// customer not linked to Tasca, and a stock adjustment with fractions of a cent.
class PhreeBooksImportTest extends TestCase
{
    private $pb;
    private $client;
    private $pbCustomer;

    const SCHEMA = [
        'chart_of_accounts' => 'id, description, heading_only, primary_acct_id, account_type, account_inactive',
        'chart_of_accounts_history' => 'id INTEGER PRIMARY KEY, period, account_id, beginning_balance, debit_amount, credit_amount',
        'accounting_periods' => 'period, fiscal_year, start_date, end_date',
        'contacts' => 'id INTEGER PRIMARY KEY, type, short_name, inactive, account_number, special_terms, gl_type_account, first_date',
        'address_book' => 'address_id INTEGER PRIMARY KEY, ref_id, type, primary_name, contact, address1, address2, city_town,
            state_province, postal_code, country_code, telephone1, telephone2, telephone3, email, website, notes',
        'inventory' => 'id INTEGER PRIMARY KEY, sku, inactive, inventory_type, description_short, description_purchase,
            description_sales, account_sales_income, account_inventory_wage, account_cost_of_sales, cost_method, item_cost,
            full_price, category, manufacture, mpn, upc_code, minimum_stock_level, reorder_quantity, vendor_id, lead_time,
            notes, quantity_on_hand',
        'inventory_stores' => 'id INTEGER PRIMARY KEY, inventory_id, store_id, location, stock_mininum, stock_maximum, count_update',
        'inventory_purchase_details' => 'id INTEGER PRIMARY KEY, sku, vpn, vendor_id, description_purchase, purch_package_quantity, item_cost',
        'journal_main' => 'id INTEGER PRIMARY KEY, period, journal_id, post_date, store_id, description, closed, closed_date,
            printed, freight, discount, terms, total_amount, so_po_ref_id, purchase_invoice_id, purch_order_id, recur_id,
            waiting, gl_acct_id, bill_acct_id, bill_primary_name, bill_contact, bill_address1, bill_address2, bill_city_town,
            bill_state_province, bill_postal_code, bill_country_code, bill_telephone1, bill_email, ship_primary_name,
            ship_contact, ship_address1, ship_address2, ship_city_town, ship_state_province, ship_postal_code,
            ship_country_code, ship_telephone1, ship_email, terminal_date, note',
        'journal_item' => 'id INTEGER PRIMARY KEY, ref_id, item_cnt, so_po_item_ref_id, gl_type, reconciled, sku, qty,
            description, debit_amount, credit_amount, gl_account, full_price, serialize_number, project_id,
            purch_package_quantity, post_date, date_1',
        'reconciliation' => 'id INTEGER PRIMARY KEY, period, gl_account, statement_balance, cleared_items',
        'inventory_history' => 'id INTEGER PRIMARY KEY, ref_id, store_id, journal_id, sku, qty, remaining, unit_cost, post_date',
        'inventory_cogs_usage' => 'id INTEGER PRIMARY KEY, journal_main_id, qty, inventory_history_id',
        'inventory_cogs_owed' => 'id INTEGER PRIMARY KEY, journal_main_id, store_id, sku, qty, post_date',
    ];

    public function setUp(): void
    {
        parent::setUp();
        config(['database.connections.phreebooks_import' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('phreebooks_import');
        $this->pb = DB::connection('phreebooks_import');
        foreach (self::SCHEMA as $table => $columns) {
            $this->pb->statement("CREATE TABLE $table ($columns)");
        }
        $this->pbCustomer = 1000000 + random_int(1, 999999);
        $this->client = Client::factory()->create(['phreebooks_id' => $this->pbCustomer]);
        $this->books();
    }

    public function tearDown(): void
    {
        DB::purge('phreebooks_import');
        parent::tearDown();
    }

    private function books(): void
    {
        $t = function ($table, array $rows) {
            $this->pb->table($table)->insert($rows);
        };
        $t('chart_of_accounts', [
            ['id' => '10000', 'description' => ' CASH ', 'heading_only' => '1', 'primary_acct_id' => '', 'account_type' => 0, 'account_inactive' => '0'],
            ['id' => '11100', 'description' => 'Checking', 'heading_only' => '0', 'primary_acct_id' => '10000', 'account_type' => 0, 'account_inactive' => '0'],
            ['id' => '12100', 'description' => 'Receivables', 'heading_only' => '0', 'primary_acct_id' => '', 'account_type' => 2, 'account_inactive' => '0'],
            ['id' => '13110', 'description' => 'Irrigation inventory', 'heading_only' => '0', 'primary_acct_id' => '', 'account_type' => 4, 'account_inactive' => '0'],
            ['id' => '21200', 'description' => 'Payables', 'heading_only' => '0', 'primary_acct_id' => '', 'account_type' => 20, 'account_inactive' => '0'],
            ['id' => '41110', 'description' => 'Sales', 'heading_only' => '0', 'primary_acct_id' => '', 'account_type' => 30, 'account_inactive' => '0'],
            ['id' => '53110', 'description' => 'Cost of sales', 'heading_only' => '0', 'primary_acct_id' => '', 'account_type' => 32, 'account_inactive' => '0'],
            ['id' => '72200', 'description' => 'Discounts', 'heading_only' => '0', 'primary_acct_id' => '', 'account_type' => 34, 'account_inactive' => '1'],
        ]);
        $t('accounting_periods', [
            ['period' => 1, 'fiscal_year' => 2025, 'start_date' => '2025-01-01', 'end_date' => '2025-01-31'],
            ['period' => 2, 'fiscal_year' => 2025, 'start_date' => '2025-02-01', 'end_date' => '2025-02-28'],
        ]);
        $c = $this->pbCustomer;
        $t('contacts', [
            ['id' => 50, 'type' => 'b', 'short_name' => 'Trailer', 'inactive' => '0', 'account_number' => '', 'special_terms' => '', 'gl_type_account' => '', 'first_date' => null],
            ['id' => 60, 'type' => 'v', 'short_name' => 'ewing', 'inactive' => '0', 'account_number' => 'A-17', 'special_terms' => '0::::2500.00', 'gl_type_account' => '21200', 'first_date' => '2017-03-01'],
            ['id' => $c, 'type' => 'c', 'short_name' => 'Linked', 'inactive' => '0', 'account_number' => '', 'special_terms' => '', 'gl_type_account' => '12100', 'first_date' => null],
            ['id' => 71, 'type' => 'c', 'short_name' => 'Not linked', 'inactive' => '0', 'account_number' => '', 'special_terms' => '', 'gl_type_account' => '12100', 'first_date' => null],
        ]);
        $t('address_book', [
            ['address_id' => 1, 'ref_id' => 60, 'type' => 'vm', 'primary_name' => 'Ewing Irrigation', 'contact' => 'Sam',
                'address1' => '1 Main', 'city_town' => 'Ogden', 'state_province' => 'UT', 'postal_code' => '84401', 'email' => 'ap@example.com'],
        ]);
        $t('inventory', [
            ['id' => 80, 'sku' => 'VALVE', 'inactive' => '0', 'inventory_type' => 'si', 'description_short' => '1" valve',
                'account_sales_income' => '41110', 'account_inventory_wage' => '13110', 'account_cost_of_sales' => '53110',
                'cost_method' => 'f', 'item_cost' => 10, 'full_price' => 37.5, 'minimum_stock_level' => 2, 'reorder_quantity' => 10,
                'vendor_id' => 60, 'lead_time' => 3, 'quantity_on_hand' => 5],
        ]);
        $t('inventory_stores', [
            ['id' => 81, 'inventory_id' => 80, 'store_id' => 0, 'location' => 'Bin 4', 'stock_mininum' => 2, 'stock_maximum' => 20, 'count_update' => '2025-01-02'],
            ['id' => 82, 'inventory_id' => 80, 'store_id' => 50, 'location' => '', 'stock_mininum' => 0, 'stock_maximum' => 0, 'count_update' => null],
        ]);
        $t('inventory_purchase_details', [
            ['id' => 90, 'sku' => 'VALVE', 'vpn' => 'EW-100', 'vendor_id' => 60, 'description_purchase' => 'Valve', 'purch_package_quantity' => 1, 'item_cost' => 10],
        ]);

        $main = function (array $row) {
            $this->pb->table('journal_main')->insert($row + ['store_id' => 0, 'closed' => '1', 'printed' => 0, 'freight' => 0,
                'discount' => 0, 'so_po_ref_id' => 0, 'recur_id' => 0, 'waiting' => '0', 'purch_order_id' => '']);
        };
        $item = function (array $row) {
            $this->pb->table('journal_item')->insert($row + ['so_po_item_ref_id' => 0, 'reconciled' => 0, 'sku' => '',
                'qty' => 0, 'debit_amount' => 0, 'credit_amount' => 0]);
        };
        // Purchase order 99, then bill 100 for 10 valves at 10.00.
        $main(['id' => 99, 'period' => 1, 'journal_id' => 4, 'post_date' => '2025-01-04', 'bill_acct_id' => 60, 'total_amount' => 100,
            'purchase_invoice_id' => 'PO1', 'gl_acct_id' => '21200']);
        $item(['id' => 990, 'ref_id' => 99, 'item_cnt' => 1, 'gl_type' => 'poo', 'sku' => 'VALVE', 'qty' => 10, 'debit_amount' => 100, 'gl_account' => '13110']);
        $item(['id' => 991, 'ref_id' => 99, 'gl_type' => 'ttl', 'credit_amount' => 100, 'gl_account' => '21200']);
        $main(['id' => 100, 'period' => 1, 'journal_id' => 6, 'post_date' => '2025-01-05', 'bill_acct_id' => 60, 'total_amount' => 100,
            'so_po_ref_id' => 99, 'purchase_invoice_id' => 'EW-5512', 'gl_acct_id' => '21200', 'bill_primary_name' => 'Ewing Irrigation',
            'terminal_date' => '2025-02-04']);
        $item(['id' => 1000, 'ref_id' => 100, 'item_cnt' => 1, 'gl_type' => 'por', 'so_po_item_ref_id' => 990, 'sku' => 'VALVE', 'qty' => 10,
            'debit_amount' => 100, 'gl_account' => '13110', 'description' => 'Valve']);
        $item(['id' => 1001, 'ref_id' => 100, 'gl_type' => 'ttl', 'credit_amount' => 100, 'gl_account' => '21200']);
        // Invoice 101: 4 valves for 150.00, costing 40.00; still 50.00 owed after the receipt.
        $main(['id' => 101, 'period' => 1, 'journal_id' => 12, 'post_date' => '2025-01-10', 'bill_acct_id' => $c, 'total_amount' => 150,
            'closed' => '0', 'purchase_invoice_id' => '23001', 'purch_order_id' => 'PO-77', 'gl_acct_id' => '12100',
            'bill_primary_name' => 'Linked Customer', 'bill_address1' => '5 Elm', 'note' => 'Thanks']);
        $item(['id' => 1010, 'ref_id' => 101, 'item_cnt' => 1, 'gl_type' => 'sos', 'sku' => 'VALVE', 'qty' => 4, 'credit_amount' => 150,
            'gl_account' => '41110', 'full_price' => 37.5]);
        $item(['id' => 1011, 'ref_id' => 101, 'gl_type' => 'cog', 'sku' => 'VALVE', 'qty' => 4, 'debit_amount' => 40, 'gl_account' => '53110']);
        $item(['id' => 1012, 'ref_id' => 101, 'gl_type' => 'cog', 'sku' => 'VALVE', 'qty' => 4, 'credit_amount' => 40, 'gl_account' => '13110']);
        $item(['id' => 1013, 'ref_id' => 101, 'gl_type' => 'ttl', 'debit_amount' => 150, 'gl_account' => '12100']);
        // Receipt 102: 100.00 off invoice 101, of which 2.00 was a discount.
        $main(['id' => 102, 'period' => 2, 'journal_id' => 18, 'post_date' => '2025-02-03', 'bill_acct_id' => $c, 'total_amount' => 98,
            'purchase_invoice_id' => '4412', 'gl_acct_id' => '11100']);
        $item(['id' => 1020, 'ref_id' => 102, 'gl_type' => 'pmt', 'so_po_item_ref_id' => 101, 'credit_amount' => 100, 'gl_account' => '12100']);
        $item(['id' => 1021, 'ref_id' => 102, 'gl_type' => 'dsc', 'so_po_item_ref_id' => 101, 'debit_amount' => 2, 'gl_account' => '72200']);
        $item(['id' => 1022, 'ref_id' => 102, 'gl_type' => 'ttl', 'debit_amount' => 98, 'gl_account' => '11100']);
        // Payment 103 of bill 100, cleared on the February statement.
        $main(['id' => 103, 'period' => 2, 'journal_id' => 20, 'post_date' => '2025-02-10', 'bill_acct_id' => 60, 'total_amount' => 100,
            'purchase_invoice_id' => '1501', 'gl_acct_id' => '11100']);
        $item(['id' => 1030, 'ref_id' => 103, 'gl_type' => 'chk', 'so_po_item_ref_id' => 100, 'debit_amount' => 100, 'gl_account' => '21200']);
        $item(['id' => 1031, 'ref_id' => 103, 'gl_type' => 'ttl', 'credit_amount' => 100, 'gl_account' => '11100', 'reconciled' => 2]);
        // Invoice 104, for a customer no Tasca client is linked to.
        $main(['id' => 104, 'period' => 2, 'journal_id' => 12, 'post_date' => '2025-02-12', 'bill_acct_id' => 71, 'total_amount' => 20,
            'closed' => '0', 'purchase_invoice_id' => '23002', 'gl_acct_id' => '12100']);
        $item(['id' => 1040, 'ref_id' => 104, 'gl_type' => 'sos', 'credit_amount' => 20, 'gl_account' => '41110', 'description' => 'Labor']);
        $item(['id' => 1041, 'ref_id' => 104, 'gl_type' => 'ttl', 'debit_amount' => 20, 'gl_account' => '12100']);
        // Adjustment 105 with fractions of a cent: 0.335 + 0.335 rounds to 0.68 against 0.67.
        $main(['id' => 105, 'period' => 2, 'journal_id' => 16, 'post_date' => '2025-02-20', 'total_amount' => 0, 'description' => 'Adjustment Inventory']);
        $item(['id' => 1050, 'ref_id' => 105, 'gl_type' => 'adj', 'sku' => 'VALVE', 'qty' => 0, 'debit_amount' => 0.335, 'gl_account' => '13110']);
        $item(['id' => 1051, 'ref_id' => 105, 'gl_type' => 'adj', 'sku' => 'VALVE', 'qty' => 0, 'debit_amount' => 0.335, 'gl_account' => '13110']);
        $item(['id' => 1052, 'ref_id' => 105, 'gl_type' => 'ttl', 'credit_amount' => 0.67, 'gl_account' => '53110']);

        $t('reconciliation', [['id' => 400, 'period' => 2, 'gl_account' => '11100', 'statement_balance' => -2, 'cleared_items' => '']]);
        $t('inventory_history', [['id' => 200, 'ref_id' => 100, 'store_id' => 0, 'journal_id' => 6, 'sku' => 'VALVE', 'qty' => 10,
            'remaining' => 6, 'unit_cost' => 10, 'post_date' => '2025-01-05 00:00:00']]);
        $t('inventory_cogs_usage', [['id' => 300, 'journal_main_id' => 101, 'qty' => 4, 'inventory_history_id' => 200]]);
        $t('inventory_cogs_owed', [['id' => 500, 'journal_main_id' => 101, 'store_id' => 0, 'sku' => 'VALVE', 'qty' => 1, 'post_date' => '2025-01-10']]);

        // PhreeBooks' period totals, as its journal adds them up.
        $totals = $this->pb->table('journal_item')->join('journal_main', 'journal_main.id', '=', 'journal_item.ref_id')
            ->whereIn('journal_main.journal_id', PhreeBooksImporter::POSTING_JOURNALS)
            ->groupBy('journal_main.period', 'journal_item.gl_account')
            ->select('journal_main.period', 'journal_item.gl_account', DB::raw('SUM(debit_amount) as d'), DB::raw('SUM(credit_amount) as c'))
            ->get();
        foreach ($totals as $row) {
            $t('chart_of_accounts_history', [['period' => $row->period, 'account_id' => $row->gl_account, 'beginning_balance' => 0,
                'debit_amount' => $row->d, 'credit_amount' => $row->c]]);
        }
    }

    private function import(bool $force = false): PhreeBooksImporter
    {
        $importer = new PhreeBooksImporter('phreebooks_import');
        $importer->run($force);
        return $importer;
    }

    public function testImportsTheBooks()
    {
        $importer = $this->import();

        $this->seeInDatabase('ledger_accounts', ['number' => '10000', 'name' => 'CASH', 'type' => 'cash', 'heading_only' => true]);
        $this->seeInDatabase('ledger_accounts', ['number' => '72200', 'type' => 'expenses', 'inactive' => true]);
        $cash = DB::table('ledger_accounts')->where('number', '11100')->first();
        $this->assertSame(DB::table('ledger_accounts')->where('number', '10000')->value('id'), $cash->parent_id);
        $this->seeInDatabase('stores', ['name' => 'Main', 'phreebooks_id' => 0]);
        $this->seeInDatabase('stores', ['name' => 'Trailer', 'phreebooks_id' => 50]);
        $this->seeInDatabase('vendors', ['id' => 60, 'name' => 'Ewing Irrigation', 'code' => 'ewing', 'contact_name' => 'Sam',
            'city' => 'Ogden', 'account_number' => 'A-17', 'email' => 'ap@example.com']);
        $this->seeInDatabase('inventory_items', ['id' => 80, 'sku' => 'VALVE', 'type' => 'stock', 'cost_method' => 'fifo', 'vendor_id' => 60]);
        $this->assertSame(2, DB::table('inventory_item_stores')->where('inventory_item_id', 80)->count());
        $this->seeInDatabase('inventory_item_vendors', ['inventory_item_id' => 80, 'vendor_part_number' => 'EW-100']);

        $this->assertSame(7, AccountingDocument::count());
        $invoice = AccountingDocument::find(101);
        $this->assertSame('invoice', $invoice->type);
        $this->assertSame('23001', $invoice->number);
        $this->assertSame('PO-77', $invoice->reference);
        $this->assertSame($this->client->id, $invoice->client_id);
        $this->assertSame($this->pbCustomer, $invoice->phreebooks_contact_id);
        $this->assertFalse($invoice->closed);
        $this->assertSame('Thanks', $invoice->notes);
        $this->assertSame('5 Elm', $invoice->bill_address1);
        $this->assertNull(AccountingDocument::find(104)->client_id);
        $this->assertSame(99, AccountingDocument::find(100)->source_document_id);
        $this->assertSame('purchase_order', AccountingDocument::find(99)->type);
        $this->assertSame(60, AccountingDocument::find(100)->vendor_id);
        $this->seeInDatabase('accounting_document_lines', ['id' => 1000, 'kind' => 'item', 'source_line_id' => 990, 'inventory_item_id' => 80]);
        $this->seeInDatabase('accounting_document_lines', ['id' => 1020, 'kind' => 'payment', 'applies_to_document_id' => 101]);

        // Purchase orders don't post; everything else does, and every entry balances.
        $this->assertSame(0, DB::table('ledger_lines')->where('accounting_document_id', 99)->count());
        foreach (DB::table('ledger_lines')->groupBy('accounting_document_id')
                     ->select('accounting_document_id', DB::raw('SUM(debit) - SUM(credit) as net'))->get() as $entry) {
            $this->assertEquals(0, $entry->net, "entry {$entry->accounting_document_id} balances");
        }
        $this->seeInDatabase('ledger_lines', ['accounting_document_line_id' => 1031, 'credit' => '100.00',
            'reconciled_period_id' => DB::table('accounting_periods')->where('number', 2)->value('id')]);

        // Rounding: the adjustment's total line takes the cent.
        $this->seeInDatabase('accounting_document_lines', ['id' => 1050, 'debit' => '0.34']);
        $this->seeInDatabase('accounting_document_lines', ['id' => 1052, 'credit' => '0.68']);
        $this->assertContains(['rounding', 'entry 105', 'amounts with fractions of a cent; 0.01 moved onto line 1052'], $importer->exceptions());
        $this->assertContains(['customer not linked', 'contact 71', 'no Tasca client is linked to this PhreeBooks customer'], $importer->exceptions());

        $this->seeInDatabase('payment_applications', ['payment_document_id' => 102, 'applied_document_id' => 101, 'amount' => '100.00', 'discount' => '2.00']);
        $this->seeInDatabase('payment_applications', ['payment_document_id' => 103, 'applied_document_id' => 100, 'amount' => '100.00', 'discount' => '0.00']);
        $this->seeInDatabase('bank_reconciliations', ['id' => 400, 'statement_balance' => '-2.00']);
        $this->seeInDatabase('inventory_layers', ['id' => 200, 'inventory_item_id' => 80, 'accounting_document_id' => 100,
            'quantity' => '10.0000', 'remaining' => '6.0000', 'unit_cost' => '10.000000', 'received_on' => '2025-01-05']);
        $this->seeInDatabase('inventory_layer_uses', ['id' => 300, 'inventory_layer_id' => 200, 'accounting_document_id' => 101, 'quantity' => '4.0000']);
        $this->seeInDatabase('inventory_shortfalls', ['id' => 500, 'accounting_document_id' => 101, 'quantity' => '1.0000']);
    }

    public function testVerifyFindsNoDifferences()
    {
        $this->import();
        $results = (new PhreeBooksVerifier('phreebooks_import'))->run();

        foreach ($results as $check => $result) {
            $this->assertSame([], $result['differences'], $check);
        }
        $this->assertSame([
            ['13110 / period 002', '0.67', '0.68', '2 line(s) from PhreeBooks entries with fractions of a cent, rounded on import'],
            ['53110 / period 002', '-0.67', '-0.68', '1 line(s) from PhreeBooks entries with fractions of a cent, rounded on import'],
        ], $results['account balances per period, against the PhreeBooks journal']['explained']);
        $this->assertSame(2, $results['open invoices and bills (balance owed)']['compared']);

        $file = sys_get_temp_dir() . '/verify-' . uniqid() . '.csv';
        $this->assertSame(0, Artisan::call('phreebooks:verify', ['--differences' => $file]));
        unlink($file);
    }

    public function testVerifyReportsADifference()
    {
        $this->import();
        DB::table('ledger_lines')->where('accounting_document_line_id', 1022)->update(['debit' => '97.00']);
        DB::table('payment_applications')->where('payment_document_id', 102)->update(['amount' => '90.00']);

        $results = (new PhreeBooksVerifier('phreebooks_import'))->run();
        $this->assertContains(['11100 / period 002', '-2.00', '-3.00'],
            $results['account balances per period, against the PhreeBooks journal']['differences']);
        $this->assertSame([['entry 101', '50.00', '60.00']], $results['open invoices and bills (balance owed)']['differences']);
    }

    public function testRerunningGivesTheSameResult()
    {
        $this->import();
        $first = DB::table('ledger_lines')->orderBy('accounting_document_line_id')->get(['accounting_document_line_id', 'debit', 'credit'])->all();
        $this->import();
        $this->assertEquals($first, DB::table('ledger_lines')->orderBy('accounting_document_line_id')
            ->get(['accounting_document_line_id', 'debit', 'credit'])->all());
        $this->assertSame(7, AccountingDocument::count());
    }

    public function testRefusesToDeleteRecordsEnteredInTasca()
    {
        $this->import();
        AccountingDocument::create(['type' => 'journal_entry', 'document_date' => '2025-02-15']);
        try {
            $this->import();
            $this->fail('The import ran');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('accounting_documents: 1', $e->getMessage());
        }
        $this->assertSame(8, AccountingDocument::count());

        $this->import(true);
        $this->assertSame(7, AccountingDocument::count());
    }

    public function testImportCommand()
    {
        $file = sys_get_temp_dir() . '/exceptions-' . uniqid() . '.csv';
        $this->assertSame(0, Artisan::call('phreebooks:import', ['--exceptions' => $file]));
        $this->assertStringContainsString('accounting_documents', Artisan::output());
        $csv = file_get_contents($file);
        unlink($file);
        $this->assertStringContainsString('"customer not linked","contact 71"', $csv);
    }
}
