<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\TenantScopedModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A sender name a client asked for. Moves requested → pending (BJP has
 * registered it in NextSMS) → approved or rejected, as NextSMS reports it.
 *
 * @property int $id
 * @property string $tenant_id
 * @property string $name
 * @property string $status
 * @property bool $is_current
 * @property string|null $rejection_reason
 * @property int|null $requested_by_user_id
 * @property Carbon|null $decided_at
 * @property Carbon|null $created_at
 * @property-read Client|null $client
 * @property-read User|null $requestedBy
 */
class SmsSenderName extends Model
{
    use Audited, TenantScopedModel;

    public const STATUS_REQUESTED = 'requested';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /** NextSMS sender names: 3 to 11 letters, digits or spaces, starting with a letter. */
    public const PATTERN = '/^[A-Za-z][A-Za-z0-9 ]{2,10}$/';

    /** @var array<string, mixed> */
    protected $attributes = ['status' => self::STATUS_REQUESTED, 'is_current' => false];

    protected $fillable = ['tenant_id', 'name', 'status', 'is_current', 'rejection_reason', 'requested_by_user_id', 'decided_at'];

    protected function casts(): array
    {
        return ['is_current' => 'boolean', 'decided_at' => 'datetime'];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'tenant_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    /** @return array<string, string> */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_REQUESTED => __('Requested'),
            self::STATUS_PENDING => __('Waiting for the networks'),
            self::STATUS_APPROVED => __('Approved'),
            self::STATUS_REJECTED => __('Rejected'),
        ];
    }

    public function statusLabel(): string
    {
        return self::statusLabels()[$this->status] ?? $this->status;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::STATUS_REQUESTED, self::STATUS_PENDING], true);
    }

    /** The approved name a client's SMS go out under, or null. */
    public static function currentFor(string $clientId): ?string
    {
        $name = self::query()->withoutGlobalScopes()
            ->where('tenant_id', $clientId)
            ->where('status', self::STATUS_APPROVED)
            ->where('is_current', true)
            ->value('name');

        return is_string($name) ? $name : null;
    }

    /** The client's request still waiting for an outcome, if any. */
    public static function openFor(string $clientId): ?self
    {
        return self::query()->withoutGlobalScopes()
            ->where('tenant_id', $clientId)
            ->whereIn('status', [self::STATUS_REQUESTED, self::STATUS_PENDING])
            ->latest('id')
            ->first();
    }

    /** BJP registered the name in NextSMS; now waiting for the mobile networks. */
    public function markPending(): void
    {
        $this->guardOpen();
        $this->status = self::STATUS_PENDING;
        $this->save();
    }

    /** Approved by the networks: this becomes the client's sender name. */
    public function approve(): void
    {
        $this->guardOpen();

        DB::transaction(function (): void {
            self::query()->withoutGlobalScopes()
                ->where('tenant_id', $this->tenant_id)
                ->whereKeyNot($this->getKey())
                ->where('is_current', true)
                ->update(['is_current' => false]);

            $this->status = self::STATUS_APPROVED;
            $this->is_current = true;
            $this->decided_at = now();
            $this->save();
        });
    }

    public function reject(string $reason): void
    {
        $this->guardOpen();
        $this->status = self::STATUS_REJECTED;
        $this->rejection_reason = $reason;
        $this->decided_at = now();
        $this->save();
    }

    private function guardOpen(): void
    {
        if (! $this->isOpen()) {
            throw new RuntimeException(__('This sender name was already decided.'));
        }
    }
}
