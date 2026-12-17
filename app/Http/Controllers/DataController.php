<?php

namespace App\Http\Controllers;

use App\Queries\MatchQuery;
use App\Queries\AllPlayersQuery;
use App\Queries\SinglePlayerQuery;
use App\Queries\VenueQuery;
use App\Queries\SeasonQuery;
use App\Queries\SingleSeasonQuery;
use App\Queries\AllSeasonsQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DataController extends Controller
{
	public function player(Request $request)
	{
		$request->short_form = true;

		return response()->json([
			'player' => (new SinglePlayerQuery($request))->get()
		]);
	}

	public function players(Request $request)
	{
		$request->short_form = true;

		return response()->json([
			'players' => (new AllPlayersQuery($request))->get()
		]);
	}

	public function matches(Request $request)
	{
		$build = fn() => json_encode([
			'matches' => (new MatchQuery($request))->get()
		], JSON_THROW_ON_ERROR);

		// Only the unfiltered list is cached, so arbitrary query strings can't
		// fill up the cache store.
		$json = empty($request->all()) ? $this->cachedMatches($build) : $build();

		return JsonResponse::fromJsonString($json);
	}

	/**
	 * Validate the cached JSON against a checksum of the tables it's built from
	 * (a few ms), rather than clearing it on write, so that rows edited directly
	 * in the database are picked up too. The TTL limits how long an old response
	 * format can survive a deploy.
	 */
	protected function cachedMatches(callable $build)
	{
		$version = collect(\DB::select('CHECKSUM TABLE matches, teams, player_team, players, venues'))
			->pluck('Checksum')
			->implode('-');

		$cached = \Cache::get('api.matches');

		if ($cached && $cached['version'] === $version) {
			return $cached['json'];
		}

		$json = $build();

		\Cache::put('api.matches', compact('version', 'json'), now()->addHour());

		return $json;
	}

	public function venues(Request $request)
	{
		return response()->json([
			'venues' => (new VenueQuery($request))->get(['name'])
		]);
	}

	public function allSeasons(Request $request)
	{
		$request->hide_teams = true;
		$request->hide_leaderboard = true;

		return response()->json([
			'seasons' => (new AllSeasonsQuery($request))->get()
		]);
	}

	public function seasons(Request $request, $year = null)
	{
		$request['show_inactive'] = true;
		$request['short_form'] = true;
		$request['year'] = $year == 'all' ? null : $year;

		if (str_contains($request->path(), '/v2/')) {
			$season = new SingleSeasonQuery($request);
		} else {
			$season = new SeasonQuery($request);
		}

		return response()->json([
			'season' => $season->get()
		]);
	}
}
