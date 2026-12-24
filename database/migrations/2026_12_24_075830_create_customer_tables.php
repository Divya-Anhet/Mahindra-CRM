<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 150);
            $table->string('mobile', 16)->nullable()->unique();
            $table->string('address', 500)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->foreignId('stand_id')->nullable()->constrained('auto_stands')->restrictOnDelete();
            $table->foreignId('lead_id')->nullable()->unique()->constrained('leads')->restrictOnDelete();
            $table->foreignId('salesperson_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('source', 16);
            $table->timestamp('anonymized_at')->nullable();
            $table->timestamps();
        });

        Schema::create('customer_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('salesperson_id')->constrained('users')->restrictOnDelete();
            $table->date('allocated_for');
            $table->string('source', 16);
            $table->foreignId('allocated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['salesperson_id', 'allocated_for']);
            $table->index(['customer_id', 'ended_at']);
        });

        Schema::create('customer_visits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('salesperson_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('visited_at');
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->text('notes')->nullable();
            $table->char('submission_key', 36)->unique();
            $table->timestamps();
            $table->index(['salesperson_id', 'visited_at']);
            $table->index(['customer_id', 'visited_at']);
        });

        Schema::create('customer_imports', function (Blueprint $table): void {
            $table->id();
            $table->string('file_name', 255);
            $table->string('status', 16)->default('review')->index();
            $table->json('summary')->nullable();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('customer_import_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_import_id')->constrained('customer_imports')->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->string('name', 150)->nullable();
            $table->string('mobile', 40)->nullable();
            $table->string('address', 500)->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('stand_name', 150)->nullable();
            $table->foreignId('stand_id')->nullable()->constrained('auto_stands')->nullOnDelete();
            $table->string('state', 16);
            $table->string('issue', 255)->nullable();
            $table->index(['customer_import_id', 'state', 'row_number']);
        });

        // Every existing enquiry gets a customer record, so an imported number links to it instead of duplicating it.
        DB::statement(<<<'SQL'
            INSERT INTO customers (name, mobile, address, lat, lng, stand_id, lead_id, salesperson_id, source, created_at, updated_at)
            SELECT name, wa_number, LEFT(location_description, 500), latitude, longitude, stand_id, id, salesperson_id, 'enquiry', created_at, created_at
            FROM leads WHERE wa_number IS NOT NULL AND anonymized_at IS NULL
            SQL);
        DB::statement(<<<'SQL'
            INSERT INTO customer_allocations (customer_id, salesperson_id, allocated_for, source, created_at, updated_at)
            SELECT id, salesperson_id, DATE(CONVERT_TZ(created_at, '+00:00', '+05:30')), 'enquiry', created_at, created_at
            FROM customers WHERE salesperson_id IS NOT NULL
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_import_rows');
        Schema::dropIfExists('customer_imports');
        Schema::dropIfExists('customer_visits');
        Schema::dropIfExists('customer_allocations');
        Schema::dropIfExists('customers');
    }
};
