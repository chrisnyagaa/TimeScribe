<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Project;
use App\Models\Task;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Task> */
class TaskFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'project_id' => fn (): int => Project::create(['name' => $this->faker->company()])->id,
            'name' => $this->faker->sentence(3),
            'description' => $this->faker->optional()->sentence(),
        ];
    }
}
