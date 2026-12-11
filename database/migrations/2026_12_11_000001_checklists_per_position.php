<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Checklist per jabatan per hari (diisi HOD / supervisor / Administrator): employee_id kosong.
 * Unik satu jabatan per tanggal lewat kolom turunan virtual (stored ditolak karena position_id FK nullOnDelete; MySQL membolehkan banyak NULL pada indeks unik biasa).
 * Checklist lama per staff tetap ada dan terbaca.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('checklists', function (Blueprint $table) {
            $table->foreignId('employee_id')->nullable()->change();
            $table->unsignedBigInteger('position_day')->nullable()->virtualAs('if(employee_id is null, position_id, null)');
            $table->unique(['position_day', 'date'], 'checklists_position_day_unique');
        });
    }

    public function down(): void
    {
        Schema::table('checklists', function (Blueprint $table) {
            $table->dropUnique('checklists_position_day_unique');
            $table->dropColumn('position_day');
        });
    }
};
