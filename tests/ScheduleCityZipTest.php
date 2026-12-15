<?php

use App\Order;
use App\Project;
use App\Property;
use App\Task;

// The scheduler shows the property's City and Zip in their own columns (#120).
class ScheduleCityZipTest extends TestCase
{
    public function testScheduleRowsHaveCityAndZip()
    {
        $property = Property::factory()->create(['city' => 'Testville', 'zip' => '84999']);
        $project = Project::factory()->create(['close_date' => null]);
        $order = Order::factory()->create(['project_id' => $project->id]);
        $order->properties()->attach($property->id);
        $task = Task::factory()->create(['order_id' => $order->id]);

        $response = $this->actingAs($this->getAdminUser())->get('/schedule');
        $response->assertStatus(200);
        $rows = array_values(array_filter(json_decode($response->getContent(), true), fn ($row) => $row['task_id'] == $task->id));
        $this->assertCount(1, $rows);
        $this->assertSame('Testville', $rows[0]['city']);
        $this->assertSame('84999', $rows[0]['zip']);
    }
}
