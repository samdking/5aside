<?php

namespace App\Http\Controllers;

use App\Payment;
use App\Queries\BalanceQuery;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
	public function store(Request $request, BalanceQuery $balances)
	{
		$data = $request->validate([
			'player_id' => 'required|integer|exists:players,id',
			'amount' => 'required|integer|not_in:0',
			'date' => 'sometimes|date_format:Y-m-d',
		]);

		$payment = new Payment($data + ['date' => today()->toDateString()]);
		$payment->created_by_id = $request->user()->id;
		$payment->save();

		return response()->json([
			'payment' => $payment,
			'balance' => $balances->forPlayer($payment->player_id),
		], 201);
	}
}
