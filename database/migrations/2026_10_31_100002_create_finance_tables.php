<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Semua uang = bigInteger unsigned rupiah (rules/04). Tidak ada float/decimal. */
return new class extends Migration
{
    public function up(): void
    {
        // Golongan UKT mahasiswa (opsional); dipakai pemilihan tarif. Bukan bagian impor CSV Sesi 1.
        Schema::table('students', function (Blueprint $table) {
            $table->string('ukt_group', 10)->nullable()->after('cohort');
        });

        Schema::create('fee_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('fee_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fee_type_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_program_id')->constrained()->restrictOnDelete();
            // 0 = semua angkatan; '' = semua golongan. Nilai non-null supaya UNIQUE bekerja di MySQL dan SQLite.
            $table->unsignedSmallInteger('cohort')->default(0);
            $table->string('ukt_group', 10)->default('');
            $table->unsignedBigInteger('amount');
            $table->timestamps();
            $table->unique(['fee_type_id', 'study_program_id', 'cohort', 'ukt_group'], 'fee_rates_scope_unique');
        });

        Schema::create('invoice_generation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('academic_period_id')->constrained()->restrictOnDelete();
            $table->foreignId('fee_type_id')->constrained()->restrictOnDelete();
            $table->foreignId('study_program_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('cohort')->nullable();
            $table->date('due_date');
            $table->string('status', 20)->default('antre');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('eligible_count')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('skipped_existing_count')->default(0);
            $table->unsignedInteger('no_rate_count')->default(0);
            $table->json('report')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->restrictOnDelete();
            $table->foreignId('academic_period_id')->constrained()->restrictOnDelete();
            $table->foreignId('fee_type_id')->constrained()->restrictOnDelete();
            $table->string('description', 200); // snapshot
            $table->unsignedBigInteger('amount'); // snapshot
            $table->unsignedBigInteger('paid_amount')->default(0); // turunan: diubah dalam transaksi pembayaran
            $table->date('due_date');
            $table->string('status', 30)->default('belum_bayar');
            $table->text('cancel_reason')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('generation_run_id')->nullable()->constrained('invoice_generation_runs')->restrictOnDelete();
            $table->timestamps();
            // Dasar idempotensi generate massal (rules/07 §2).
            $table->unique(['student_id', 'academic_period_id', 'fee_type_id']);
            $table->index(['academic_period_id', 'status']);
            $table->index(['status', 'due_date']);
        });

        Schema::create('virtual_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->string('number', 30)->unique();
            $table->string('provider', 30);
            $table->string('status', 20)->default('aktif');
            // = invoice_id selama VA aktif, selain itu NULL. UNIQUE => satu VA aktif per tagihan, dijaga database.
            $table->unsignedBigInteger('active_invoice_id')->nullable()->unique();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['invoice_id', 'status']);
        });

        Schema::create('installment_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('installment_plan_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('seq');
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('paid_amount')->default(0);
            $table->date('due_date');
            $table->timestamps();
            $table->unique(['installment_plan_id', 'seq']);
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('provider', 30);
            $table->string('provider_ref', 100);
            $table->string('va_number', 30);
            $table->unsignedBigInteger('amount');
            $table->timestamp('paid_at');
            $table->date('paid_on'); // tanggal kampus saat dibayar: dasar laporan harian (SQL, bukan PHP)
            $table->string('status', 30);
            $table->string('reconcile_reason', 40)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('reconciled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reconciled_at')->nullable();
            $table->json('raw')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'provider_ref']);
            $table->index('invoice_id');
            $table->index(['paid_on', 'status']);
            $table->index('status');
        });

        Schema::create('dispensations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->text('reason');
            $table->date('requested_due_date')->nullable();
            $table->string('stage', 20)->default('kaprodi');
            $table->string('status', 20)->default('diproses');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'stage']);
            $table->index('invoice_id');
        });

        Schema::create('dispensation_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispensation_id')->constrained()->restrictOnDelete();
            $table->string('stage', 20);
            $table->string('decision', 10);
            $table->text('note')->nullable();
            $table->foreignId('decided_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at');
            $table->timestamps();
            $table->unique(['dispensation_id', 'stage']);
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type', 60);
            $table->string('title', 150);
            $table->text('body');
            $table->json('data')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'read_at']);
        });
    }

    public function down(): void
    {
        foreach (['notifications', 'dispensation_decisions', 'dispensations', 'payments', 'installments', 'installment_plans',
            'virtual_accounts', 'invoices', 'invoice_generation_runs', 'fee_rates', 'fee_types'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn('ukt_group');
        });
    }
};
