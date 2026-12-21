<?php

namespace App\Models;

use App\Enums\BookingStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Booking extends Model
{
    protected $fillable = [
        'schedule_id',
        'member_id',
        'participants',
        'total_price',
        'status',
        'notes',
    ];

    protected $casts = [
        'participants' => 'integer',
        'total_price'  => 'integer',
        'status'       => BookingStatus::class,
    ];

    const VALID_TRANSITIONS = [
        'pending'            => ['confirmed', 'rejected', 'expired', 'member_cancelled'],
        'confirmed'          => ['completed', 'member_cancelled', 'provider_cancelled'],
        'completed'          => [],
        'rejected'           => [],
        'expired'            => [],
        'member_cancelled'   => [],
        'provider_cancelled' => [],
    ];

    public function canTransitionTo(BookingStatus $newStatus): bool
    {
        $current = $this->status->value;
        $allowed = self::VALID_TRANSITIONS[$current] ?? [];
        return in_array($newStatus->value, $allowed);
    }

    /** @return BelongsTo<CourseSchedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(CourseSchedule::class, 'schedule_id');
    }

    /** @return BelongsTo<User, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    /** @return HasMany<BookingMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(BookingMessage::class);
    }
}
