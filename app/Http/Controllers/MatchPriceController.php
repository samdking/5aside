<?php

namespace App\Http\Controllers;

use App\MatchPrice;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MatchPriceController extends Controller
{
	public function index()
	{
		return response()->json([
			'match_prices' => MatchPrice::orderBy('start_date')->get(),
		]);
	}

	public function store(Request $request)
	{
		$data = $request->validate($this->rules());

		return response()->json(['match_price' => MatchPrice::create($data)], 201);
	}

	public function update(Request $request, MatchPrice $matchPrice)
	{
		$data = $request->validate($this->rules($matchPrice, 'sometimes'));

		$matchPrice->update($data);

		return response()->json(['match_price' => $matchPrice]);
	}

	public function destroy(MatchPrice $matchPrice)
	{
		$matchPrice->delete();

		return response()->noContent();
	}

	private function rules(?MatchPrice $ignore = null, string $presence = 'required'): array
	{
		return [
			'price' => "$presence|integer|min:0",
			'start_date' => [
				$presence,
				'date_format:Y-m-d',
				Rule::unique('match_prices', 'start_date')->ignore($ignore),
			],
		];
	}
}
