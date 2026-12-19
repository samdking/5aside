<?php

namespace App\Http\Controllers;

use App\MatchPrice;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Match prices are append-only: PATCH expires the live price and adds a
 * replacement, DELETE expires it. Prices are addressed by start date.
 */
class MatchPriceController extends Controller
{
	public function index(Request $request)
	{
		if ($request->boolean('with_history')) {
			$prices = MatchPrice::withTrashed()->orderBy('start_date')->orderBy('id')->get()
				->each->withHistory();
		} else {
			$prices = MatchPrice::orderBy('start_date')->get();
		}

		return response()->json(['match_prices' => $prices]);
	}

	public function store(Request $request)
	{
		$data = $request->validate($this->rules());

		return $this->guardConflict(function() use ($data, $request) {
			$matchPrice = new MatchPrice($data);
			$matchPrice->created_by_id = $request->user()->id;
			$matchPrice->save();

			return response()->json(['match_price' => $matchPrice], 201);
		});
	}

	public function update(Request $request, MatchPrice $matchPrice)
	{
		$data = $request->validate($this->rules($matchPrice, 'sometimes'));

		$current = $matchPrice->only('price', 'start_date');
		$current['start_date'] = $matchPrice->start_date->toDateString();
		$new = array_merge($current, $data);

		if ($new == $current) {
			return response()->json(['match_price' => $matchPrice]);
		}

		return $this->guardConflict(fn() => DB::transaction(function() use ($matchPrice, $new, $request) {
			$this->lockLive($matchPrice)->expire($request->user()->id);

			$replacement = new MatchPrice($new);
			$replacement->replaces_id = $matchPrice->id;
			$replacement->created_by_id = $request->user()->id;
			$replacement->save();

			return response()->json(['match_price' => $replacement]);
		}));
	}

	public function destroy(Request $request, MatchPrice $matchPrice)
	{
		DB::transaction(function() use ($matchPrice, $request) {
			$this->lockLive($matchPrice)->expire($request->user()->id);
		});

		return response()->noContent();
	}

	/**
	 * Re-read the price with a row lock, failing if another request expired
	 * it since it was looked up.
	 */
	private function lockLive(MatchPrice $matchPrice): MatchPrice
	{
		$locked = MatchPrice::withTrashed()->lockForUpdate()->findOrFail($matchPrice->id);

		abort_if($locked->trashed(), 409, 'This price was changed by another request. Fetch it again and retry.');

		return $locked;
	}

	/**
	 * Validation catches duplicates, but two simultaneous requests can both
	 * pass it; the unique indexes stop the second, reported as a conflict.
	 */
	private function guardConflict(callable $write)
	{
		try {
			return $write();
		} catch (UniqueConstraintViolationException) {
			abort(409, 'A live price for that start date was just added or changed by another request. Fetch prices again and retry.');
		}
	}

	private function rules(?MatchPrice $ignore = null, string $presence = 'required'): array
	{
		return [
			'price' => "$presence|integer|min:0",
			'start_date' => [
				$presence,
				'date_format:Y-m-d',
				Rule::unique('match_prices', 'start_date')->whereNull('deleted_at')->ignore($ignore),
			],
		];
	}
}
