<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 120);
            $table->decimal('default_waiver_percent', 5, 2)->default(0);
            $table->boolean('requires_reference')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->timestamps();
        });

        Schema::table('service_tariffs', function (Blueprint $table): void {
            $table->foreignId('ward_id')->nullable()->after('category')->constrained('wards')->nullOnDelete();
            $table->foreignId('lab_test_catalog_id')->nullable()->after('ward_id')->constrained('lab_test_catalog')->nullOnDelete();
            $table->foreignId('medication_id')->nullable()->after('lab_test_catalog_id')->constrained('medications')->nullOnDelete();
            $table->string('doctor_share_type', 16)->default('none')->after('unit_price_pkr'); // none, fixed, percentage
            $table->decimal('doctor_share_value', 10, 2)->default(0)->after('doctor_share_type');
            $table->string('notes', 255)->nullable()->after('is_active');
        });

        Schema::create('service_tariff_category_rates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_tariff_id')->constrained('service_tariffs')->cascadeOnDelete();
            $table->foreignId('billing_category_id')->constrained('billing_categories')->cascadeOnDelete();
            $table->decimal('override_price_pkr', 10, 2)->nullable();
            $table->string('doctor_share_type', 16)->nullable(); // null = inherit tariff default; none, fixed, percentage
            $table->decimal('doctor_share_value', 10, 2)->nullable();
            $table->timestamps();

            $table->unique(['service_tariff_id', 'billing_category_id'], 'tariff_category_unique');
        });

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->foreignId('performing_doctor_user_id')->nullable()->after('service_tariff_id')->constrained('users')->nullOnDelete();
            $table->decimal('base_unit_price_pkr', 10, 2)->default(0)->after('quantity');
            $table->decimal('doctor_share_pkr', 12, 2)->default(0)->after('line_total_pkr');
            $table->decimal('hospital_share_pkr', 12, 2)->default(0)->after('doctor_share_pkr');
        });

        Schema::create('patient_advances', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('receipt_number', 32)->unique();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('ipd_admission_id')->nullable()->constrained('ipd_admissions')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->string('entry_type', 24); // deposit, applied, refund
            $table->string('payment_method', 32); // cash, card, bank_transfer, advance
            $table->decimal('amount_pkr', 12, 2); // positive for deposit, negative for applied/refund
            $table->string('reference_note', 255)->nullable();
            $table->foreignId('recorded_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at');

            $table->index(['patient_id', 'recorded_at']);
            $table->index('invoice_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_advances');

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('performing_doctor_user_id');
            $table->dropColumn(['base_unit_price_pkr', 'doctor_share_pkr', 'hospital_share_pkr']);
        });

        Schema::dropIfExists('service_tariff_category_rates');

        Schema::table('service_tariffs', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('ward_id');
            $table->dropConstrainedForeignId('lab_test_catalog_id');
            $table->dropConstrainedForeignId('medication_id');
            $table->dropColumn(['doctor_share_type', 'doctor_share_value', 'notes']);
        });

        Schema::dropIfExists('billing_categories');
    }
};
