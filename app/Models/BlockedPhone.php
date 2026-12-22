<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A phone number BJP has blocked from listing on Kupanga Tanzania (fake
 * listings, brokers). Platform-wide, not tied to one client. E.164.
 *
 * @property int $id
 * @property string $phone
 * @property string|null $reason
 */
class BlockedPhone extends Model
{
    protected $fillable = ['phone', 'reason'];

    public static function isBlocked(string $phone): bool
    {
        return self::query()->where('phone', $phone)->exists();
    }
}
