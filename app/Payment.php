<?php namespace App;

use Illuminate\Database\Eloquent\Model;

/**
 * Credit added to a player's balance, in pence.
 *
 * Payments are never changed: a mistake is corrected with a further
 * (negative) payment.
 */
class Payment extends Model
{
	const UPDATED_AT = null;

	protected $fillable = ['player_id', 'amount', 'date'];

	protected $casts = [
		'created_by_id' => 'integer',
		'player_id' => 'integer',
		'amount' => 'integer',
		'date' => 'date:Y-m-d',
	];

	public function player()
	{
		return $this->belongsTo(Player::class);
	}

	public function createdBy()
	{
		return $this->belongsTo(User::class, 'created_by_id');
	}
}
