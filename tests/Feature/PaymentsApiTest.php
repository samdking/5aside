<?php

namespace Tests\Feature;

use App\MatchPrice;
use App\MatchResult;
use App\Payment;
use App\Player;
use App\Team;
use App\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function actingAsApiUser(): User
    {
        $user = User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('secret'),
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    /** One player in one match on $date, optionally void/short/injured. */
    private function appearance(Player $player, string $date, array $opts = []): void
    {
        $match = MatchResult::factory()->create([
            'date' => $date,
            'is_void' => $opts['void'] ?? false,
            'is_short' => $opts['short'] ?? false,
        ]);
        $team = Team::factory()->create(['match_id' => $match->id]);
        $team->players()->attach($player->id, ['injured' => $opts['injured'] ?? 0]);

        // Player stats need an opposing team.
        $opponents = Team::factory()->create(['match_id' => $match->id]);
        $opponents->players()->attach(Player::factory()->create()->id, ['injured' => 0]);
    }

    private function balance(Player $player): int
    {
        return $this->getJson("/api/players/{$player->id}?show_inactive=1")->assertOk()->json('player.balance');
    }

    // --- auth -------------------------------------------------------------

    public function test_write_endpoints_require_a_token()
    {
        $player = Player::factory()->create();
        $price = MatchPrice::create(['price' => 500, 'start_date' => '2026-01-01']);

        $this->post('/api/payments', ['player_id' => $player->id, 'amount' => 500])
            ->assertUnauthorized()
            ->assertJson(['error' => 'Unauthenticated.']);
        $this->postJson('/api/match-prices', ['price' => 500, 'start_date' => '2026-02-01'])->assertUnauthorized();
        $this->patchJson('/api/match-prices/2026-01-01', ['price' => 600])->assertUnauthorized();
        $this->deleteJson('/api/match-prices/2026-01-01')->assertUnauthorized();

        $this->assertSame(0, Payment::count());
        $this->assertSame(500, $price->fresh()->price);
    }

    public function test_a_real_bearer_token_is_accepted_and_an_invalid_one_is_not()
    {
        $player = Player::factory()->create();
        $user = User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => bcrypt('x')]);
        $token = $user->createToken('test')->plainTextToken;

        $this->withToken('nonsense')
            ->postJson('/api/payments', ['player_id' => $player->id, 'amount' => 500])
            ->assertUnauthorized();

        $this->app['auth']->forgetGuards();

        $this->withToken($token)
            ->postJson('/api/payments', ['player_id' => $player->id, 'amount' => 500])
            ->assertCreated();
    }

    public function test_api_token_command_creates_a_working_token()
    {
        User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => bcrypt('x')]);

        $this->artisan('api:token', ['email' => 'a@example.com'])->assertSuccessful();
        $this->artisan('api:token', ['email' => 'nobody@example.com'])->assertFailed();

        $this->assertSame(1, User::first()->tokens()->count());
    }

    public function test_user_create_command()
    {
        $this->artisan('user:create', ['name' => 'Sam', 'email' => 'sam@example.com'])
            ->expectsOutputToContain('Created user')
            ->assertSuccessful();

        $user = User::where('email', 'sam@example.com')->first();
        $this->assertSame('Sam', $user->name);
        $this->assertSame(0, $user->tokens()->count());

        // Duplicate and invalid emails are refused.
        $this->artisan('user:create', ['name' => 'Sam', 'email' => 'sam@example.com'])->assertFailed();
        $this->artisan('user:create', ['name' => 'X', 'email' => 'not-an-email'])->assertFailed();
        $this->assertSame(1, User::count());
    }

    public function test_user_create_command_can_issue_a_token()
    {
        $this->artisan('user:create', ['name' => 'Sam', 'email' => 'sam@example.com', '--token' => true])
            ->expectsOutputToContain('Token created')
            ->assertSuccessful();

        $this->assertSame(1, User::first()->tokens()->count());
    }

    // --- payments ---------------------------------------------------------

    public function test_payment_defaults_to_today_and_returns_new_balance()
    {
        Carbon::setTestNow('2026-12-19 10:00:00');
        $this->actingAsApiUser();
        $player = Player::factory()->create();

        $this->postJson('/api/payments', ['player_id' => $player->id, 'amount' => 2000])
            ->assertCreated()
            ->assertJson([
                'payment' => ['player_id' => $player->id, 'amount' => 2000, 'date' => '2026-12-19'],
                'balance' => 2000,
            ]);
    }

    public function test_payment_accepts_a_date_and_negative_amounts()
    {
        $this->actingAsApiUser();
        $player = Player::factory()->create();

        $this->postJson('/api/payments', ['player_id' => $player->id, 'amount' => 1500, 'date' => '2026-03-01'])
            ->assertCreated()
            ->assertJsonPath('payment.date', '2026-03-01');

        $this->postJson('/api/payments', ['player_id' => $player->id, 'amount' => -500])
            ->assertCreated()
            ->assertJsonPath('balance', 1000);
    }

    public function test_payment_validation()
    {
        $this->actingAsApiUser();
        $player = Player::factory()->create();

        $this->postJson('/api/payments', [])->assertJsonValidationErrors(['player_id', 'amount']);
        $this->postJson('/api/payments', ['player_id' => 999999, 'amount' => 100])->assertJsonValidationErrors('player_id');
        $this->postJson('/api/payments', ['player_id' => $player->id, 'amount' => 0])->assertJsonValidationErrors('amount');
        $this->postJson('/api/payments', ['player_id' => $player->id, 'amount' => 1.5])->assertJsonValidationErrors('amount');
        $this->postJson('/api/payments', ['player_id' => $player->id, 'amount' => 100, 'date' => '19/12/2026'])
            ->assertJsonValidationErrors('date');

        // Validation errors come back as JSON even without an Accept header.
        $this->post('/api/payments', [])->assertStatus(422)->assertJsonValidationErrors('player_id');
    }

    public function test_payments_record_who_created_them()
    {
        $user = $this->actingAsApiUser();
        $player = Player::factory()->create();

        $payment = $this->postJson('/api/payments', ['player_id' => $player->id, 'amount' => 500])
            ->assertCreated()
            ->assertJsonPath('payment.created_by_id', $user->id)
            ->assertJsonMissingPath('payment.created_by')
            ->assertJsonMissingPath('payment.updated_at')
            ->json('payment');

        // Payments keep their id: they have no natural key, so it's the receipt reference.
        $this->assertIsInt($payment['id']);
        $this->assertTrue(Payment::first()->createdBy->is($user));
    }

    // --- balances ---------------------------------------------------------

    public function test_matches_before_any_price_are_free()
    {
        $player = Player::factory()->create();
        $this->appearance($player, '2025-06-01');

        $this->assertSame(0, $this->balance($player));
    }

    public function test_each_match_is_charged_at_the_price_in_force_on_its_date()
    {
        $player = Player::factory()->create();
        MatchPrice::create(['price' => 500, 'start_date' => '2026-01-01']);
        MatchPrice::create(['price' => 650, 'start_date' => '2026-06-01']);

        $this->appearance($player, '2025-12-31'); // before any price: 0
        $this->appearance($player, '2026-01-01'); // 500 (start date is inclusive)
        $this->appearance($player, '2026-05-31'); // 500
        $this->appearance($player, '2026-06-01'); // 650
        Payment::create(['player_id' => $player->id, 'amount' => 1000, 'date' => '2026-01-01']);

        $this->assertSame(1000 - 500 - 500 - 650, $this->balance($player));
    }

    public function test_void_short_and_injured_appearances_are_charged_in_full()
    {
        $player = Player::factory()->create();
        MatchPrice::create(['price' => 500, 'start_date' => '2026-01-01']);

        $this->appearance($player, '2026-02-01', ['void' => true]);
        $this->appearance($player, '2026-02-08', ['short' => true]);
        $this->appearance($player, '2026-02-15', ['injured' => 1]);

        $this->assertSame(-1500, $this->balance($player));
    }

    public function test_players_list_includes_each_players_balance()
    {
        [$a, $b] = Player::factory()->count(2)->create();
        MatchPrice::create(['price' => 500, 'start_date' => '2026-01-01']);
        $this->appearance($a, '2026-02-01');
        $this->appearance($b, '2026-02-01');
        Payment::create(['player_id' => $b->id, 'amount' => 800, 'date' => '2026-02-01']);

        $players = collect($this->getJson('/api/players?show_inactive=1')->assertOk()->json('players'))->keyBy('id');

        $this->assertSame(-500, $players[$a->id]['balance']);
        $this->assertSame(300, $players[$b->id]['balance']);
    }

    // --- match prices -----------------------------------------------------

    public function test_match_prices_can_be_listed_created_amended_and_deleted_by_start_date()
    {
        $user = $this->actingAsApiUser();

        $this->postJson('/api/match-prices', ['price' => 500, 'start_date' => '2026-01-01'])
            ->assertCreated()
            ->assertJson(['match_price' => ['price' => 500, 'start_date' => '2026-01-01', 'created_by_id' => $user->id]])
            ->assertJsonMissingPath('match_price.id')
            ->assertJsonMissingPath('match_price.live_start_date')
            ->assertJsonMissingPath('match_price.deleted_at')
            ->assertJsonMissingPath('match_price.deleted_by_id');

        $this->patchJson('/api/match-prices/2026-01-01', ['price' => 550])
            ->assertOk()
            ->assertJson(['match_price' => ['price' => 550, 'start_date' => '2026-01-01']]);

        // Moving the start date moves the URL too.
        $this->patchJson('/api/match-prices/2026-01-01', ['start_date' => '2026-02-01'])
            ->assertOk()
            ->assertJsonPath('match_price.start_date', '2026-02-01');
        $this->patchJson('/api/match-prices/2026-01-01', ['price' => 1])->assertNotFound();

        $this->getJson('/api/match-prices')
            ->assertOk()
            ->assertExactJson(['match_prices' => [[
                'price' => 550,
                'start_date' => '2026-02-01',
                'created_by_id' => $user->id,
                'created_at' => MatchPrice::first()->created_at->toJSON(),
            ]]]);

        $this->deleteJson('/api/match-prices/2026-02-01')->assertNoContent();
        $this->getJson('/api/match-prices')->assertExactJson(['match_prices' => []]);
        $this->deleteJson('/api/match-prices/2026-02-01')->assertNotFound();
    }

    public function test_amending_a_price_expires_the_old_version_and_keeps_its_history()
    {
        $alice = $this->actingAsApiUser();
        $bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => bcrypt('x')]);

        $this->postJson('/api/match-prices', ['price' => 500, 'start_date' => '2026-01-01'])->assertCreated();

        Sanctum::actingAs($bob);
        $this->patchJson('/api/match-prices/2026-01-01', [
            'price' => 550, 'created_by_id' => 999, 'deleted_by_id' => 999, 'replaces_id' => 999,
        ])->assertOk();
        $this->patchJson('/api/match-prices/2026-01-01', ['start_date' => '2026-02-01'])->assertOk();

        $history = $this->getJson('/api/match-prices?with_history=1')->assertOk()->json('match_prices');

        $this->assertCount(3, $history);
        [$v1, $v2, $v3] = $history;

        $this->assertSame([500, '2026-01-01', null, $alice->id, $bob->id],
            [$v1['price'], $v1['start_date'], $v1['replaces_id'], $v1['created_by_id'], $v1['deleted_by_id']]);
        $this->assertNotNull($v1['deleted_at']);

        $this->assertSame([550, '2026-01-01', $v1['id'], $bob->id, $bob->id],
            [$v2['price'], $v2['start_date'], $v2['replaces_id'], $v2['created_by_id'], $v2['deleted_by_id']]);
        $this->assertNotNull($v2['deleted_at']);

        $this->assertSame([550, '2026-02-01', $v2['id'], $bob->id, null, null],
            [$v3['price'], $v3['start_date'], $v3['replaces_id'], $v3['created_by_id'], $v3['deleted_by_id'], $v3['deleted_at']]);

        $this->assertArrayNotHasKey('live_start_date', $v3);
        $this->assertSame(1, MatchPrice::count());
        $this->assertSame(3, MatchPrice::withTrashed()->count());
    }

    public function test_an_unchanged_amendment_does_not_add_a_version()
    {
        $this->actingAsApiUser();
        $this->postJson('/api/match-prices', ['price' => 500, 'start_date' => '2026-01-01'])->assertCreated();

        $this->patchJson('/api/match-prices/2026-01-01', ['price' => 500, 'start_date' => '2026-01-01'])
            ->assertOk()
            ->assertJsonPath('match_price.price', 500);
        $this->patchJson('/api/match-prices/2026-01-01', ['price' => '500'])->assertOk();

        $this->assertSame(1, MatchPrice::withTrashed()->count());
    }

    public function test_deleting_a_price_keeps_it_in_history_and_frees_its_date()
    {
        $user = $this->actingAsApiUser();
        $player = Player::factory()->create();
        $this->appearance($player, '2026-02-01');
        $this->postJson('/api/match-prices', ['price' => 500, 'start_date' => '2026-01-01'])->assertCreated();
        $this->assertSame(-500, $this->balance($player));

        $this->deleteJson('/api/match-prices/2026-01-01')->assertNoContent();

        $this->assertSame(0, $this->balance($player));
        $this->getJson('/api/match-prices?with_history=1')
            ->assertJsonPath('match_prices.0.deleted_by_id', $user->id);

        // The date can be used again by a new price.
        $this->postJson('/api/match-prices', ['price' => 450, 'start_date' => '2026-01-01'])
            ->assertCreated()
            ->assertJsonPath('match_price.price', 450);
        $this->assertSame(-450, $this->balance($player));
    }

    public function test_the_database_allows_only_one_live_price_per_date_and_one_replacement_per_price()
    {
        $old = MatchPrice::create(['price' => 500, 'start_date' => '2026-01-01']);

        try {
            MatchPrice::create(['price' => 600, 'start_date' => '2026-01-01']);
            $this->fail('Two live prices were stored for one date.');
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
        }

        $old->expire(User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'x'])->id);
        $first = new MatchPrice(['price' => 600, 'start_date' => '2026-01-01']);
        $first->replaces_id = $old->id;
        $first->save();

        $second = new MatchPrice(['price' => 700, 'start_date' => '2026-03-01']);
        $second->replaces_id = $old->id;
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $second->save();
    }

    public function test_match_price_urls_need_a_yyyy_mm_dd_date()
    {
        $this->actingAsApiUser();
        $price = MatchPrice::create(['price' => 500, 'start_date' => '2026-01-01']);

        $this->patchJson("/api/match-prices/{$price->id}", ['price' => 1])->assertNotFound();
        $this->deleteJson('/api/match-prices/01-01-2026')->assertNotFound();
        $this->deleteJson('/api/match-prices/2026-13-45')->assertNotFound();

        $this->assertSame(500, $price->fresh()->price);
    }

    public function test_match_price_validation()
    {
        $this->actingAsApiUser();
        MatchPrice::create(['price' => 500, 'start_date' => '2026-01-01']);
        MatchPrice::create(['price' => 600, 'start_date' => '2026-06-01']);

        $this->postJson('/api/match-prices', [])->assertJsonValidationErrors(['price', 'start_date']);
        $this->postJson('/api/match-prices', ['price' => -1, 'start_date' => '2026-03-01'])->assertJsonValidationErrors('price');
        $this->postJson('/api/match-prices', ['price' => 500, 'start_date' => '2026-01-01'])->assertJsonValidationErrors('start_date');

        // Amending a price may keep its own start date but not take another live price's.
        $this->patchJson('/api/match-prices/2026-01-01', ['price' => 450, 'start_date' => '2026-01-01'])->assertOk();
        $this->patchJson('/api/match-prices/2026-01-01', ['start_date' => '2026-06-01'])->assertJsonValidationErrors('start_date');
    }

    public function test_amending_a_price_changes_balances_retrospectively()
    {
        $this->actingAsApiUser();
        $player = Player::factory()->create();
        MatchPrice::create(['price' => 500, 'start_date' => '2026-01-01']);
        $this->appearance($player, '2026-02-01');

        $this->assertSame(-500, $this->balance($player));

        $this->patchJson('/api/match-prices/2026-01-01', ['price' => 400])->assertOk();

        $this->assertSame(-400, $this->balance($player));
    }
}
