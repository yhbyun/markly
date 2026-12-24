<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $user = User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

        $tags = collect(['laravel', 'php', 'rust', 'go'])
            ->map(fn (string $name) => $user->tags()->create(['name' => $name]));

        $user->bookmarks()->createMany([
            ['url' => 'https://laravel.com/docs', 'title' => 'Laravel docs'],
            ['url' => 'https://laravel.com/rust/docs', 'title' => 'Laravel for Rust docs'],
            ['url' => 'https://laravel.com/go/docs', 'title' => 'Laravel for Go docs', 'is_favorite' => true],
        ])->each(fn ($bookmark, $i) => $bookmark->tags()->attach([$tags[0]->id, $tags[$i + 1]->id]));
    }
}
