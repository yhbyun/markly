<?php

namespace Database\Factories;

use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Bookmark> */
class BookmarkFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'url' => fake()->url(),
            'title' => fake()->sentence(4),
            'description' => fake()->optional()->paragraph(),
        ];
    }

    public function favorite(): static
    {
        return $this->state(['is_favorite' => true]);
    }
}
