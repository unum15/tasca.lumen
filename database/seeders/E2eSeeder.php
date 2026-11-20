<?php

namespace Database\Seeders;

use App\Client;
use App\Contact;
use App\LaborType;
use App\Permission;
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
    }

    private function admin()
    {
        $this->call(ContactsAdminSeeder::class);
        $admin = Contact::where('login', 'admin@example.com')->firstOrFail();

        $role = Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin']);
        foreach (['edit-settings', 'edit-clients', 'edit-crews', 'view-clients'] as $name) {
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
    }

    private function setting($name, $value)
    {
        DB::table('settings')->updateOrInsert(['name' => $name], ['value' => (string) $value]);
    }
}
