<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 20 (P20.1) — CRM foundation.
 *
 * Additive only. Nothing here replaces or duplicates `customers`,
 * `organisations` or `organisation_memberships`: a category is a
 * classification of a customer account, and feedback is a record about a
 * customer, not a second identity.
 *
 * C1 (owner approved): a customer may hold several categories and `individual`
 * is stored explicitly. Every existing customer therefore receives an explicit
 * `individual` assignment in this migration, recorded with source `migration`
 * so the classification is visible rather than implied.
 */
return new class extends Migration
{
    private const CATEGORIES = [
        ['slug' => 'individual', 'name' => 'Individual', 'description' => 'A private diner or individual customer account.', 'sort_order' => 10],
        ['slug' => 'corporate', 'name' => 'Corporate', 'description' => 'A contact for a corporate meal programme or corporate account.', 'sort_order' => 20],
        ['slug' => 'school', 'name' => 'School', 'description' => 'A contact for a school meal programme.', 'sort_order' => 30],
        ['slug' => 'event', 'name' => 'Event', 'description' => 'An event catering customer.', 'sort_order' => 40],
        ['slug' => 'vip', 'name' => 'VIP', 'description' => 'A customer the restaurant treats as a priority guest.', 'sort_order' => 50],
    ];

    public function up(): void
    {
        Schema::create('customer_categories', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 40)->unique();
            $table->string('name', 80);
            $table->string('description', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['is_active', 'sort_order'], 'customer_categories_active_order');
        });

        Schema::create('customer_category_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('customer_category_id')->constrained('customer_categories')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 20)->default('staff');
            $table->timestamp('assigned_at')->useCurrent();
            $table->timestamps();
            $table->unique(['customer_id', 'customer_category_id'], 'customer_category_unique');
            $table->index(['customer_category_id', 'customer_id'], 'customer_category_lookup');
        });

        Schema::create('customer_feedback', function (Blueprint $table) {
            $table->id();
            // C2 (owner approved): only an authenticated customer may submit
            // feedback, so the customer is always recorded.
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('organisation_id')->nullable()->constrained('organisations')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('catering_request_id')->nullable()->constrained('catering_requests')->nullOnDelete();
            $table->foreignId('reservation_id')->nullable()->constrained('reservations')->nullOnDelete();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->text('comment')->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('source', 20)->default('portal');
            $table->timestamp('submitted_at')->useCurrent();
            $table->foreignId('moderated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('moderated_at')->nullable();
            $table->string('moderation_note', 500)->nullable();
            $table->text('response_body')->nullable();
            $table->foreignId('responded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'submitted_at'], 'customer_feedback_customer_history');
            $table->index(['status', 'submitted_at'], 'customer_feedback_moderation_queue');
        });

        Schema::create('customer_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->text('body');
            $table->boolean('is_pinned')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['customer_id', 'created_at'], 'customer_notes_history');
        });

        $now = now();
        foreach (self::CATEGORIES as $category) {
            DB::table('customer_categories')->insert($category + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }

        // C1: `individual` is an explicit assignment, never an implied default.
        $individualId = DB::table('customer_categories')->where('slug', 'individual')->value('id');
        DB::table('customers')->orderBy('id')->chunkById(500, function ($customers) use ($individualId, $now): void {
            $rows = [];
            foreach ($customers as $customer) {
                $rows[] = [
                    'customer_id' => $customer->id,
                    'customer_category_id' => $individualId,
                    'assigned_by' => null,
                    'source' => 'migration',
                    'assigned_at' => $customer->created_at ?? $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            if ($rows !== []) {
                DB::table('customer_category_assignments')->insert($rows);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_notes');
        Schema::dropIfExists('customer_feedback');
        Schema::dropIfExists('customer_category_assignments');
        Schema::dropIfExists('customer_categories');
    }
};
