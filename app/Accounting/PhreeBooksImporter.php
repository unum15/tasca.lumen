<?php

namespace App\Accounting;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Copies PhreeBooks' books into the accounting tables (PHREEBOOKS_PLAN.md, step 1).
 *
 * It starts from empty tables every time, so it can be rerun until cutover. It refuses
 * to run when the tables hold anything entered in Tasca, unless forced. History is
 * copied as it is (ledger lines, cost-of-goods lines, FIFO layers), never recalculated;
 * the only change is rounding amounts to cents, and where that leaves an entry a few
 * cents out of balance the difference goes on its total line. Anything odd is listed in
 * exceptions() instead of being guessed at.
 *
 * Documents, document lines, vendors, items and stock layers keep PhreeBooks' ids, so a
 * PhreeBooks id is also the Tasca id for them.
 */
class PhreeBooksImporter
{
    /** Emptied in this order (children first). */
    const TABLES = [
        'inventory_shortfalls', 'inventory_layer_uses', 'inventory_layers', 'bank_reconciliations',
        'payment_applications', 'ledger_lines', 'accounting_document_lines', 'accounting_documents',
        'inventory_item_vendors', 'inventory_item_stores', 'inventory_items', 'vendors', 'stores',
        'accounting_periods', 'ledger_accounts',
    ];

    /** Tables whose ids are PhreeBooks' ids; their sequences are moved past them afterwards. */
    const KEPT_IDS = [
        'vendors', 'inventory_items', 'inventory_item_stores', 'inventory_item_vendors', 'accounting_documents',
        'accounting_document_lines', 'bank_reconciliations', 'inventory_layers', 'inventory_layer_uses',
        'inventory_shortfalls',
    ];

    const JOURNAL_TYPES = [
        2 => 'journal_entry', 3 => 'vendor_quote', 4 => 'purchase_order', 6 => 'bill', 7 => 'vendor_credit',
        9 => 'quote', 10 => 'sales_order', 12 => 'invoice', 13 => 'customer_credit', 16 => 'adjustment',
        18 => 'receipt', 20 => 'payment', 30 => 'payment',
    ];

    /** Journals that post to the ledger. */
    const POSTING_JOURNALS = [2, 6, 7, 12, 13, 16, 18, 20, 30];

    const LINE_KINDS = [
        'ttl' => 'total', 'sos' => 'item', 'soo' => 'item', 'poo' => 'item', 'por' => 'item', 'adj' => 'item',
        'cog' => 'cost', 'frt' => 'freight', 'dsc' => 'discount', 'pmt' => 'payment', 'chk' => 'payment',
        '' => 'journal',
    ];

    const ACCOUNT_TYPES = [
        0 => 'cash', 2 => 'receivables', 4 => 'inventory', 6 => 'other_current_assets', 8 => 'fixed_assets',
        10 => 'accumulated_depreciation', 12 => 'other_assets', 20 => 'payables', 22 => 'other_current_liabilities',
        24 => 'long_term_liabilities', 30 => 'income', 32 => 'cost_of_sales', 34 => 'expenses', 40 => 'equity',
        42 => 'equity_closing', 44 => 'retained_earnings',
    ];

    const ITEM_TYPES = [
        'si' => 'stock', 'ns' => 'non_stock', 'lb' => 'labor', 'sv' => 'service', 'sf' => 'flat_rate_service',
        'ci' => 'charge', 'ai' => 'activity', 'ds' => 'description', 'ia' => 'assembly', 'ma' => 'master_stock',
        'mi' => 'master_item', 'sr' => 'serialized',
    ];

    const COST_METHODS = ['f' => 'fifo', 'l' => 'lifo', 'a' => 'average'];

    const CHUNK = 1000;

    private $pb;
    private $output;
    private array $exceptions = [];
    private array $counts = [];

    private array $accounts = [];     // PhreeBooks account number => id
    private array $periods = [];      // PhreeBooks period => id
    private array $stores = [];       // PhreeBooks store id => id
    private array $items = [];        // sku => id
    private array $vendors = [];      // contact id => true
    private array $contactTypes = []; // contact id => c, v, b, e, i
    private array $clients = [];      // PhreeBooks customer id => Tasca client id
    private array $documents = [];    // document id => journal id
    private array $unlinked = [];     // customer ids already reported

    public function __construct(string $connection = 'phreebooks_import', ?callable $output = null)
    {
        $this->pb = DB::connection($connection);
        $this->output = $output ?: function () {
        };
    }

