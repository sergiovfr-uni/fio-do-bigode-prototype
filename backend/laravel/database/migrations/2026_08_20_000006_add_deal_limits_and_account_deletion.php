<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('plans', 'active_deal_limit')) {
            Schema::table('plans', function (Blueprint $table) {
                $table->unsignedInteger('active_deal_limit')->default(1)->after('active_listing_limit');
            });
        }

        if (! Schema::hasTable('account_deletion_requests')) {
            Schema::create('account_deletion_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('status', 20)->default('pending');
                $table->string('reason', 500)->nullable();
                $table->timestamp('requested_at');
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_deletion_requests');
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn('active_deal_limit');
        });
    }
};
