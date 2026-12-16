<?php

use App\Client;
use App\Contact;
use App\Property;
use Illuminate\Support\Facades\DB;

// "Update Phree Books" on a client looked up the billing address by the property's
// address id instead of the customer's id, so it changed nothing or, when the two
// numbers happened to match, replaced another customer's billing address. Properties
// were updated as type 'cm' but created as 'cs', so their changes never arrived.
// PhreeBooks is replaced by an in-memory database here.
class PhreeBooksUpdateAddressTest extends TestCase
{
    private $phreebooks;

    public function setUp(): void
    {
        parent::setUp();
        config(['database.connections.phreebooks' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('phreebooks');
        $this->phreebooks = DB::connection('phreebooks');
        $this->phreebooks->getPdo()->sqliteCreateFunction('CURDATE', function () { return date('Y-m-d'); }, 0);
        $this->phreebooks->statement('CREATE TABLE contacts (id INTEGER PRIMARY KEY, type, contacts_level, short_name, inactive,
            contact_first, contact_last, gl_type_account, dept_rep_id, first_date, last_update)');
        $this->phreebooks->statement('CREATE TABLE address_book (address_id INTEGER PRIMARY KEY, ref_id, type, primary_name, contact,
            address1, address2, city_town, state_province, postal_code, country_code,
            telephone1, telephone2, telephone3, telephone4, email)');
    }

    public function tearDown(): void
    {
        DB::purge('phreebooks');
        parent::tearDown();
    }

    private function address($address_id, $ref_id, $type, $primary_name)
    {
        $this->phreebooks->table('address_book')->insert([
            'address_id' => $address_id, 'ref_id' => $ref_id, 'type' => $type,
            'primary_name' => $primary_name, 'address1' => 'Old address',
        ]);
    }

    private function addressBook($address_id)
    {
        return $this->phreebooks->table('address_book')->where('address_id', $address_id)->first();
    }

    // PhreeBooks customer 100, whose main property is address_book row 200.
    private function createClient($name)
    {
        $contact = Contact::factory()->create(['name' => 'Jane Billing', 'phreebooks_id' => null]);
        $client = Client::factory()->create(['name' => $name, 'billing_contact_id' => $contact->id, 'phreebooks_id' => 100]);
        $property = Property::factory()->create([
            'name' => 'Shop', 'client_id' => $client->id, 'phreebooks_id' => 200, 'address1' => '1 New Street', 'city' => 'Logan',
        ]);
        $client->update(['main_mailing_property_id' => $property->id]);
        $this->phreebooks->table('contacts')->insert(['id' => 100, 'type' => 'c', 'short_name' => 'Old name']);
        return $client;
    }

    public function testUpdateClientChangesItsOwnBillingAddressOnly()
    {
        $client = $this->createClient('Acme');
        $this->address(300, 100, 'cm', 'Acme Accounts Payable');
        $this->address(200, 100, 'cs', 'Shop');
        // Another customer, whose id is the same number as the property's address id.
        $this->address(400, 200, 'cm', 'Other customer');
        $other = $this->addressBook(400);

        $this->actingAs($this->getAdminUser())->put('/phree_books/client/' . $client->id)->seeStatusCode(200);

        $this->assertEquals($other, $this->addressBook(400));
        $billing = $this->addressBook(300);
        $this->assertEquals('1 New Street', $billing->address1);
        $this->assertEquals('Logan', $billing->city_town);
        $this->assertEquals('Jane Billing', $billing->contact);
        $this->assertEquals('1 New Street', $this->addressBook(200)->address1);
    }

    // Names on invoices are set in PhreeBooks and often differ from Tasca's. A client
    // linked with "Find" has its main property linked to the billing address itself.
    public function testUpdateClientKeepsTheBillingName()
    {
        $client = $this->createClient('Acme');
        $this->address(200, 100, 'cm', 'Acme Accounts Payable');

        $this->actingAs($this->getAdminUser())->put('/phree_books/client/' . $client->id)->seeStatusCode(200);

        $billing = $this->addressBook(200);
        $this->assertEquals('Acme Accounts Payable', $billing->primary_name);
        $this->assertEquals('1 New Street', $billing->address1);
    }

    public function testUpdatePropertyChangesItsAddress()
    {
        $client = $this->createClient('Acme');
        $this->address(200, 100, 'cs', 'Old shop');

        $this->actingAs($this->getAdminUser())
            ->put('/phree_books/property/' . $client->main_mailing_property_id)->seeStatusCode(200);

        $this->assertEquals('Shop', $this->addressBook(200)->primary_name);
        $this->assertEquals('1 New Street', $this->addressBook(200)->address1);
    }
}
