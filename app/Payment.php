<?php namespace App;

use Illuminate\Database\Eloquent\Model;

/**
 * Credit added to a player's balance, in pence.
 */
class Payment extends Model
{
	protected $fillable = ['player_id', 'amount', 'date'];

	protected $casts = [
		'player_id' => 'integer',
		'amount' => 'integer',
		'date' => 'date:Y-m-d',
	];

	public function player()
	{
		return $this->belongsTo(Player::class);
	}
}
