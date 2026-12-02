<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::create('platform_mfa_credentials',function(Blueprint $t){
            $t->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $t->text('secret_ciphertext');$t->char('enrollment_jwt_hash',64)->nullable();$t->timestamp('enrollment_expires_at')->nullable();
            $t->timestamp('confirmed_at')->nullable();$t->unsignedBigInteger('last_counter')->nullable();$t->json('recovery_hashes')->nullable();$t->timestamps();
        });
        Schema::create('platform_mfa_grants',function(Blueprint $t){
            $t->char('token_hash',64)->primary();$t->foreignId('user_id')->constrained('users')->cascadeOnDelete();$t->char('jwt_hash',64);$t->timestamp('expires_at')->index();$t->timestamp('created_at');$t->index(['user_id','jwt_hash']);
        });
    }
    public function down():void {throw new \LogicException('Não remova credenciais MFA por rollback automático.');}
};