    /** @return array table => rows imported */
    public function run(bool $force = false): array
    {
        $entered = $this->rowsEnteredInTasca();
        if ($entered && !$force) {
            throw new RuntimeException('The accounting tables hold records that did not come from PhreeBooks ('
                . implode(', ', $entered) . '). Importing would delete them.');
        }

        DB::transaction(function () {
            $this->emptyTables();
            $this->importAccounts();
            $this->importPeriods();
            $this->importStores();
            $this->importVendors();
            $this->importItems();
            $this->loadContacts();
            $this->importDocuments();
            $this->importReconciliations();
            $this->importLayers();
            $this->moveSequences();
        });
        return $this->counts;
    }

    /** @return array of [category, phreebooks reference, detail] */
    public function exceptions(): array
    {
        return $this->exceptions;
    }

    private function except(string $category, $ref, string $detail): void
    {
        $this->exceptions[] = [$category, (string) $ref, $detail];
    }

    private function say(string $text): void
    {
        ($this->output)($text);
    }

    private function rowsEnteredInTasca(): array
    {
        $found = [];
        foreach (self::TABLES as $table) {
            if (in_array($table, ['ledger_lines', 'payment_applications'])) {
                $column = $table === 'ledger_lines' ? 'accounting_document_id' : 'payment_document_id';
                $count = DB::table($table)->whereIn($column, DB::table('accounting_documents')
                    ->whereNull('phreebooks_id')->select('id'))->count();
            } else {
                $count = DB::table($table)->whereNull('phreebooks_id')->count();
            }
            if ($count) {
                $found[] = "$table: $count";
            }
        }
        return $found;
    }

