<?php

declare(strict_types=1);

use App\Authorization\OperatorPermissions;
use App\Models\Client;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Approval limits: the "approve above the limit" permission (given to every
 * owner), the managing director and technician roles in every workspace, and
 * an approval status on expenses. Existing expenses count as approved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            // approved | pending | rejected
            $table->string('approval_status', 20)->default('approved');
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->index(['tenant_id', 'approval_status']);
        });

        $registrar = app(PermissionRegistrar::class);
        Permission::findOrCreate(OperatorPermissions::APPROVE_ABOVE_LIMIT, 'web');
        $registrar->forgetCachedPermissions();

        Client::query()->each(function (Client $client) use ($registrar): void {
            $registrar->setPermissionsTeamId($client->getKey());

            // Add to owners without touching permissions a client customised.
            Role::query()->where('name', 'owner')->where('guard_name', 'web')->where('tenant_id', $client->getKey())
                ->first()?->givePermissionTo(OperatorPermissions::APPROVE_ABOVE_LIMIT);

            foreach (['managing-director', 'technician'] as $roleName) {
                Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web', 'tenant_id' => $client->getKey()])
                    ->syncPermissions(OperatorPermissions::forRole($roleName));
            }
        });

        $registrar->setPermissionsTeamId(null);
        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        Role::query()->whereIn('name', ['managing-director', 'technician'])->where('guard_name', 'web')->delete();
        Permission::query()->where('name', OperatorPermissions::APPROVE_ABOVE_LIMIT)->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'approval_status']);
            $table->dropConstrainedForeignId('approved_by_user_id');
            $table->dropColumn(['approval_status', 'approved_at', 'rejection_reason']);
        });
    }
};
