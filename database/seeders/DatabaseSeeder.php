<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Redis;

class DatabaseSeeder extends Seeder
{
    /** The incident profile: last valid likes 120,000 @ revision 10, served by the local fake. */
    public function run(): void
    {
        $account = Account::firstOrCreate(['name' => 'demo']);

        Profile::firstOrCreate(['username' => 'madison420ivy'], [
            'account_id' => $account->id,
            'name' => 'Madison Ivy',
            'about' => 'Official Madison Ivy profile',
            'avatar' => 'https://cdn.fansapi.test/avatars/madison420ivy.jpg',
            'header' => 'https://cdn.fansapi.test/headers/madison420ivy.jpg',
            'likes' => 120_000,
            'posts_count' => 420,
            'photos_count' => 310,
            'videos_count' => 110,
            'subscribe_price' => 9.99,
            'is_verified' => true,
            'location' => 'Los Angeles, CA',
            'website' => 'https://onlyfans.com/madison420ivy',
            'revision' => 10,
            'last_success_at' => now()->subDay(),
            'next_refresh_at' => now(),
        ]);

        Redis::hmset('fake:profile:madison420ivy', [
            'name' => 'Madison Ivy',
            'about' => 'Official Madison Ivy profile',
            'likes' => 120_000,
            'posts_count' => 420,
            'photos_count' => 310,
            'videos_count' => 110,
            'subscribe_price' => '9.99',
            'is_verified' => '1',
            'location' => 'Los Angeles, CA',
            'website' => 'https://onlyfans.com/madison420ivy',
            'revision' => 10,
            'format' => 'old',
        ]);
    }
}
