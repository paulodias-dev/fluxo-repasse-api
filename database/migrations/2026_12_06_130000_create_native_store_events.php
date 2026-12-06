<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('native_store_events',function(Blueprint $t){
            $t->id();
            $t->string('channel',24);
            $t->char('event_hash',64);
            $t->text('reference_ciphertext')->nullable();
            $t->string('status',16);
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('available_at');
            $t->uuid('lease')->nullable();
            $t->timestamp('lease_until')->nullable();
            $t->timestamps();
            $t->unique(['channel','event_hash']);
            $t->index(['status','available_at']);
        });
    }
    public function down(): void { throw new \LogicException('Preserve a trilha de eventos de loja.'); }
};
