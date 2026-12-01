<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('state', 16);
            $table->string('origin', 24);
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'tenant_id']);
            $table->index(['tenant_id', 'state', 'user_id'], 'workspace_membership_tenant_state_user');
        });

        // Preserve the exact existing tenant association, including inactive users.
        // An inactive identity is not an active session. Closed profiles never gain a grant.
        DB::table('workspace_memberships')->insertUsing(
            ['user_id', 'tenant_id', 'state', 'origin', 'joined_at', 'revoked_at', 'created_at', 'updated_at'],
            DB::table('users')->select([
                'id', 'tenant_id',
                DB::raw("CASE WHEN privacy_closed_at IS NULL THEN 'active' ELSE 'revoked' END"),
                DB::raw("'legacy'"),
                'created_at', 'privacy_closed_at',
                DB::raw('CURRENT_TIMESTAMP'), DB::raw('CURRENT_TIMESTAMP'),
            ])
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_memberships');
    }
};
