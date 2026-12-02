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
            $t->unsignedBigInteger('recipient_id')->nullable()->change();
            $t->string('external_email_key', 64)->nullable();
            $t->foreignId('resolved_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $t->unique(['tenant_id', 'external_email_key'], 'workspace_invites_external_email_unique');
        });
    }

    public function down(): void
    {
        // Rollback must never silently erase invitations or their audit history.
        if (DB::table('workspace_member_invitations')->whereNull('recipient_id')->orWhereNotNull('resolved_by_id')->exists()) {
            throw new \LogicException('Preserve os convites e seus registros de resolução antes do rollback.');
        }
        Schema::table('workspace_member_invitations', function (Blueprint $t): void {
            $t->dropUnique('workspace_invites_external_email_unique');
            $t->dropConstrainedForeignId('resolved_by_id');
            $t->dropColumn('external_email_key');
            $t->unsignedBigInteger('recipient_id')->nullable(false)->change();
        });
    }
};
