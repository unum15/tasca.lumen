<?php

namespace Database\Seeders;

use App\BackflowAssembly;
use App\BackflowModel;
use App\BackflowTest;
use App\BackflowTestReport;
use App\Client;
use App\Contact;
use App\LaborType;
use App\Permission;
use App\Property;
use App\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Data for the tasca.vuejs end-to-end (Cypress) tests.
 *
 * Only runs against the tasca_e2e database, after a fresh `artisan migrate`:
 *   DB_DATABASE=tasca_e2e php artisan db:seed --class=E2eSeeder --force
 * tasca.vuejs/tests/e2e/run.sh does this for you.
 *
 * Login: admin@example.com / adminpass
 */
class E2eSeeder extends Seeder
{
    const DATABASE = 'tasca_e2e';

    public function run()
    {
        $database = DB::selectOne('select current_database() as d')->d;
        if ($database !== self::DATABASE) {
            throw new RuntimeException("E2eSeeder refuses to seed '$database' (expected " . self::DATABASE . ')');
        }

        $this->admin();
        $this->fixedReferenceRows();
        $this->lookupTables();
        $this->laborLookups();
        $this->settings();
        $this->backflows();
    }

    private function admin()
    {
        $this->call(ContactsAdminSeeder::class);
        $admin = Contact::where('login', 'admin@example.com')->firstOrFail();

        $role = Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin']);
        foreach (['edit-settings', 'edit-clients', 'edit-crews', 'view-clients', 'view-accounting'] as $name) {
            $permission = Permission::firstOrCreate(['name' => $name], ['display_name' => $name]);
            if (!$role->permissions()->where('name', $name)->exists()) {
                $role->permissions()->attach($permission);
            }
        }
        if (!$admin->roles()->where('name', 'admin')->exists()) {
            $admin->roles()->attach($role);
        }
    }

    // Reference rows the code refers to by id (e.g. order_status_type_id == 1).
    private function fixedReferenceRows()
    {
        $fixed = [
            'order_status_types' => [1 => 'Service Order', 2 => 'Pending Work Order', 3 => 'Work Order'],
            'property_types' => [1 => 'Home', 2 => 'Office', 3 => 'Shop', 4 => 'Store', 5 => 'Rental', 6 => 'Apartments'],
            'irrigation_water_types' => [1 => 'Culinary', 2 => 'Secondary', 3 => 'Dual', 4 => 'Well'],
            // The test report PDF/HTML code switches on these names.
            'backflow_super_types' => [1 => 'RP', 2 => 'DC', 3 => 'PVB'],
        ];
        foreach ($fixed as $table => $rows) {
            $hasSortOrder = Schema::hasColumn($table, 'sort_order');
            foreach ($rows as $id => $name) {
                DB::table($table)->insertOrIgnore(
                    ['id' => $id, 'name' => $name] + ($hasSortOrder ? ['sort_order' => $id] : [])
                );
            }
            DB::statement("select setval(pg_get_serial_sequence('$table', 'id'), (select max(id) from $table))");
        }

        // One backflow type per super type (backflow_types needs backflow_super_type_id).
        foreach ([1 => 'RP', 2 => 'DC', 3 => 'PVB'] as $id => $name) {
            DB::table('backflow_types')->insertOrIgnore(
                ['id' => $id, 'name' => $name, 'backflow_super_type_id' => $id, 'sort_order' => $id]
            );
        }
        DB::statement("select setval(pg_get_serial_sequence('backflow_types', 'id'), (select max(id) from backflow_types))");

        foreach (['Non Billing', 'Billing'] as $name) {
            LaborType::firstOrCreate(['name' => $name]);
        }
    }

    // Other lookup tables used by the forms' drop-downs: two factory rows each, if empty.
    private function lookupTables()
    {
        $models = [
            'ClientType', 'ContactType', 'EmailType', 'PhoneNumberType', 'PropertyType',
            'OrderStatusType', 'OrderStatus', 'OrderPriority', 'OrderCategory', 'OrderType', 'OrderAction',
            'TaskType', 'TaskStatus', 'TaskAction',
            'LaborType', 'LaborActivity',
            'AssetType', 'AssetUnit', 'AssetTimeUnit', 'AssetUsageType', 'AssetServiceType',
            'BackflowManufacturer', 'BackflowSize', 'BackflowSuperType', 'BackflowType', 'BackflowWaterSystem',
            'IrrigationWaterType',
        ];
        foreach ($models as $model) {
            $class = "App\\$model";
            try {
                if ($class::count() === 0) {
                    $class::factory()->count(2)->create();
                }
            } catch (Throwable $e) {
                $this->command->warn("Could not seed $model: " . strtok($e->getMessage(), "\n"));
            }
        }
    }

