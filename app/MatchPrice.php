<?php namespace App;

use Illuminate\Database\Eloquent\Model;

/**
 * Price charged per match appearance, in pence, effective from start_date.
 * A match is charged at the price with the latest start_date on or before the
 * match's date; matches before the first price are free.
 */
class MatchPrice extends Model
{
	protected $fillable = ['price', 'start_date'];

	protected $casts = [
		'price' => 'integer',
		'start_date' => 'date:Y-m-d',
	];
}
