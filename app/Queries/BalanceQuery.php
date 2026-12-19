<?php

namespace App\Queries;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Player balances in pence: payments minus the cost of every appearance.
 *
 * Every appearance is charged (void matches and injured players included) at
 * the live match price with the latest start_date on or before the match date.
 */
class BalanceQuery
{
	/**
	 * @param  int[]|null  $playerIds  null for all players
	 * @return Collection  player_id => balance (pence)
	 */
	public function get(?array $playerIds = null): Collection
	{
		$charges = DB::table('player_team')
			->join('teams', 'teams.id', '=', 'player_team.team_id')
			->join('matches', 'matches.id', '=', 'teams.match_id')
			->selectRaw('player_team.player_id, -SUM(COALESCE((
				SELECT match_prices.price FROM match_prices
				WHERE match_prices.start_date <= matches.date
				AND match_prices.deleted_at IS NULL
				ORDER BY match_prices.start_date DESC LIMIT 1
			), 0)) AS amount')
			->groupBy('player_team.player_id');

		$payments = DB::table('payments')
			->selectRaw('player_id, SUM(amount) AS amount')
			->groupBy('player_id');

		if ($playerIds !== null) {
			$charges->whereIn('player_team.player_id', $playerIds);
			$payments->whereIn('player_id', $playerIds);
		}

		$balances = DB::query()
			->fromSub($charges->unionAll($payments), 'entries')
			->selectRaw('player_id, SUM(amount) AS balance')
			->groupBy('player_id')
			->pluck('balance', 'player_id')
			->map(fn($balance) => (int) $balance);

		return collect($playerIds ?? [])
			->mapWithKeys(fn($id) => [$id => 0])
			->replace($balances);
	}

	public function forPlayer(int $playerId): int
	{
		return $this->get([$playerId])->get($playerId, 0);
	}
}
