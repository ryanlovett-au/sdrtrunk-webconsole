<?php

namespace Tests\Feature\Relay;

use App\Models\User;
use App\Relay\ConsoleAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConsoleAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lasts_until_the_user_is_disabled_or_gets_a_new_password(): void
    {
        [$kept, $disabled, $changed, $deleted] = User::factory()->count(4)->create()->all();
        $grants = array_map(ConsoleAccess::grant(...), [$kept, $disabled, $changed, $deleted]);
        $this->assertSame([$kept->id, $disabled->id, $changed->id, $deleted->id], array_values((new ConsoleAccess)->check($grants)));

        $disabled->forceFill(['disabled_at' => now()])->save();
        $changed->update(['password' => 'another-password']);
        $deleted->delete();

        $this->assertSame([$grants[0] => $kept->id], (new ConsoleAccess)->check([...$grants, $kept->id.':made-up', '']));
    }
}
