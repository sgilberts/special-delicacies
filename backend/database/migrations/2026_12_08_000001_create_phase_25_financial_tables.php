<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 25 — advanced financial management records.
 *
 * Purely additive classification and control records around the canonical
 * financial tables. No existing table is altered and no historical financial
 * row is rewritten. There is no second ledger, payment table, invoice balance
 * or refund path here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('category_type', 16);
            $table->string('code', 40);
            $table->string('name', 120);
            $table->string('description', 255)->nullable();
            $table->boolean('is_active')->default(true);
            // Reserved for categories the application itself depends on. Phase
            // 25 seeds none, so every row here is owner-defined.
            $table->boolean('is_system')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['category_type', 'code'], 'financial_categories_type_code_unique');
            $table->index(['category_type', 'is_active', 'name'], 'financial_categories_list');
        });

        Schema::create('financial_category_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('financial_category_id')->constrained('financial_categories')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 20);
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['financial_category_id', 'created_at'], 'financial_category_events_order');
        });

        Schema::create('cost_centres', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('description', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['is_active', 'name'], 'cost_centres_list');
        });

        Schema::create('cost_centre_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('cost_centre_id')->constrained('cost_centres')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 20);
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['cost_centre_id', 'created_at'], 'cost_centre_events_order');
        });

        Schema::create('customer_credit_limits', function (Blueprint $table): void {
            $table->id();
            // Exactly one payer scope is enforced by the service; a nullable
            // pair keeps both customer and organisation limits in one table.
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->foreignId('organisation_id')->nullable()->constrained('organisations')->restrictOnDelete();
            $table->char('currency', 3)->default('GHS');
            $table->string('status', 20)->default('pending');
            $table->decimal('limit_amount', 14, 2);
            $table->date('effective_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('proposed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('proposed_at');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'status'], 'customer_credit_limits_customer_status');
            $table->index(['organisation_id', 'status'], 'customer_credit_limits_org_status');
            $table->index(['status', 'currency'], 'customer_credit_limits_status_currency');
        });

        Schema::create('customer_credit_limit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_credit_limit_id')->constrained('customer_credit_limits')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 30);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->decimal('limit_amount', 14, 2)->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['customer_credit_limit_id', 'created_at'], 'customer_credit_limit_events_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_credit_limit_events');
        Schema::dropIfExists('customer_credit_limits');
        Schema::dropIfExists('cost_centre_events');
        Schema::dropIfExists('cost_centres');
        Schema::dropIfExists('financial_category_events');
        Schema::dropIfExists('financial_categories');
    }
};
