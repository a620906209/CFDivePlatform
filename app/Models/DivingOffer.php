<?php

namespace App\Models;

use App\Enums\VerificationStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class DivingOffer extends Model
{
    public $timestamps = false;

    protected $table = 'diving_offers';

    protected $fillable = [
        'provider_id',
        'title',
        'location',
        'spot',
        'rating',
        'reviews',
        'price',
        'badges',
        'description',
        'tag',
        'region',
        'cover_image',
    ];

    protected $casts = [
        'badges' => 'array',
        'rating' => 'float',
        'price' => 'integer',
        'reviews' => 'integer',
    ];

    protected static function booted(): void
    {
        static::deleting(function ($offer) {
            Storage::disk('public')->deleteDirectory("offers/{$offer->id}");
        });
    }

    public function getCoverImageUrlAttribute(): ?string
    {
        return $this->cover_image
            ? Storage::disk('public')->url($this->cover_image)
            : null;
    }

    /** @return BelongsTo<User, $this> */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_id');
    }

    /**
     * 公開端點可見性：未通過審核（approved）或已停用教練的課程不對外曝光。
     * provider_id 為 null 的課程（平台自有資料）不受此限制。
     */
    public function scopeVisibleToPublic(Builder $query): Builder
    {
        return $query->where(function (Builder $visible) {
            $visible->whereNull('provider_id')
                ->orWhereHas('provider', fn (Builder $provider) => $provider
                    ->where('is_active', true)
                    ->whereHas('providerProfile', fn (Builder $profile) => $profile->where('verification_status', VerificationStatus::Approved->value)));
        });
    }

    /** @return HasMany<CourseSchedule, $this> */
    public function schedules(): HasMany
    {
        return $this->hasMany(CourseSchedule::class, 'diving_offer_id');
    }

    /** @return HasMany<CourseImage, $this> */
    public function courseImages(): HasMany
    {
        return $this->hasMany(CourseImage::class)->orderBy('sort_order');
    }

    /** @return HasMany<Review, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }
}