    private function emptyTables(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('TRUNCATE ' . implode(', ', self::TABLES));
            return;
        }
        foreach (self::TABLES as $table) {
            DB::table($table)->delete();
        }
    }

    private function insert(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table($table)->insert($chunk);
        }
        $this->counts[$table] = ($this->counts[$table] ?? 0) + count($rows);
    }

    private static function text($value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    private static function date($value): ?string
    {
        $value = substr(trim((string) $value), 0, 10);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && $value !== '0000-00-00' ? $value : null;
    }

    private static function number($value, int $decimals): string
    {
        return number_format((float) $value, $decimals, '.', '');
    }

    private function account($number, string $where)
    {
        $number = self::text($number);
        if ($number === null) {
            return null;
        }
        if (!isset($this->accounts[$number])) {
            $this->except('unknown account', $where, "account $number is not in the chart of accounts");
            return null;
        }
        return $this->accounts[$number];
    }

    private function store($storeId, string $where)
    {
        $storeId = (int) $storeId;
        if (!isset($this->stores[$storeId])) {
            $this->except('unknown store', $where, "store $storeId does not exist");
            return null;
        }
        return $this->stores[$storeId];
    }

    private function importAccounts(): void
    {
        $rows = $this->pb->table('chart_of_accounts')->orderBy('id')->get();
        $insert = [];
        foreach ($rows as $row) {
            $type = self::ACCOUNT_TYPES[(int) $row->account_type] ?? null;
            if ($type === null) {
                $this->except('unknown account type', $row->id, "type {$row->account_type}");
                $type = 'unknown';
            }
            $insert[] = [
                'number' => trim($row->id),
                'name' => self::text($row->description) ?? trim($row->id),
                'type' => $type,
                'heading_only' => $row->heading_only === '1',
                'inactive' => $row->account_inactive === '1',
                'phreebooks_id' => trim($row->id),
            ];
        }
        $this->insert('ledger_accounts', $insert);
        $this->accounts = DB::table('ledger_accounts')->pluck('id', 'number')->all();
        foreach ($rows as $row) {
            $parent = self::text($row->primary_acct_id);
            if ($parent !== null) {
                if (isset($this->accounts[$parent])) {
                    DB::table('ledger_accounts')->where('id', $this->accounts[trim($row->id)])
                        ->update(['parent_id' => $this->accounts[$parent]]);
                } else {
                    $this->except('unknown account', $row->id, "parent account $parent does not exist");
                }
            }
        }
        $this->say(count($insert) . ' accounts');
    }

    private function importPeriods(): void
    {
        $insert = [];
        foreach ($this->pb->table('accounting_periods')->orderBy('period')->get() as $row) {
            $insert[] = [
                'number' => (int) $row->period,
                'fiscal_year' => (int) $row->fiscal_year,
                'start_date' => self::date($row->start_date),
                'end_date' => self::date($row->end_date),
                'phreebooks_id' => (int) $row->period,
            ];
        }
        $this->insert('accounting_periods', $insert);
        $this->periods = DB::table('accounting_periods')->pluck('id', 'number')->all();
        $this->say(count($insert) . ' periods');
    }

    private function importStores(): void
    {
        // Store 0 is the company itself; the others are "branch" contacts.
        $insert = [['name' => 'Main', 'inactive' => false, 'phreebooks_id' => 0]];
        foreach ($this->pb->table('contacts')->where('type', 'b')->orderBy('id')->get() as $row) {
            $insert[] = [
                'name' => self::text($row->short_name) ?? "Store {$row->id}",
                'inactive' => $row->inactive === '1',
                'phreebooks_id' => (int) $row->id,
            ];
        }
        $this->insert('stores', $insert);
        $this->stores = DB::table('stores')->pluck('id', 'phreebooks_id')->all();
        $this->say(count($insert) . ' stores');
    }

    private function importVendors(): void
    {
        $addresses = $this->pb->table('address_book')->where('type', 'vm')->orderBy('address_id')->get()
            ->groupBy('ref_id')->map->first();
        $insert = [];
        foreach ($this->pb->table('contacts')->where('type', 'v')->orderBy('id')->get() as $row) {
            $a = $addresses[$row->id] ?? null;
            $name = $a ? self::text($a->primary_name) : null;
            $insert[] = [
                'id' => (int) $row->id,
                'name' => ($name !== null && $name !== '0') ? $name : (self::text($row->short_name) ?? "Vendor {$row->id}"),
                'code' => self::text($row->short_name),
                'contact_name' => $a ? self::text($a->contact) : null,
                'address1' => $a ? self::text($a->address1) : null,
                'address2' => $a ? self::text($a->address2) : null,
                'city' => $a ? self::text($a->city_town) : null,
                'state' => $a ? self::text($a->state_province) : null,
                'zip' => $a ? self::text($a->postal_code) : null,
                'country' => $a ? self::text($a->country_code) : null,
                'phone1' => $a ? self::text($a->telephone1) : null,
                'phone2' => $a ? self::text($a->telephone2) : null,
                'phone3' => $a ? self::text($a->telephone3) : null,
                'email' => $a ? self::text($a->email) : null,
                'website' => $a ? self::text($a->website) : null,
                'notes' => $a ? self::text($a->notes) : null,
                'account_number' => self::text($row->account_number),
                'terms' => self::text($row->special_terms),
                'default_ledger_account_id' => $this->account($row->gl_type_account, "vendor {$row->id}"),
                'inactive' => $row->inactive === '1',
                'first_date' => self::date($row->first_date),
                'phreebooks_id' => (int) $row->id,
            ];
            $this->vendors[(int) $row->id] = true;
        }
        $this->insert('vendors', $insert);
        $this->say(count($insert) . ' vendors');
    }

    private function importItems(): void
    {
        $insert = [];
        $ids = [];
        foreach ($this->pb->table('inventory')->orderBy('id')->get() as $row) {
            $type = self::ITEM_TYPES[$row->inventory_type] ?? null;
            if ($type === null) {
                $this->except('unknown item type', $row->sku, "type '{$row->inventory_type}'");
                $type = self::text($row->inventory_type) ?? 'unknown';
            }
            $vendor = (int) $row->vendor_id;
            if ($vendor && !isset($this->vendors[$vendor])) {
                $this->except('unknown vendor', "item {$row->sku}", "vendor $vendor does not exist");
                $vendor = 0;
            }
            $where = "item {$row->sku}";
            $insert[] = [
                'id' => (int) $row->id,
                'sku' => $row->sku,
                'type' => $type,
                'description' => self::text($row->description_short),
                'purchase_description' => self::text($row->description_purchase),
                'sales_description' => self::text($row->description_sales),
                'sales_account_id' => $this->account($row->account_sales_income, $where),
                'inventory_account_id' => $this->account($row->account_inventory_wage, $where),
                'cost_account_id' => $this->account($row->account_cost_of_sales, $where),
                'cost_method' => self::COST_METHODS[$row->cost_method] ?? null,
                'cost' => self::number($row->item_cost, 6),
                'price' => self::number($row->full_price, 4),
                'category' => self::text($row->category),
                'manufacturer' => self::text($row->manufacture),
                'mpn' => self::text($row->mpn),
                'upc' => self::text($row->upc_code),
                'minimum_stock' => self::number($row->minimum_stock_level, 4),
                'reorder_quantity' => self::number($row->reorder_quantity, 4),
                'vendor_id' => $vendor ?: null,
                'lead_time' => $row->lead_time === null ? null : (int) $row->lead_time,
                'inactive' => $row->inactive === '1',
                'notes' => self::text($row->notes),
                'phreebooks_id' => (int) $row->id,
            ];
            $ids[(int) $row->id] = true;
            $this->items[$row->sku] = (int) $row->id;
        }
        $this->insert('inventory_items', $insert);

        $insert = [];
        foreach ($this->pb->table('inventory_stores')->orderBy('id')->get() as $row) {
            if (!isset($ids[(int) $row->inventory_id])) {
                $this->except('unknown item', "inventory_stores {$row->id}", "item {$row->inventory_id} does not exist");
                continue;
            }
            $store = $this->store($row->store_id, "inventory_stores {$row->id}");
            if ($store === null) {
                continue;
            }
            $insert[] = [
                'id' => (int) $row->id,
                'inventory_item_id' => (int) $row->inventory_id,
                'store_id' => $store,
                'location' => self::text($row->location),
                'minimum' => self::number($row->stock_mininum, 4),
                'maximum' => self::number($row->stock_maximum, 4),
                'counted_on' => self::date($row->count_update),
                'phreebooks_id' => (int) $row->id,
            ];
        }
        $this->insert('inventory_item_stores', $insert);

        $insert = [];
        foreach ($this->pb->table('inventory_purchase_details')->orderBy('id')->get() as $row) {
            if (!isset($this->items[$row->sku])) {
                $this->except('unknown item', "inventory_purchase_details {$row->id}", "sku {$row->sku} does not exist");
                continue;
            }
            $vendor = (int) $row->vendor_id;
            if ($vendor && !isset($this->vendors[$vendor])) {
                $this->except('unknown vendor', "inventory_purchase_details {$row->id}", "vendor $vendor does not exist");
                $vendor = 0;
            }
            $insert[] = [
                'id' => (int) $row->id,
                'inventory_item_id' => $this->items[$row->sku],
                'vendor_id' => $vendor ?: null,
                'vendor_part_number' => self::text($row->vpn),
                'description' => self::text($row->description_purchase),
                'package_quantity' => self::number($row->purch_package_quantity ?: 1, 4),
                'cost' => self::number($row->item_cost, 6),
                'phreebooks_id' => (int) $row->id,
            ];
        }
        $this->insert('inventory_item_vendors', $insert);
        $this->say(count($this->items) . ' items');
    }

    private function loadContacts(): void
    {
        $this->contactTypes = $this->pb->table('contacts')->pluck('type', 'id')->all();
        $this->clients = DB::table('clients')->whereNotNull('phreebooks_id')->orderBy('id')->get(['id', 'phreebooks_id'])
            ->groupBy('phreebooks_id')
            ->map(function ($clients, $pbId) {
                if (count($clients) > 1) {
                    $this->except('customer linked twice', "contact $pbId", 'Tasca clients ' . $clients->pluck('id')->implode(', ')
                        . ' are linked to it; documents go to the first');
                }
                return $clients->first()->id;
            })->all();
    }

    private function importDocuments(): void
    {
        $sourceDocuments = [];
        $sourceLines = [];
        $done = 0;
        $this->pb->table('journal_main')->orderBy('id')->chunk(self::CHUNK, function ($mains) use (&$sourceDocuments, &$sourceLines, &$done) {
            $items = $this->pb->table('journal_item')->whereIn('ref_id', $mains->pluck('id')->all())
                ->orderBy('id')->get()->groupBy('ref_id');
            $documents = [];
            $lines = [];
            $ledger = [];
            $applications = [];
            foreach ($mains as $main) {
                $document = $this->document($main);
                if ($document === null) {
                    continue;
                }
                $documents[] = $document;
                $journal = (int) $main->journal_id;
                $this->documents[(int) $main->id] = $journal;
                if ((int) $main->so_po_ref_id > 0) {
                    $sourceDocuments[(int) $main->id] = (int) $main->so_po_ref_id;
                }
                $docLines = $this->lines($main, $items[$main->id] ?? collect(), $sourceLines);
                foreach ($docLines as $line) {
                    $lines[] = $line;
                }
                if (in_array($journal, self::POSTING_JOURNALS, true)) {
                    foreach ($this->ledgerLines($main, $docLines, $items[$main->id] ?? collect()) as $row) {
                        $ledger[] = $row;
                    }
                }
                foreach ($this->applications($main, $docLines) as $row) {
                    $applications[] = $row;
                }
            }
            $this->insert('accounting_documents', $documents);
            $this->insert('accounting_document_lines', array_map(function ($line) {
                unset($line['_applies']);
                return $line;
            }, $lines));
            $this->insert('ledger_lines', $ledger);
            $pending = $applications;
            $applications = [];
            foreach ($pending as $row) {
                // Applications to documents further on are inserted once those exist.
                if (isset($this->documents[$row['applied_document_id']])) {
                    $applications[] = $row;
                } else {
                    $this->laterApplications[] = $row;
                }
            }
            $this->insert('payment_applications', $applications);
            $done += count($mains);
            $this->say("$done entries");
        });
        $this->insert('payment_applications', array_values(array_filter($this->laterApplications, function ($row) {
            if (!isset($this->documents[$row['applied_document_id']])) {
                $this->except('unknown document', "entry {$row['payment_document_id']}",
                    "pays entry {$row['applied_document_id']}, which does not exist");
                return false;
            }
            return true;
        })));

        $updates = [];
        foreach ($sourceDocuments as $id => $source) {
            if (isset($this->documents[$source])) {
                $updates[$id] = $source;
            } else {
                $this->except('unknown document', "entry $id", "comes from entry $source, which does not exist");
            }
        }
        $this->updateColumn('accounting_documents', 'source_document_id', $updates);
        $existing = [];
        foreach (array_chunk(array_unique(array_values($sourceLines)), 5000) as $chunk) {
            foreach (DB::table('accounting_document_lines')->whereIn('id', $chunk)->pluck('id') as $id) {
                $existing[$id] = true;
            }
        }
        $updates = [];
        foreach ($sourceLines as $id => $source) {
            if (isset($existing[$source])) {
                $updates[$id] = $source;
            } else {
                $this->except('unknown line', "line $id", "fills order line $source, which does not exist");
            }
        }
        $this->updateColumn('accounting_document_lines', 'source_line_id', $updates);

        $updates = [];
        foreach ($this->appliesTo as $id => $document) {
            if (isset($this->documents[$document])) {
                $updates[$id] = $document;
            } else {
                $this->except('unknown document', "line $id", "pays entry $document, which does not exist");
            }
        }
        $this->updateColumn('accounting_document_lines', 'applies_to_document_id', $updates);
    }

    /** Set one bigint column on many rows: [id => value]. */
    private function updateColumn(string $table, string $column, array $values): void
    {
        foreach (array_chunk($values, 1000, true) as $chunk) {
            if (DB::getDriverName() === 'pgsql') {
                $pairs = [];
                foreach ($chunk as $id => $value) {
                    $pairs[] = '(' . (int) $id . ', ' . (int) $value . ')';
                }
                DB::update("UPDATE $table AS t SET $column = v.value FROM (VALUES " . implode(', ', $pairs)
                    . ") AS v(id, value) WHERE t.id = v.id");
            } else {
                foreach ($chunk as $id => $value) {
                    DB::table($table)->where('id', $id)->update([$column => $value]);
                }
            }
        }
    }

    private array $appliesTo = [];

    private array $laterApplications = [];

    private function document($main): ?array
    {
        $journal = (int) $main->journal_id;
        $type = self::JOURNAL_TYPES[$journal] ?? null;
        if ($type === null) {
            $this->except('unknown journal', "entry {$main->id}", "journal $journal is not imported");
            return null;
        }
        $where = "entry {$main->id}";
        $contact = (int) $main->bill_acct_id;
        $contactType = $contact ? ($this->contactTypes[$contact] ?? null) : null;
        if ($contact && $contactType === null) {
            $this->except('unknown contact', $where, "contact $contact does not exist");
        }
        $clientId = null;
        $vendorId = null;
        $transferStore = null;
        if ($contactType === 'c') {
            $clientId = $this->clients[$contact] ?? null;
            if ($clientId === null && !isset($this->unlinked[$contact])) {
                $this->unlinked[$contact] = true;
                $this->except('customer not linked', "contact $contact", 'no Tasca client is linked to this PhreeBooks customer');
            }
        } elseif ($contactType === 'v') {
            $vendorId = $contact;
        } elseif ($contactType === 'b') {
            $transferStore = $this->store($contact, $where);
            if ($journal === 16) {
                $type = 'transfer';
            }
        }
        $period = $this->periods[(int) $main->period] ?? null;
        if ($period === null) {
            $this->except('unknown period', $where, "period {$main->period} does not exist");
        }
        $date = self::date($main->post_date);
        if ($date === null) {
            $this->except('no date', $where, 'the entry has no date');
        }
        $row = [
            'id' => (int) $main->id,
            'type' => $type,
            'number' => self::text($main->purchase_invoice_id),
            'reference' => self::text($main->purch_order_id),
            'document_date' => $date ?? '1970-01-01',
            'accounting_period_id' => $period,
            'due_date' => self::date($main->terminal_date),
            'closed' => $main->closed === '1',
            'closed_date' => self::date($main->closed_date),
            'description' => self::text($main->description),
            'notes' => self::text($main->note),
            'store_id' => $this->store($main->store_id, $where),
            'transfer_store_id' => $transferStore,
            'client_id' => $clientId,
            'vendor_id' => $vendorId,
            'phreebooks_contact_id' => $contact ?: null,
            'ledger_account_id' => $this->account($main->gl_acct_id, $where),
            'total' => Money::format(Money::cents((float) $main->total_amount)),
            'discount' => Money::format(Money::cents((float) $main->discount)),
            'freight' => Money::format(Money::cents((float) $main->freight)),
            'terms' => self::text($main->terms),
            'recurring_group' => (int) $main->recur_id ?: null,
            'waiting' => $main->waiting === '1',
            'printed' => (int) $main->printed,
            'phreebooks_journal_id' => $journal,
            'phreebooks_id' => (int) $main->id,
        ];
        foreach (['bill', 'ship'] as $p) {
            $row[$p . '_name'] = self::text($main->{$p . '_primary_name'});
            $row[$p . '_contact'] = self::text($main->{$p . '_contact'});
            $row[$p . '_address1'] = self::text($main->{$p . '_address1'});
            $row[$p . '_address2'] = self::text($main->{$p . '_address2'});
            $row[$p . '_city'] = self::text($main->{$p . '_city_town'});
            $row[$p . '_state'] = self::text($main->{$p . '_state_province'});
            $row[$p . '_zip'] = self::text($main->{$p . '_postal_code'});
            $row[$p . '_country'] = self::text($main->{$p . '_country_code'});
            $row[$p . '_phone'] = self::text($main->{$p . '_telephone1'});
            $row[$p . '_email'] = self::text($main->{$p . '_email'});
        }
        if ($date !== null && $period !== null && $this->periodDates($period, $date) === false) {
            $this->except('date outside its period', $where, "dated $date but in period {$main->period}");
        }
        return $row;
    }

    private array $periodRanges = [];

    private function periodDates($periodId, string $date): bool
    {
        if (!$this->periodRanges) {
            foreach (DB::table('accounting_periods')->get() as $p) {
                $this->periodRanges[$p->id] = [substr($p->start_date, 0, 10), substr($p->end_date, 0, 10)];
            }
        }
        [$start, $end] = $this->periodRanges[$periodId];
        return $date >= $start && $date <= $end;
    }

    /** The entry's lines, amounts in cents, with a rounding fix where cents don't balance. */
    private function lines($main, $items, array &$sourceLines): array
    {
        $journal = (int) $main->journal_id;
        $rows = [];
        $balance = 0;
        $rawBalance = 0.0;
        foreach ($items as $item) {
            $kind = self::LINE_KINDS[(string) $item->gl_type] ?? null;
            if ($kind === null) {
                $this->except('unknown line type', "line {$item->id}", "type '{$item->gl_type}'");
                $kind = (string) $item->gl_type;
            }
            $debit = Money::cents((float) $item->debit_amount);
            $credit = Money::cents((float) $item->credit_amount);
            $balance += $debit - $credit;
            $rawBalance += (float) $item->debit_amount - (float) $item->credit_amount;
            $sku = self::text($item->sku);
            $itemId = null;
            if ($sku !== null) {
                $itemId = $this->items[$sku] ?? null;
                if ($itemId === null) {
                    $this->except('unknown item', "line {$item->id}", "sku $sku does not exist");
                }
            }
            $account = $this->account($item->gl_account, "line {$item->id}");
            if ($account === null && ($debit || $credit) && in_array($journal, self::POSTING_JOURNALS, true)) {
                $this->except('amount without account', "line {$item->id}", Money::format($debit - $credit) . ' is not posted');
            }
            $ref = (int) $item->so_po_item_ref_id;
            $appliesTo = null;
            if ($ref > 0 && in_array($kind, ['payment', 'discount'], true)) {
                $appliesTo = $ref;
                $this->appliesTo[(int) $item->id] = $ref;
            } elseif ($ref > 0 && $kind === 'item') {
                $sourceLines[(int) $item->id] = $ref;
            }
            $rows[] = [
                'id' => (int) $item->id,
                'accounting_document_id' => (int) $main->id,
                'line_number' => (int) $item->item_cnt,
                'kind' => $kind,
                'inventory_item_id' => $itemId,
                'sku' => $sku,
                'quantity' => self::number($item->qty, 4),
                'description' => self::text($item->description),
                'debit' => Money::format($debit),
                'credit' => Money::format($credit),
                'ledger_account_id' => $account,
                'unit_price' => $item->full_price === null ? null : self::number($item->full_price, 4),
                'applies_to_document_id' => null, // set once all documents exist
                '_applies' => $appliesTo,
                'serial_number' => self::text($item->serialize_number),
                'project' => self::text($item->project_id),
                'purchase_package_quantity' => $item->purch_package_quantity === null ? null : self::number($item->purch_package_quantity, 4),
                'line_date' => self::date($item->date_1),
                'phreebooks_id' => (int) $item->id,
            ];
        }
        if ($balance !== 0 && in_array($journal, self::POSTING_JOURNALS, true) && $rows) {
            if (abs($rawBalance) < 0.005) {
                // Only rounding to cents unbalanced it: put the difference on the total line (or the largest).
                $target = null;
                foreach ($rows as $i => $row) {
                    if ($row['kind'] === 'total') {
                        $target = $i;
                    }
                }
                if ($target === null) {
                    $largest = -1;
                    foreach ($rows as $i => $row) {
                        $size = max(Money::cents($row['debit']), Money::cents($row['credit']));
                        if ($size > $largest) {
                            $largest = $size;
                            $target = $i;
                        }
                    }
                }
                $debit = Money::cents($rows[$target]['debit']);
                $credit = Money::cents($rows[$target]['credit']);
                if ($debit) {
                    $rows[$target]['debit'] = Money::format($debit - $balance);
                } else {
                    $rows[$target]['credit'] = Money::format($credit + $balance);
                }
                $this->except('rounding', "entry {$main->id}", 'amounts with fractions of a cent; '
                    . Money::format($balance) . " moved onto line {$rows[$target]['id']}");
            } else {
                $this->except('unbalanced', "entry {$main->id}", 'debits minus credits are ' . Money::format($balance)
                    . ' in PhreeBooks; imported as they are');
            }
        }
        return $rows;
    }

    private function ledgerLines($main, array $lines, $items): array
    {
        $reconciled = [];
        foreach ($items as $item) {
            $reconciled[(int) $item->id] = (int) $item->reconciled;
        }
        $rows = [];
        foreach ($lines as $line) {
            if ($line['ledger_account_id'] === null || (Money::cents($line['debit']) === 0 && Money::cents($line['credit']) === 0)) {
                continue;
            }
            $period = $reconciled[$line['id']] ?? 0;
            $rows[] = [
                'accounting_document_id' => $line['accounting_document_id'],
                'accounting_document_line_id' => $line['id'],
                'ledger_account_id' => $line['ledger_account_id'],
                'accounting_period_id' => $this->periods[(int) $main->period] ?? null,
                'entry_date' => self::date($main->post_date) ?? '1970-01-01',
                'debit' => $line['debit'],
                'credit' => $line['credit'],
                'description' => $line['description'],
                'reconciled_period_id' => $period > 0 ? ($this->periods[$period] ?? null) : null,
            ];
        }
        return array_values(array_filter($rows, function ($row) use ($main) {
            if ($row['accounting_period_id'] === null) {
                $this->except('not posted', "entry {$main->id}", 'its period does not exist');
                return false;
            }
            return true;
        }));
    }

    /**
     * Which invoices, bills and credits a receipt or payment settles. The amount is what
     * it takes off the document's balance; the discount line (taken or, when negative,
     * charged) is kept beside it.
     */
    private function applications($main, array $lines): array
    {
        $journal = (int) $main->journal_id;
        if (!in_array($journal, [18, 20, 30], true)) {
            return [];
        }
        $sign = $journal === 18 ? -1 : 1; // receipts credit receivables; payments debit payables
        $byDocument = [];
        foreach ($lines as $line) {
            if ($line['_applies'] === null) {
                continue;
            }
            $net = Money::cents($line['debit']) - Money::cents($line['credit']);
            $key = $line['_applies'];
            $byDocument[$key] = $byDocument[$key] ?? ['amount' => 0, 'discount' => 0];
            if ($line['kind'] === 'payment') {
                $byDocument[$key]['amount'] += $sign * $net;
            } else {
                $byDocument[$key]['discount'] -= $sign * $net;
            }
        }
        $rows = [];
        foreach ($byDocument as $applied => $sums) {
            $rows[] = [
                'payment_document_id' => (int) $main->id,
                'applied_document_id' => $applied,
                'amount' => Money::format($sums['amount']),
                'discount' => Money::format($sums['discount']),
            ];
        }
        return $rows;
    }

    private function importReconciliations(): void
    {
        $insert = [];
        foreach ($this->pb->table('reconciliation')->orderBy('id')->get() as $row) {
            $account = $this->account($row->gl_account, "reconciliation {$row->id}");
            $period = $this->periods[(int) $row->period] ?? null;
            if ($account === null || $period === null) {
                $this->except('not imported', "reconciliation {$row->id}", 'unknown account or period');
                continue;
            }
            $insert[] = [
                'id' => (int) $row->id,
                'ledger_account_id' => $account,
                'accounting_period_id' => $period,
                'statement_balance' => Money::format(Money::cents((float) $row->statement_balance)),
                'phreebooks_id' => (int) $row->id,
            ];
        }
        $this->insert('bank_reconciliations', $insert);
        $this->say(count($insert) . ' bank reconciliations');
    }

    private function importLayers(): void
    {
        $insert = [];
        $layers = [];
        foreach ($this->pb->table('inventory_history')->orderBy('id')->get() as $row) {
            $where = "inventory_history {$row->id}";
            $item = $this->items[$row->sku] ?? null;
            $store = $this->store($row->store_id, $where);
            if ($item === null || $store === null || !isset($this->documents[(int) $row->ref_id])) {
                $this->except('stock layer not imported', $where, "sku {$row->sku}, entry {$row->ref_id}: unknown item, store or entry");
                continue;
            }
            $insert[] = [
                'id' => (int) $row->id,
                'inventory_item_id' => $item,
                'store_id' => $store,
                'accounting_document_id' => (int) $row->ref_id,
                'received_on' => self::date($row->post_date) ?? '1970-01-01',
                'quantity' => self::number($row->qty, 4),
                'remaining' => self::number($row->remaining, 4),
                'unit_cost' => self::number($row->unit_cost, 6),
                'phreebooks_id' => (int) $row->id,
            ];
            $layers[(int) $row->id] = true;
        }
        $this->insert('inventory_layers', $insert);

        $insert = [];
        foreach ($this->pb->table('inventory_cogs_usage')->orderBy('id')->get() as $row) {
            if (!isset($layers[(int) $row->inventory_history_id]) || !isset($this->documents[(int) $row->journal_main_id])) {
                $this->except('stock use not imported', "inventory_cogs_usage {$row->id}", 'unknown layer or entry');
                continue;
            }
            $insert[] = [
                'id' => (int) $row->id,
                'inventory_layer_id' => (int) $row->inventory_history_id,
                'accounting_document_id' => (int) $row->journal_main_id,
                'quantity' => self::number($row->qty, 4),
                'phreebooks_id' => (int) $row->id,
            ];
        }
        $this->insert('inventory_layer_uses', $insert);

        $insert = [];
        foreach ($this->pb->table('inventory_cogs_owed')->orderBy('id')->get() as $row) {
            $where = "inventory_cogs_owed {$row->id}";
            $item = $this->items[$row->sku] ?? null;
            $store = $this->store($row->store_id, $where);
            if ($item === null || $store === null || !isset($this->documents[(int) $row->journal_main_id])) {
                $this->except('stock shortfall not imported', $where, "sku {$row->sku}: unknown item, store or entry");
                continue;
            }
            $insert[] = [
                'id' => (int) $row->id,
                'inventory_item_id' => $item,
                'store_id' => $store,
                'accounting_document_id' => (int) $row->journal_main_id,
                'quantity' => self::number($row->qty, 4),
                'used_on' => self::date($row->post_date) ?? '1970-01-01',
                'phreebooks_id' => (int) $row->id,
            ];
        }
        $this->insert('inventory_shortfalls', $insert);
        $this->say(count($layers) . ' stock layers');
    }

    private function moveSequences(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach (self::KEPT_IDS as $table) {
            // Never move a sequence back: ids handed out before must not come round again.
            DB::statement("SELECT setval(pg_get_serial_sequence('$table', 'id'), GREATEST(
                (SELECT COALESCE(MAX(id), 1) FROM $table),
                (SELECT last_value FROM " . DB::selectOne("SELECT pg_get_serial_sequence('$table', 'id') AS s")->s . ')))');
        }
    }
}