    // Crews, appointment statuses, and per-labor-type assignments/statuses/actions,
    // so every drop-down on the Quick Client form has something to pick.
    private function laborLookups()
    {
        foreach (['crews' => 'E2E Crew', 'appointment_statuses' => 'E2E Appointment Status'] as $table => $prefix) {
            if (DB::table($table)->count() === 0) {
                foreach ([1, 2] as $n) {
                    DB::table($table)->insert(['name' => "$prefix $n", 'sort_order' => $n]);
                }
            }
        }

        foreach (DB::table('labor_types')->pluck('name', 'id') as $laborTypeId => $laborTypeName) {
            if (!DB::table('labor_assignments')->where('labor_type_id', $laborTypeId)->exists()) {
                foreach ([1, 2] as $n) {
                    DB::table('labor_assignments')->insert([
                        'name' => "$laborTypeName Assignment $n",
                        'labor_type_id' => $laborTypeId,
                        'sort_order' => $n,
                    ]);
                }
            }
            foreach (['task_status' => 'task_statuses', 'task_action' => 'task_actions'] as $single => $table) {
                foreach (DB::table($table)->orderBy('id')->pluck('id') as $sort => $id) {
                    DB::table("labor_type_$single")->insertOrIgnore([
                        'labor_type_id' => $laborTypeId,
                        "{$single}_id" => $id,
                        'sort_order' => (string) ($sort + 1),
                    ]);
                }
            }
        }
    }

    private function settings()
    {
        // The login page shows the operating company's name.
        $company = Client::factory()->create(['name' => 'E2E Operating Company']);
        $this->setting('operating_company_client_id', $company->id);

        // An employee, for the Timecard's Employee list (the operating company's contacts).
        $employee = Contact::factory()->create(['name' => 'E2E Employee']);
        $employee->clients()->attach($company->id, ['contact_type_id' => DB::table('contact_types')->min('id')]);

        // Defaults the forms pre-select: default_<table>_id -> first row of that table.
        $defaults = [
            'activity_level', 'client_type', 'contact_method', 'contact_type', 'email_type',
            'phone_number_type', 'property_type', 'order_action', 'order_category',
            'order_priority', 'order_status', 'order_type', 'labor_type', 'labor_activity',
        ];
        foreach ($defaults as $table) {
            $id = DB::table(Str::plural($table))->min('id');
            if ($id !== null) {
                $this->setting("default_{$table}_id", $id);
            }
        }
        // The default activity level must also be the first by sort order: properties
        // above the first level count as inactive and the client and Quick Order pages
        // hide them. Factories give levels a random sort order (1-9), so a new client's
        // property was sometimes hidden and the e2e tests could not find it.
        $level = DB::table('activity_levels')->min('id');
        if ($level !== null) {
            DB::table('activity_levels')->where('id', $level)->update(['sort_order' => 0]);
        }
    }

    // A client with a backflow assembly and a passed test report, for the backflow
    // PDF/HTML e2e tests; turns on the client page's Backflows tab.
    private function backflows()
    {
        $first = function ($table) {
            return DB::table($table)->min('id');
        };
        $client = Client::factory()->create(['name' => 'E2E Backflow Client']);
        $property = Property::factory()->create([
            'client_id' => $client->id,
            'name' => 'E2E Backflow Property',
            'activity_level_id' => $first('activity_levels'),
            'property_type_id' => $first('property_types'),
        ]);
        $model = BackflowModel::factory()->create([
            'backflow_manufacturer_id' => $first('backflow_manufacturers'),
            'backflow_type_id' => $first('backflow_types'),
        ]);
        $assembly = BackflowAssembly::factory()->create([
            'property_id' => $property->id,
            'backflow_type_id' => $first('backflow_types'),
            'backflow_water_system_id' => $first('backflow_water_systems'),
            'backflow_size_id' => $first('backflow_sizes'),
            'backflow_manufacturer_id' => $first('backflow_manufacturers'),
            'backflow_model_id' => $model->id,
            'serial_number' => 'E2E-SN-1',
            'placement' => 'Front yard',
            'use' => 'Irrigation',
        ]);
        $report = BackflowTestReport::factory()->create([
            'backflow_assembly_id' => $assembly->id,
            'report_date' => date('Y-m-d'), // the report page lists the last 30 days
        ]);
        BackflowTest::factory()->create([
            'backflow_test_report_id' => $report->id,
            'passed' => true,
            'tested_on' => date('Y-m-d'),
        ]);
        // A property whose only assembly has just an old (90-day) report: the test
        // report page lists the last 30 days, so it has nothing to print.
        $oldProperty = Property::factory()->create([
            'client_id' => $client->id,
            'name' => 'E2E Old Backflow Property',
            'activity_level_id' => $first('activity_levels'),
            'property_type_id' => $first('property_types'),
        ]);
        $oldAssembly = BackflowAssembly::factory()->create([
            'property_id' => $oldProperty->id,
            'backflow_type_id' => $first('backflow_types'),
            'backflow_size_id' => $first('backflow_sizes'),
            'backflow_manufacturer_id' => $first('backflow_manufacturers'),
            'backflow_model_id' => $model->id,
            'serial_number' => 'E2E-SN-OLD',
            'placement' => 'Back yard',
            'use' => 'Irrigation',
        ]);
        BackflowTestReport::factory()->create([
            'backflow_assembly_id' => $oldAssembly->id,
            'report_date' => date('Y-m-d', strtotime('-90 days')),
        ]);
        $this->setting('backflows', 'true');
    }

        private function setting($name, $value)
    {
        DB::table('settings')->updateOrInsert(['name' => $name], ['value' => (string) $value]);
    }
}
