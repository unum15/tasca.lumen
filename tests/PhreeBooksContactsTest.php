<?php

use App\Client;
use App\Contact;
use Illuminate\Support\Facades\DB;

// The PhreeBooks contacts page links a person to their client's page, so it needs the
// matched contact's clients. PhreeBooks is replaced by an in-memory database here.
class PhreeBooksContactsTest extends TestCase
{
    public function tearDown(): void
    {
        DB::purge('phreebooks');
        parent::tearDown();
    }

    public function testMatchedContactsComeWithTheirClients()
    {
        config(['database.connections.phreebooks' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('phreebooks');
        $client_key = Client::max('phreebooks_id') + 1001;
        $contact_key = Contact::max('phreebooks_id') + 1002;
        $phreebooks = DB::connection('phreebooks');
        $phreebooks->statement('CREATE TABLE contacts (id INTEGER PRIMARY KEY, type, short_name)');
        $phreebooks->table('contacts')->insert([
            ['id' => $client_key, 'type' => 'c', 'short_name' => 'Acme'],
            ['id' => $contact_key, 'type' => 'i', 'short_name' => 'Jane'],
        ]);
        $client = Client::factory()->create(['phreebooks_id' => $client_key]);
        $contact = Contact::factory()->create(['phreebooks_id' => $contact_key]);
        $contact->clients()->attach($client, ['contact_type_id' => App\ContactType::factory()->create()->id]);

        $response = $this->actingAs($this->getAdminUser())->get('/phree_books/contacts');
        $response->seeStatusCode(200);
        $rows = array_column(json_decode($response->getContent(), true), 'tasca', 'id');
        $this->assertSame($client->id, $rows[$client_key]['id']);
        $this->assertSame($contact->id, $rows[$contact_key]['id']);
        $this->assertSame([$client->id], array_column($rows[$contact_key]['clients'], 'id'));
    }
}
