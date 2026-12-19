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

    private function actingAsApiUser(): void
    {
        Sanctum::actingAs(User::create([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('secret'),
        ]));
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
        $this->actingAsApiUser();

        $this->postJson('/api/match-prices', ['price' => 500, 'start_date' => '2026-01-01'])
            ->assertCreated()
            ->assertJson(['match_price' => ['price' => 500, 'start_date' => '2026-01-01']]);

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
            ->assertJson(['match_prices' => [['price' => 550, 'start_date' => '2026-02-01']]]);

        $this->deleteJson('/api/match-prices/2026-02-01')->assertNoContent();
        $this->assertSame(0, MatchPrice::count());
        $this->deleteJson('/api/match-prices/2026-02-01')->assertNotFound();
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
        $existing = MatchPrice::create(['price' => 500, 'start_date' => '2026-01-01']);
        $other = MatchPrice::create(['price' => 600, 'start_date' => '2026-06-01']);

        $this->postJson('/api/match-prices', [])->assertJsonValidationErrors(['price', 'start_date']);
        $this->postJson('/api/match-prices', ['price' => -1, 'start_date' => '2026-03-01'])->assertJsonValidationErrors('price');
        $this->postJson('/api/match-prices', ['price' => 500, 'start_date' => '2026-01-01'])->assertJsonValidationErrors('start_date');

        // Amending a price may keep its own start date but not take another's.
        $this->patchJson('/api/match-prices/2026-01-01', ['price' => 450, 'start_date' => '2026-01-01'])->assertOk();
        $this->patchJson('/api/match-prices/2026-01-01', ['start_date' => '2026-06-01'])->assertJsonValidationErrors('start_date');
    }

    public function test_amending_a_price_changes_balances_retrospectively()
    {
        $this->actingAsApiUser();
        $player = Player::factory()->create();
        $price = MatchPrice::create(['price' => 500, 'start_date' => '2026-01-01']);
        $this->appearance($player, '2026-02-01');

        $this->assertSame(-500, $this->balance($player));

        $this->patchJson('/api/match-prices/2026-01-01', ['price' => 400])->assertOk();

        $this->assertSame(-400, $this->balance($player));
    }
}
