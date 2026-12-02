<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('fcm_devices', function (Blueprint $t): void {
            $t->id();
            $t->uuid('device_id')->unique();
            $t->string('token_hash',64)->unique();
            $t->text('token_ciphertext')->nullable();
            $t->timestamp('revoked_at')->nullable()->index();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->unsignedBigInteger('auth_version');
            $t->string('platform',16);
            $t->unsignedBigInteger('notification_cursor')->default(0);
            $t->timestamp('expires_at')->index();
            $t->timestamps();
            $t->index(['user_id','tenant_id']);
        });
    }
    public function down(): void { Schema::dropIfExists('fcm_devices'); }
};
