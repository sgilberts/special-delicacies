<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A customer may now pay their own invoice from their available credit
 * balance. The ledger keeps its existing shape and append-only rules; only the
 * actor of an `application` entry may be the customer instead of a staff user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_credit_ledger_entries', function (Blueprint $table): void {
            $table->unsignedBigInteger('actor_user_id')->nullable()->change();
        });

        Schema::table('customer_credit_ledger_entries', function (Blueprint $table): void {
            $table->foreignId('actor_customer_id')
                ->nullable()
                ->after('actor_user_id')
                ->constrained('customers', 'id', 'credit_actor_customer_fk')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_credit_ledger_entries', function (Blueprint $table): void {
            $table->dropForeign('credit_actor_customer_fk');
            $table->dropColumn('actor_customer_id');
        });

        Schema::table('customer_credit_ledger_entries', function (Blueprint $table): void {
            $table->unsignedBigInteger('actor_user_id')->nullable(false)->change();
        });
    }
};
