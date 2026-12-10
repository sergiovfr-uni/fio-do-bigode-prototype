<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // MySQL may have committed earlier statements in an interrupted migration.
        if (! Schema::hasColumn('plans', 'direct_deal_limit')) {
            Schema::table('plans', fn (Blueprint $t) => $t->unsignedInteger('direct_deal_limit')->default(1)->after('active_listing_limit'));
        }
        if (! Schema::hasColumn('users', 'account_status')) {
            Schema::table('users', fn (Blueprint $t) => $t->string('account_status', 20)->default('active')->after('reputation_score'));
        }
        if (! Schema::hasColumn('users', 'deletion_requested_at')) {
            Schema::table('users', fn (Blueprint $t) => $t->timestamp('deletion_requested_at')->nullable()->after('account_status'));
        }
        if (! Schema::hasColumn('deals', 'title')) {
            Schema::table('deals', fn (Blueprint $t) => $t->string('title', 180)->nullable()->after('origin'));
        }
        if (! Schema::hasColumn('deals', 'description')) {
            Schema::table('deals', fn (Blueprint $t) => $t->text('description')->nullable()->after('title'));
        }

        if (! Schema::hasTable('deal_invitations')) {
            Schema::create('deal_invitations', function (Blueprint $t) {
                $t->id();
                $t->string('code', 12)->unique();
                $t->foreignId('created_by')->constrained('users');
                $t->string('initiator_role', 10)->default('seller');
                $t->string('invitee_name', 160)->nullable();
                $t->string('invitee_email')->nullable();
                $t->string('invitee_phone', 20)->nullable();
                $t->string('title', 180);
                $t->text('description');
                $t->decimal('total_amount', 14, 2);
                $t->decimal('down_payment', 14, 2)->default(0);
                $t->unsignedSmallInteger('installments')->default(1);
                $t->decimal('monthly_interest', 7, 4)->default(0);
                $t->string('status', 20)->default('pending');
                $t->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('accepted_at')->nullable();
                $t->timestamp('expires_at')->nullable();
                $t->timestamps();
            });
        }

        // The preceding migration owns this table. Preserve existing requests.
        if (! Schema::hasColumn('account_deletion_requests', 'processed_at')) {
            Schema::table('account_deletion_requests', fn (Blueprint $t) => $t->timestamp('processed_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('account_deletion_requests', 'processed_at')) {
            Schema::table('account_deletion_requests', fn (Blueprint $t) => $t->dropColumn('processed_at'));
        }
        Schema::dropIfExists('deal_invitations');
        Schema::table('deals', function (Blueprint $t) { $t->dropColumn(['title','description']); });
        Schema::table('users', function (Blueprint $t) { $t->dropColumn(['account_status','deletion_requested_at']); });
        Schema::table('plans', function (Blueprint $t) { $t->dropColumn('direct_deal_limit'); });
    }
};