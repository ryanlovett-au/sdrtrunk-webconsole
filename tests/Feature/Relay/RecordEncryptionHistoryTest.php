<?php

namespace Tests\Feature\Relay;

use App\Jobs\RecordEncryptionHistory;
use App\Models\Talkgroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecordEncryptionHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_a_newer_observation_is_kept(): void
    {
        $talkgroup = Talkgroup::factory()->create();

        (new RecordEncryptionHistory($talkgroup->id, true, 3, 0, 2000))->handle();
        (new RecordEncryptionHistory($talkgroup->id, false, 2, 0, 1000))->handle();

        $this->assertSame([true, 3, 0], [$talkgroup->refresh()->normally_encrypted, $talkgroup->encrypted_streak, $talkgroup->clear_streak]);
    }
}
