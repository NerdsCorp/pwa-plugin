<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('pwa_push_subscriptions') || Schema::hasColumn('pwa_push_subscriptions', 'client_type')) {
            return;
        }

        Schema::table('pwa_push_subscriptions', function (Blueprint $table): void {
            $table->string('client_type', 32)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('pwa_push_subscriptions') && Schema::hasColumn('pwa_push_subscriptions', 'client_type')) {
            Schema::table('pwa_push_subscriptions', function (Blueprint $table): void {
                $table->dropColumn('client_type');
            });
        }
    }
};
