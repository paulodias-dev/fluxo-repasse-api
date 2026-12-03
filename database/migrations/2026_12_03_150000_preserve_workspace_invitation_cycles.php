<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspace_member_invitations', function (Blueprint $t): void {
            $t->unsignedBigInteger('reactivation_version')->nullable();
            $t->index(['tenant_id', 'recipient_id'], 'workspace_invites_recipient_lookup');
            $t->index(['tenant_id', 'email_hash', 'state'], 'workspace_invites_pending_lookup');
        });
        Schema::table('workspace_member_invitations', function (Blueprint $t): void {
            $t->dropUnique('workspace_member_invitations_tenant_id_recipient_id_unique');
            $t->dropUnique('workspace_invites_external_email_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('workspace_member_invitations')->whereNotNull('reactivation_version')->exists()
            || DB::table('workspace_member_invitations')->whereNotNull('recipient_id')->groupBy('tenant_id', 'recipient_id')->havingRaw('COUNT(*) > 1')->selectRaw('tenant_id, recipient_id')->first()
            || DB::table('workspace_member_invitations')->whereNotNull('external_email_key')->groupBy('tenant_id', 'external_email_key')->havingRaw('COUNT(*) > 1')->selectRaw('tenant_id, external_email_key')->first()) {
            throw new \LogicException('Rollback exige preservar o histórico dos convites.');
        }
        Schema::table('workspace_member_invitations', function (Blueprint $t): void {
            $t->unique(['tenant_id', 'recipient_id']);
            $t->unique(['tenant_id', 'external_email_key'], 'workspace_invites_external_email_unique');
        });
        Schema::table('workspace_member_invitations', function (Blueprint $t): void {
            $t->dropIndex('workspace_invites_recipient_lookup');
            $t->dropIndex('workspace_invites_pending_lookup');
            $t->dropColumn('reactivation_version');
        });
    }
};
