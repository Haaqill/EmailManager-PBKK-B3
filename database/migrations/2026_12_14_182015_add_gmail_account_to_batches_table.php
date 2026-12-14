<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Alamat Gmail yang terhubung saat batch dimulai, untuk tautan "Buka di Gmail" (authuser)
     * di laporan. Null bila agen tidak mengetahuinya.
     */
    public function up(): void
    {
        Schema::table('batches', function (Blueprint $table) {
            $table->string('gmail_account', 254)->nullable()->after('filters');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('batches', function (Blueprint $table) {
            $table->dropColumn('gmail_account');
        });
    }
};
