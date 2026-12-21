<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewEdit extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'review_id',
        'old_rating',
        'old_comment',
        'edited_at',
    ];

    protected $casts = [
        'old_rating' => 'integer',
        'edited_at'  => 'datetime',
    ];

    /** @return BelongsTo<Review, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }
}
