<?php

declare(strict_types=1);

namespace App\Support;

use App\Authorization\OperatorPermissions;
use App\Models\Client;
use App\Models\User;
use Spatie\Permission\PermissionRegistrar;

/**
 * Amounts above which an expense or a maintenance work order needs approval
 * by someone allowed to approve above the limit (the owner or a managing
 * director), and never by the person who asked for it. Off until set
 * (Settings → Billing → Approval limits).
 */
final class ApprovalLimits
{
    public const EXPENSE = 'approval_limit_expense';

    public const WORK_ORDER = 'approval_limit_work_order';

    /** The limit in cents, or null when off. */
    public static function limit(?Client $client, string $kind): ?int
    {
        $value = $client?->settings[$kind] ?? null;

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    public static function exceeds(?Client $client, string $kind, ?int $amountCents): bool
    {
        $limit = self::limit($client, $kind);

        return $limit !== null && $amountCents !== null && $amountCents > $limit;
    }

    public static function canApproveAboveLimit(?User $user): bool
    {
        if ($user === null || ! $user->tenant_id) {
            return false;
        }
        app(PermissionRegistrar::class)->setPermissionsTeamId($user->tenant_id);

        return $user->can(OperatorPermissions::APPROVE_ABOVE_LIMIT);
    }

    /**
     * Why $user may not approve something above the limit that $requestedBy
     * asked for, or null when they may.
     */
    public static function refusal(?User $user, ?int $requestedBy): ?string
    {
        if (! self::canApproveAboveLimit($user)) {
            return __('This is above your approval limit: the owner or a managing director must approve it.');
        }
        if ($requestedBy !== null && $user !== null && $user->id === $requestedBy) {
            return __('You asked for this, so someone else must approve it.');
        }

        return null;
    }
}
