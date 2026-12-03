<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('saas_subscriptions',function(Blueprint $t){
            $t->foreignUuid('superseded_by_subscription_id')->nullable()->constrained('saas_subscriptions')->restrictOnDelete();
        });
    }
    public function down(): void {
        throw new \LogicException('Preserve a cadeia histórica de substituições antes de rollback.');
    }
};
