<?php

use App\Contact;
use App\Property;
use App\Task;

// sync() removes the old links before adding the new ones: a blank id (or an object)
// in the list deleted a record's links and then failed with a 500.
class LinkedRecordsTest extends TestCase
{
    private function records()
    {
        $contact = Contact::factory()->create();
        $property = Property::factory()->create();
        $task = Task::factory()->create();
        return [
            ['/contact/' . $contact->id, 'properties', $contact->properties(), $property],
            ['/property/' . $property->id, 'contacts', $property->contacts(), $contact],
            ['/task/' . $task->id, 'contacts', $task->contacts(), $contact],
        ];
    }

    private function linked($relation)
    {
        return (clone $relation)->get()->pluck('id')->all();
    }

    public function testBadLinksAreRefusedAndKeepTheOldOnes()
    {
        foreach ($this->records() as [$url, $field, $relation, $other]) {
            $relation->sync([$other->id]);
            foreach ([[null], [$other->id, null], [''], 'x', [$other->toArray()], [2147483647]] as $bad) {
                $this->actingAs($this->getAdminUser())->json('PATCH', $url, ['name' => 'Changed', $field => $bad]);
                $this->seeStatusCode(422);
                $this->assertSame([$other->id], $this->linked($relation), $url . ' ' . json_encode($bad));
            }
        }
    }

    public function testLinksCanBeSetClearedAndLeftAlone()
    {
        foreach ($this->records() as [$url, $field, $relation, $other]) {
            $this->actingAs($this->getAdminUser())->json('PATCH', $url, [$field => [$other->id]]);
            $this->seeStatusCode(200);
            $this->assertSame([$other->id], $this->linked($relation), $url);
            $this->json('PATCH', $url, ['name' => 'Changed']);
            $this->seeStatusCode(200);
            $this->assertSame([$other->id], $this->linked($relation), $url . ' without ' . $field);
            foreach ([[], null, ''] as $none) {
                $relation->sync([$other->id]);
                $this->json('PATCH', $url, [$field => $none]);
                $this->seeStatusCode(200);
                $this->assertSame([], $this->linked($relation), $url . ' cleared with ' . json_encode($none));
            }
        }
    }

    public function testCreateWithABlankContactSavesNothing()
    {
        $name = 'Blank link ' . uniqid();
        foreach (['/property' => Property::class, '/task' => Task::class] as $url => $model) {
            $this->actingAs($this->getAdminUser())->json('POST', $url, ['name' => $name, 'contacts' => [null]]);
            $this->seeStatusCode(422);
            $this->assertSame(0, $model::where('name', $name)->count());
        }
    }
}
