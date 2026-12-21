<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Review extends Model
{
    protected $fillable = [
        'diving_offer_id',
        'member_id',
        'rating',
        'comment',
        'helpful_count',
        'is_edited',
    ];

    protected $casts = [
        'rating'        => 'integer',
        'helpful_count' => 'integer',
        'is_edited'     => 'boolean',
    ];

    /** @return BelongsTo<DivingOffer, $this> */
    public function divingOffer(): BelongsTo
    {
        return $this->belongsTo(DivingOffer::class);
    }

    /** @return BelongsTo<User, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    /** @return HasOne<ReviewEdit, $this> */
    public function edit(): HasOne
    {
        return $this->hasOne(ReviewEdit::class);
    }

    /** @return HasMany<ReviewVote, $this> */
    public function votes(): HasMany
    {
        return $this->hasMany(ReviewVote::class);
    }
}
