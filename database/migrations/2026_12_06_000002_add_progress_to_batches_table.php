<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Status kegiatan agen (nama langkah, hitungan, waktu) untuk ditampilkan selama proses.
     */
    public function up(): void
    {
        Schema::table('batches', function (Blueprint $table) {
            $table->json('progress')->nullable()->after('llm_models');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('batches', function (Blueprint $table) {
            $table->dropColumn('progress');
        });
    }
};
