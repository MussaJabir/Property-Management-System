<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\TenantScopedModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One SMS sent (or tried) through NextSMS. Written by App\Services\Sms\Sms.
 *
 * @property int $id
 * @property string|null $tenant_id
 * @property string $purpose
 * @property string $sender
 * @property string $recipient
 * @property string $body
 * @property int $parts
 * @property string|null $price
 * @property string|null $provider_message_id
 * @property string $status
 * @property string|null $status_detail
 * @property bool $is_test
 * @property Carbon|null $delivered_at
 * @property Carbon|null $created_at
 */
class SmsMessage extends Model
{
    use TenantScopedModel;

    public const STATUS_PENDING = 'pending';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_TEST = 'test';

    protected $fillable = [
        'tenant_id', 'purpose', 'sender', 'recipient', 'body', 'parts', 'price',
        'provider_message_id', 'status', 'status_detail', 'is_test', 'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'parts' => 'integer',
            'price' => 'decimal:2',
            'is_test' => 'boolean',
            'delivered_at' => 'datetime',
        ];
    }

    /** Parts that count against an allowance: everything NextSMS accepted. */
    public function countsAgainstAllowance(): bool
    {
        return ! in_array($this->status, [self::STATUS_REJECTED], true);
    }
}
