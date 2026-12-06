<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Aksi pengganti pilihan pengguna saat review. Hanya enum, jadi termasuk kolom kekal.
     */
    public function up(): void
    {
        Schema::table('batch_plan_items', function (Blueprint $table) {
            $table->string('chosen_action', 32)->nullable()->after('action');
            $table->boolean('chosen_also_archive')->nullable()->after('chosen_action');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('batch_plan_items', function (Blueprint $table) {
            $table->dropColumn(['chosen_action', 'chosen_also_archive']);
        });
    }
};
