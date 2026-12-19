<?php namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Price charged per match appearance, in pence, effective from start_date.
 *
 * A match is charged at the live price with the latest start_date on or before
 * the match's date; matches before the first price are free.
 *
 * Rows are append-only: amending a price expires the live row and inserts a
 * replacement (replaces_id), and deleting only expires it, so history is kept.
 * Only one live price may exist per start_date (unique live_start_date).
 */
class MatchPrice extends Model
{
	use SoftDeletes;

	const UPDATED_AT = null;

	protected $fillable = ['price', 'start_date'];

	/**
	 * Ids mean nothing to clients (prices are addressed by date), and live
	 * prices are never expired; withHistory() shows what history needs.
	 */
	protected $hidden = ['id', 'replaces_id', 'live_start_date', 'deleted_at', 'deleted_by_id'];

	protected $casts = [
		'id' => 'integer',
		'replaces_id' => 'integer',
		'created_by_id' => 'integer',
		'deleted_by_id' => 'integer',
		'price' => 'integer',
		'start_date' => 'date:Y-m-d',
	];

	public function createdBy()
	{
		return $this->belongsTo(User::class, 'created_by_id');
	}

	public function deletedBy()
	{
		return $this->belongsTo(User::class, 'deleted_by_id');
	}

	public function replaces()
	{
		return $this->belongsTo(self::class, 'replaces_id')->withTrashed();
	}

	/** Show the ids linking a price's versions, and when and by whom each was expired. */
	public function withHistory(): static
	{
		return $this->makeVisible(['id', 'replaces_id', 'deleted_at', 'deleted_by_id']);
	}

	/** Take this price out of use, recording who did it. */
	public function expire(int $userId): void
	{
		$this->deleted_by_id = $userId;
		$this->{$this->getDeletedAtColumn()} = $this->freshTimestamp();
		$this->save();
	}
}
