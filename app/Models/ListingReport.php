<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\TenantScopedModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A visitor's report about a house on Kupanga Tanzania. Made on the room
 * page (inside the landlord's workspace); BJP staff handle it in the
 * console, which runs without tenancy and sees every report.
 *
 * @property int $id
 * @property string $unit_id
 * @property string $reason
 * @property string|null $note
 * @property string|null $reporter_phone
 * @property string|null $ip
 * @property string $status
 * @property Carbon|null $handled_at
 * @property Carbon|null $created_at
 * @property-read Unit|null $unit
 * @property-read Client|null $client
 */
class ListingReport extends Model
{
    use TenantScopedModel;

    public const REASON_FAKE = 'fake';

    public const REASON_BROKER = 'broker';

    public const REASON_RENTED = 'rented';

    public const REASON_OTHER = 'other';

    public const REASONS = [self::REASON_FAKE, self::REASON_BROKER, self::REASON_RENTED, self::REASON_OTHER];

    public const STATUS_NEW = 'new';

    public const STATUS_HANDLED = 'handled';

    protected $fillable = ['unit_id', 'reason', 'note', 'reporter_phone', 'ip', 'status', 'handled_at'];

    protected function casts(): array
    {
        return [
            'handled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class)->withoutGlobalScopes()->withTrashed();
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'tenant_id');
    }
}
