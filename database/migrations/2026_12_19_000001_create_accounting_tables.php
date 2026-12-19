<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateAccountingTables extends Migration
{
    /**
     * The books, replacing PhreeBooks (PHREEBOOKS_PLAN.md, step 1).
     *
     * Documents (what people enter) are kept apart from ledger lines (debits and credits,
     * written only by App\Accounting\PostingService or the PhreeBooks import). Money is
     * numeric with 2 decimals; quantities 4; unit costs 6. Every row that came from
     * PhreeBooks keeps its PhreeBooks id.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('number', 15)->unique();
            $table->string('name');
            // cash, receivables, inventory, other_current_assets, fixed_assets,
            // accumulated_depreciation, other_assets, payables, other_current_liabilities,
            // long_term_liabilities, income, cost_of_sales, expenses, equity,
            // equity_closing, retained_earnings
            $table->string('type', 30);
            $table->bigInteger('parent_id')->nullable();
            $table->boolean('heading_only')->default(false);
            $table->boolean('inactive')->default(false);
            $table->string('phreebooks_id', 15)->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->foreign('parent_id')->references('id')->on('ledger_accounts')->nullOnDelete();
        });

        Schema::create('accounting_periods', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->integer('number')->unique();
            $table->integer('fiscal_year');
            $table->date('start_date')->unique();
            $table->date('end_date');
            $table->timestamp('locked_at')->nullable();
            $table->integer('phreebooks_id')->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
        });

        Schema::create('stores', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->boolean('inactive')->default(false);
            $table->integer('phreebooks_id')->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
        });

        Schema::create('vendors', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->string('code')->nullable(); // PhreeBooks' short "vendor ID"
            $table->string('contact_name')->nullable();
            $table->string('address1')->nullable();
            $table->string('address2')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('zip')->nullable();
            $table->string('country')->nullable();
            $table->string('phone1')->nullable();
            $table->string('phone2')->nullable();
            $table->string('phone3')->nullable();
            $table->string('email')->nullable();
            $table->string('website')->nullable();
            $table->string('account_number')->nullable();
            $table->string('terms')->nullable();
            $table->bigInteger('default_ledger_account_id')->nullable();
            $table->boolean('inactive')->default(false);
            $table->text('notes')->nullable();
            $table->date('first_date')->nullable();
            $table->integer('phreebooks_id')->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->foreign('default_ledger_account_id')->references('id')->on('ledger_accounts');
        });

        Schema::create('inventory_items', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('sku', 128)->unique();
            // stock, non_stock, labor, service, flat_rate_service, charge, activity,
            // description, assembly, master_stock, master_item, serialized
            $table->string('type', 20);
            $table->string('description')->nullable();
            $table->string('purchase_description')->nullable();
            $table->string('sales_description')->nullable();
            $table->bigInteger('sales_account_id')->nullable();
            $table->bigInteger('inventory_account_id')->nullable();
            $table->bigInteger('cost_account_id')->nullable();
            $table->string('cost_method', 10)->nullable(); // fifo, lifo, average
            $table->decimal('cost', 16, 6)->default(0);
            $table->decimal('price', 14, 4)->default(0);
            $table->string('category')->nullable();
            $table->string('manufacturer')->nullable();
            $table->string('mpn')->nullable();
            $table->string('upc')->nullable();
            $table->decimal('minimum_stock', 14, 4)->default(0);
            $table->decimal('reorder_quantity', 14, 4)->default(0);
            $table->bigInteger('vendor_id')->nullable();
            $table->integer('lead_time')->nullable();
            $table->boolean('inactive')->default(false);
            $table->text('notes')->nullable();
            $table->integer('phreebooks_id')->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->foreign('sales_account_id')->references('id')->on('ledger_accounts');
            $table->foreign('inventory_account_id')->references('id')->on('ledger_accounts');
            $table->foreign('cost_account_id')->references('id')->on('ledger_accounts');
            $table->foreign('vendor_id')->references('id')->on('vendors')->nullOnDelete();
        });

        Schema::create('inventory_item_stores', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->bigInteger('inventory_item_id');
            $table->bigInteger('store_id');
            $table->string('location')->nullable();
            $table->decimal('minimum', 14, 4)->default(0);
            $table->decimal('maximum', 14, 4)->default(0);
            $table->date('counted_on')->nullable();
            $table->integer('phreebooks_id')->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->foreign('inventory_item_id')->references('id')->on('inventory_items')->onDelete('cascade');
            $table->foreign('store_id')->references('id')->on('stores');
        });

        Schema::create('inventory_item_vendors', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->bigInteger('inventory_item_id');
            $table->bigInteger('vendor_id')->nullable();
            $table->string('vendor_part_number')->nullable();
            $table->string('description')->nullable();
            $table->decimal('package_quantity', 14, 4)->default(1);
            $table->decimal('cost', 16, 6)->default(0);
            $table->integer('phreebooks_id')->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->foreign('inventory_item_id')->references('id')->on('inventory_items')->onDelete('cascade');
            $table->foreign('vendor_id')->references('id')->on('vendors')->nullOnDelete();
        });

        Schema::create('accounting_documents', function (Blueprint $table) {
            $table->bigIncrements('id');
            // journal_entry, vendor_quote, purchase_order, bill, vendor_credit, quote,
            // sales_order, invoice, customer_credit, adjustment, transfer, receipt, payment
            $table->string('type', 20)->index();
            $table->string('number')->nullable()->index();
            $table->string('reference')->nullable(); // the customer's PO or the vendor's invoice number
            $table->date('document_date')->index();
            $table->bigInteger('accounting_period_id')->nullable();
            $table->date('due_date')->nullable();
            $table->boolean('closed')->default(false);
            $table->date('closed_date')->nullable();
            $table->string('description')->nullable();
            $table->text('notes')->nullable();
            $table->bigInteger('store_id')->nullable();
            $table->bigInteger('transfer_store_id')->nullable();
            $table->integer('client_id')->nullable()->index();
            $table->integer('property_id')->nullable();
            $table->integer('order_id')->nullable();
            $table->bigInteger('vendor_id')->nullable()->index();
            // The PhreeBooks customer or vendor, also when no Tasca client is linked to it yet.
            $table->integer('phreebooks_contact_id')->nullable()->index();
            // Receivables, payables or the bank/card account the document posts against.
            $table->bigInteger('ledger_account_id')->nullable();
            $table->decimal('total', 14, 2)->default(0);
            $table->decimal('discount', 14, 2)->default(0);
            $table->decimal('freight', 14, 2)->default(0);
            $table->string('terms')->nullable();
            $table->bigInteger('source_document_id')->nullable();
            $table->integer('recurring_group')->nullable();
            $table->boolean('waiting')->default(false);
            $table->integer('printed')->default(0);
            foreach (['bill', 'ship'] as $prefix) {
                $table->string($prefix . '_name')->nullable();
                $table->string($prefix . '_contact')->nullable();
                $table->string($prefix . '_address1')->nullable();
                $table->string($prefix . '_address2')->nullable();
                $table->string($prefix . '_city')->nullable();
                $table->string($prefix . '_state')->nullable();
                $table->string($prefix . '_zip')->nullable();
                $table->string($prefix . '_country')->nullable();
                $table->string($prefix . '_phone')->nullable();
                $table->string($prefix . '_email')->nullable();
            }
            $table->integer('phreebooks_journal_id')->nullable();
            $table->integer('phreebooks_id')->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->foreign('accounting_period_id')->references('id')->on('accounting_periods');
            $table->foreign('store_id')->references('id')->on('stores');
            $table->foreign('transfer_store_id')->references('id')->on('stores');
            $table->foreign('client_id')->references('id')->on('clients');
            $table->foreign('property_id')->references('id')->on('properties')->nullOnDelete();
            $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
            $table->foreign('vendor_id')->references('id')->on('vendors');
            $table->foreign('ledger_account_id')->references('id')->on('ledger_accounts');
            $table->foreign('source_document_id')->references('id')->on('accounting_documents')->nullOnDelete();
        });

        Schema::create('accounting_document_lines', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->bigInteger('accounting_document_id');
            $table->integer('line_number')->default(0);
            // item, total, discount, freight, cost, payment, journal
            $table->string('kind', 20);
            $table->bigInteger('inventory_item_id')->nullable();
            $table->string('sku', 128)->nullable();
            $table->decimal('quantity', 14, 4)->default(0);
            $table->text('description')->nullable();
            $table->decimal('debit', 14, 2)->default(0);
            $table->decimal('credit', 14, 2)->default(0);
            $table->bigInteger('ledger_account_id')->nullable();
            $table->decimal('unit_price', 14, 4)->nullable();
            // The purchase or sales order line this line fills.
            $table->bigInteger('source_line_id')->nullable();
            // The invoice, bill or credit a payment line pays.
            $table->bigInteger('applies_to_document_id')->nullable()->index();
            $table->string('serial_number')->nullable();
            $table->string('project')->nullable();
            $table->decimal('purchase_package_quantity', 14, 4)->nullable();
            $table->date('line_date')->nullable();
            $table->integer('phreebooks_id')->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->foreign('accounting_document_id')->references('id')->on('accounting_documents')->onDelete('cascade');
            $table->foreign('inventory_item_id')->references('id')->on('inventory_items');
            $table->foreign('ledger_account_id')->references('id')->on('ledger_accounts');
            $table->foreign('source_line_id')->references('id')->on('accounting_document_lines')->nullOnDelete();
            $table->foreign('applies_to_document_id')->references('id')->on('accounting_documents');
            $table->index('accounting_document_id');
        });

        Schema::create('ledger_lines', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->bigInteger('accounting_document_id');
            $table->bigInteger('accounting_document_line_id')->nullable();
            $table->bigInteger('ledger_account_id');
            $table->bigInteger('accounting_period_id');
            $table->date('entry_date');
            $table->decimal('debit', 14, 2)->default(0);
            $table->decimal('credit', 14, 2)->default(0);
            $table->text('description')->nullable();
            // Bank reconciliation: the period whose statement cleared this line.
            $table->bigInteger('reconciled_period_id')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->foreign('accounting_document_id')->references('id')->on('accounting_documents')->onDelete('cascade');
            $table->foreign('accounting_document_line_id')->references('id')->on('accounting_document_lines')->nullOnDelete();
            $table->foreign('ledger_account_id')->references('id')->on('ledger_accounts');
            $table->foreign('accounting_period_id')->references('id')->on('accounting_periods');
            $table->foreign('reconciled_period_id')->references('id')->on('accounting_periods');
            $table->index(['ledger_account_id', 'accounting_period_id']);
            $table->index('accounting_document_id');
        });

        Schema::create('payment_applications', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->bigInteger('payment_document_id');
            $table->bigInteger('applied_document_id');
            $table->decimal('amount', 14, 2);
            $table->decimal('discount', 14, 2)->default(0);
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->foreign('payment_document_id')->references('id')->on('accounting_documents')->onDelete('cascade');
            $table->foreign('applied_document_id')->references('id')->on('accounting_documents');
            $table->index('payment_document_id');
            $table->index('applied_document_id');
        });

        Schema::create('bank_reconciliations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->bigInteger('ledger_account_id');
            $table->bigInteger('accounting_period_id');
            $table->decimal('statement_balance', 14, 2);
            $table->integer('phreebooks_id')->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->foreign('ledger_account_id')->references('id')->on('ledger_accounts');
            $table->foreign('accounting_period_id')->references('id')->on('accounting_periods');
            $table->unique(['ledger_account_id', 'accounting_period_id']);
        });

        // FIFO: one layer per receipt of an item into a store; sales use the oldest first.
        Schema::create('inventory_layers', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->bigInteger('inventory_item_id');
            $table->bigInteger('store_id');
            $table->bigInteger('accounting_document_id');
            $table->date('received_on');
            $table->decimal('quantity', 14, 4);
            $table->decimal('remaining', 14, 4);
            $table->decimal('unit_cost', 16, 6);
            $table->integer('phreebooks_id')->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->foreign('inventory_item_id')->references('id')->on('inventory_items');
            $table->foreign('store_id')->references('id')->on('stores');
            $table->foreign('accounting_document_id')->references('id')->on('accounting_documents')->onDelete('cascade');
            $table->index(['inventory_item_id', 'store_id', 'received_on']);
        });

        Schema::create('inventory_layer_uses', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->bigInteger('inventory_layer_id');
            $table->bigInteger('accounting_document_id');
            $table->decimal('quantity', 14, 4);
            $table->integer('phreebooks_id')->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->foreign('inventory_layer_id')->references('id')->on('inventory_layers')->onDelete('cascade');
            $table->foreign('accounting_document_id')->references('id')->on('accounting_documents')->onDelete('cascade');
            $table->index('accounting_document_id');
        });

        // Stock sold or used before it was received (negative stock), still to be costed.
        Schema::create('inventory_shortfalls', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->bigInteger('inventory_item_id');
            $table->bigInteger('store_id');
            $table->bigInteger('accounting_document_id');
            $table->decimal('quantity', 14, 4);
            $table->date('used_on');
            $table->integer('phreebooks_id')->nullable()->unique();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->useCurrent();
            $table->foreign('inventory_item_id')->references('id')->on('inventory_items');
            $table->foreign('store_id')->references('id')->on('stores');
            $table->foreign('accounting_document_id')->references('id')->on('accounting_documents')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        foreach ([
            'inventory_shortfalls', 'inventory_layer_uses', 'inventory_layers', 'bank_reconciliations',
            'payment_applications', 'ledger_lines', 'accounting_document_lines', 'accounting_documents',
            'inventory_item_vendors', 'inventory_item_stores', 'inventory_items', 'vendors', 'stores',
            'accounting_periods', 'ledger_accounts',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
}
