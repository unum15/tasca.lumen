<?php

use App\Task;

class TaskControllerTest extends TestCase
{

    public function testIndex()
    {
        $items = Task::factory(2)->create();
        $response = $this->actingAs($this->getAdminUser())->get('/tasks');
        $response->seeStatusCode(200);
        $response->seeJson($items[0]->toArray());
        $response->seeJson($items[1]->toArray());
    }    
    
    public function testCreate()
    {
        $user = $this->getAdminUser();
        $item = Task::factory(['creator_id'=>$user->id,'updater_id'=>$user->id])->make();
        $response = $this->actingAs($user)->post('/task', $item->toArray());
        $response->seeStatusCode(201);
        $response->seeJson($item->toArray());
        $this->seeInDatabase('tasks', $item->toArray());
    }
    
    public function testRead()
    {
        $item = Task::factory()->create();
        $response = $this->actingAs($this->getAdminUser())->get('/task/' . $item->id);
        $response->seeStatusCode(200);
        $response->seeJson($item->toArray());
        $this->seeInDatabase('tasks', $item->toArray());
    }
    
    public function testUpdate()
    {
        $item = Task::factory()->create();
        $update = ['group' => 'test'];
        $response = $this->actingAs($this->getAdminUser())->patch('/task/' . $item->id, $update);
        $response->seeStatusCode(200);
        $item = $item->find($item->id);
        $updated_array = array_merge($item->toArray(), $update);
        $response->seeJson($updated_array);
        $this->seeInDatabase('tasks', $updated_array);
    }
    
    public function testUpdateClearedFieldsStoreNull()
    {
        // The task form sends '' for a cleared field; that used to be a 500 for numbers.
        $item = Task::factory()->create(['task_hours' => 3, 'crew_hours' => 2.5, 'invoiced_date' => '2026-12-01', 'hold_date' => '2026-12-02']);
        $cleared = ['task_hours' => '', 'crew_hours' => '', 'invoiced_date' => '', 'hold_date' => '', 'crew_id' => ''];
        $response = $this->actingAs($this->getAdminUser())->patch('/task/' . $item->id, $cleared);
        $response->seeStatusCode(200);
        $this->seeInDatabase('tasks', ['id' => $item->id, 'task_hours' => null, 'crew_hours' => null, 'invoiced_date' => null, 'hold_date' => null, 'crew_id' => null]);
    }

    public function testCreateWithEmptyNumbers()
    {
        $item = Task::factory()->make(['task_hours' => '', 'crew_hours' => '']);
        $response = $this->actingAs($this->getAdminUser())->post('/task', $item->toArray());
        $response->seeStatusCode(201);
        $id = json_decode($response->getContent(), true)['data']['id'];
        $this->seeInDatabase('tasks', ['id' => $id, 'task_hours' => null, 'crew_hours' => null]);
    }

    public function testDelete()
    {
        $item = Task::factory()->create();
        $response = $this->actingAs($this->getAdminUser())->delete('/task/' . $item->id);
        $response->seeStatusCode(204);
        $this->notSeeInDatabase('tasks', $item->toArray());
    }

    public function testAuth()
    {
        $response = $this->get('/tasks');
        $response->seeStatusCode(401);
    }
}
