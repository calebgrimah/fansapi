<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfilesControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_renders_profiles_with_metadata(): void
    {
        $acct = Account::create(['name' => 'demo']);
        Profile::create([
            'account_id' => $acct->id,
            'username' => 'madison420ivy',
            'name' => 'Madison Ivy',
            'about' => 'Creator bio here',
            'likes' => 120_000,
            'posts_count' => 420,
            'is_verified' => true,
            'revision' => 10,
            'next_refresh_at' => now()->addDay(),
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('madison420ivy')
            ->assertSee('Madison Ivy')
            ->assertSee('120,000')
            ->assertSee('420');
    }

    public function test_scout_search_filters_profiles_by_username_name_and_about(): void
    {
        $acct = Account::create(['name' => 'demo']);
        Profile::create([
            'account_id' => $acct->id,
            'username' => 'madison420ivy',
            'name' => 'Madison Ivy',
            'about' => 'Vintage cars and photography',
            'likes' => 120_000,
            'revision' => 10,
            'next_refresh_at' => now()->addDay(),
        ]);
        Profile::create([
            'account_id' => $acct->id,
            'username' => 'othercreator',
            'name' => 'Other Person',
            'about' => 'Cooking recipes',
            'likes' => 50_000,
            'revision' => 3,
            'next_refresh_at' => now()->addDays(3),
        ]);

        $this->get('/?q=madison420ivy')
            ->assertOk()
            ->assertSee('madison420ivy')
            ->assertDontSee('othercreator');

        $this->get('/?q=photography')
            ->assertOk()
            ->assertSee('madison420ivy')
            ->assertDontSee('othercreator');
    }
}
