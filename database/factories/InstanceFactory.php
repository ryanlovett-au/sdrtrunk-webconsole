<?php

namespace Database\Factories;

use App\Enums\InstanceStatus;
use App\Models\Instance;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Instance>
 */
class InstanceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->city(),
            'url' => 'http://sdrtrunk.test:8080',
            'api_token' => 'test-token',
        ];
    }

    public function online(): static
    {
        return $this->state(['status' => InstanceStatus::Online, 'last_seen_at' => now()]);
    }

    public function disabled(): static
    {
        return $this->state(['enabled' => false]);
    }
}
