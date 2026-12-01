<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspace_memberships', function (Blueprint $t): void {
            $t->unsignedBigInteger('context_version')->default(1);
        });
        Schema::create('workspace_profiles', function (Blueprint $t): void {
            $t->foreignId('tenant_id')->primary()->constrained('tenants')->restrictOnDelete();
            $t->foreignId('owner_user_id')->constrained('users')->restrictOnDelete();
            $t->string('kind', 16);
            $t->foreignId('personal_owner_id')->nullable()->unique()->constrained('users')->restrictOnDelete();
            $t->uuid('request_key')->nullable();
            $t->unique(['owner_user_id', 'request_key']);
            $t->timestamps();
        });
        Schema::create('workspace_membership_roles', function (Blueprint $t): void {
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('tenant_id');
            $t->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $t->primary(['user_id', 'tenant_id', 'role_id'], 'workspace_member_role_pk');
            $t->foreign(['user_id', 'tenant_id'], 'workspace_member_role_membership_fk')
                ->references(['user_id', 'tenant_id'])->on('workspace_memberships')->cascadeOnDelete();
        });
        Schema::create('workspace_member_invitations', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('issuer_id')->constrained('users')->restrictOnDelete();
            $t->string('email_hash', 64);
            $t->string('state', 16)->default('pending');
            $t->timestamp('expires_at');
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
            $t->unique(['tenant_id', 'recipient_id']);
            $t->index(['recipient_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_member_invitations');
        Schema::dropIfExists('workspace_membership_roles');
        Schema::dropIfExists('workspace_profiles');
        Schema::table('workspace_memberships', fn (Blueprint $t) => $t->dropColumn('context_version'));
    }
};
