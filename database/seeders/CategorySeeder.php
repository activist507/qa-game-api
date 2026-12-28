<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

class CategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['slug' => 'general-knowledge', 'name' => 'General Knowledge', 'icon' => 'globe', 'description' => 'Geography, science, history and everyday facts.'],
            ['slug' => 'crypto', 'name' => 'Crypto', 'icon' => 'bitcoin', 'description' => 'Blockchain, coins and how it all works.'],
            ['slug' => 'football', 'name' => 'Football', 'icon' => 'football', 'description' => 'Clubs, players, tournaments and records.'],
            ['slug' => 'history', 'name' => 'History', 'icon' => 'landmark', 'description' => 'Empires, leaders, wars and turning points.'],
        ];

        foreach ($categories as $category) {
            Category::updateOrCreate(['slug' => $category['slug']], $category + ['is_active' => true]);
        }
    }
}
