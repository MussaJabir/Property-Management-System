<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\TenantScopedModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Operating expense against a property (or null for general overhead).
 * amount in TZS cents. Receipt photo attached via Spatie Media.
 *
 * @property int $amount cents
 * @property string $currency
 * @property Carbon $expense_date
 * @property string|null $description
 * @property int|null $recorded_by_user_id
 * @property string $approval_status
 * @property int|null $approved_by_user_id
 * @property Carbon|null $approved_at
 * @property string|null $rejection_reason
 * @property-read Property|null $property
 * @property-read ExpenseCategory|null $category
 * @property-read User|null $recordedBy
 */
class Expense extends Model implements HasMedia
{
    use Audited, HasFactory, HasUuids, InteractsWithMedia, SoftDeletes, TenantScopedModel;

    protected $fillable = [
        'property_id',
        'category_id',
        'amount',
        'currency',
        'expense_date',
        'description',
        'recorded_by_user_id',
        'approval_status',
        'approved_by_user_id',
        'approved_at',
        'rejection_reason',
    ];

    public const APPROVAL_APPROVED = 'approved';

    public const APPROVAL_PENDING = 'pending';

    public const APPROVAL_REJECTED = 'rejected';

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'expense_date' => 'date',
            'approved_at' => 'datetime',
        ];
    }

    /**
     * Only approved expenses count in reports and totals.
     *
     * @param  Builder<Expense>  $query
     * @return Builder<Expense>
     */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('approval_status', self::APPROVAL_APPROVED);
    }

    public function isPendingApproval(): bool
    {
        return $this->approval_status === self::APPROVAL_PENDING;
    }

    public function approve(int $userId): void
    {
        $this->forceFill(['approval_status' => self::APPROVAL_APPROVED, 'approved_by_user_id' => $userId, 'approved_at' => now(), 'rejection_reason' => null])->save();
    }

    public function reject(int $userId, string $reason): void
    {
        $this->forceFill(['approval_status' => self::APPROVAL_REJECTED, 'approved_by_user_id' => $userId, 'approved_at' => now(), 'rejection_reason' => $reason])->save();
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'category_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function registerMediaCollections(): void
    {
        // Single receipt photo / scan per expense.
        $this->addMediaCollection('receipt')
            ->singleFile()
            ->useDisk(config('filesystems.default'));
    }

    public function getFormattedAmountAttribute(): string
    {
        return $this->currency.' '.number_format($this->amount / 100, 0, '.', ',');
    }
}
