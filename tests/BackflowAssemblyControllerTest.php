<?php

use App\BackflowAssembly;

class BackflowAssemblyControllerTest extends TestCase
{

    public function testIndex()
    {
        $items = BackflowAssembly::factory(2)->create();
        $response = $this->actingAs($this->getAdminUser())->get('/backflow_assemblies');
        $response->seeStatusCode(200);
        $this->seeJson($items[0]->toArray());
        $this->seeJson($items[1]->toArray());
    }

    public function testIndexByTestDateKeepsTheAssemblysUnit()
    {
        // The by-date join selects orders.* too; orders.property_unit_id must
        // not replace the assembly's own unit (#19).
        $unit = \App\PropertyUnit::factory()->create();
        $item = BackflowAssembly::factory()->create([
            'property_id' => $unit->property_id,
            'property_unit_id' => $unit->id,
        ]);
        $appointment = \App\Appointment::factory()->create(['date' => '2026-12-14']);
        $appointment->task->order->properties()->attach($unit->property_id);

        $response = $this->actingAs($this->getAdminUser())->get('/backflow_assemblies?active=1&test_date=2026-12-14&includes=property_unit');
        $response->seeStatusCode(200);
        $data = json_decode($response->getContent(), true)['data'];
        $rows = array_values(array_filter($data, fn ($row) => $row['id'] == $item->id));
        $this->assertCount(1, $rows);
        $this->assertEquals($unit->id, $rows[0]['property_unit_id']);
        $this->assertEquals($unit->name, $rows[0]['property_unit']['name']);
    }

    public function testCreate()
    {
        $item = BackflowAssembly::factory()->make();
        $response = $this->actingAs($this->getAdminUser())->post('/backflow_assembly', $item->toArray());
        $response->seeStatusCode(201);
        $response->seeJson($item->toArray());
        $this->seeInDatabase('backflow_assemblies', $item->toArray());
    }

    public function testRead()
    {
        $item = BackflowAssembly::factory()->create();
        $response = $this->actingAs($this->getAdminUser())->get('/backflow_assembly/' . $item->id);
        $response->seeStatusCode(200);
        $response->seeJsonEquals(['data' => $item->toArray()]);
        $this->seeInDatabase('backflow_assemblies', $item->toArray());
    }

    public function testUpdate()
    {
        $item = BackflowAssembly::factory()->create();
        $update = ['notes' => 'test'];
        $response = $this->actingAs($this->getAdminUser())->patch('/backflow_assembly/' . $item->id, $update);
        $response->seeStatusCode(200);
        $update['updated_at'] = date('Y-m-d H:i:s',strtotime(BackflowAssembly::find($item->id)['updated_at']));
        $updated_array = array_merge($item->toArray(), $update);
        $response->seeJsonEquals(['data' => $updated_array]);
        $this->seeInDatabase('backflow_assemblies', $updated_array);
    }

    public function testDelete()
    {
        $item = BackflowAssembly::factory()->create();
        $response = $this->actingAs($this->getAdminUser())->delete('/backflow_assembly/' . $item->id);
        $response->seeStatusCode(401);
        $response->seeJsonEquals([]);
        $this->notSeeInDatabase('backflow_assemblies', $item->toArray());
    }

    public function testAuth()
    {
        $response = $this->get('/backflow_assemblies');
        $response->seeStatusCode(401);
    }
}
