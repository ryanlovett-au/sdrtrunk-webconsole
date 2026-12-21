<?php

namespace Database\Factories;

use App\Models\Instance;
use App\Models\Talkgroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Talkgroup>
 */
class TalkgroupFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->numberBetween(1, 65000);

        return [
            'instance_id' => Instance::factory(),
            'alias_id' => fake()->unique()->numberBetween(1, 100000),
            'alias_list' => 'Demo County',
            'name' => fake()->words(2, true),
            'alias_group' => 'Fire',
            'color' => '#cc2200',
            'identifiers' => [['type' => 'talkgroup', 'protocol' => 'APCO25', 'value' => $number]],
            'numbers' => (string) $number,
        ];
    }

    public function removed(): static
    {
        return $this->state(['removed_at' => now()]);
    }
}
