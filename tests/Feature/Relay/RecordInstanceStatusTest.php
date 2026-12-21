<?php

namespace Tests\Feature\Relay;

use App\Enums\InstanceStatus;
use App\Jobs\RecordInstanceStatus;
use App\Models\Instance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecordInstanceStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_older_observation_does_not_replace_a_newer_one(): void
    {
        $instance = Instance::factory()->create();

        RecordInstanceStatus::dispatchSync($instance->id, InstanceStatus::Online, null, 2000);
        RecordInstanceStatus::dispatchSync($instance->id, InstanceStatus::Offline, 'Lost', 1000);

        $instance->refresh();
        $this->assertSame(InstanceStatus::Online, $instance->status);
        $this->assertNull($instance->status_detail);
        $this->assertNotNull($instance->last_seen_at);
    }
}
