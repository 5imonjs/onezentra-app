<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('npn', function (Blueprint $table) {
            // File NPN terbaru memakai identifier dan barcode yang lebih
            // panjang dari skema awal. Kolom tetap nullable agar data legacy
            // tidak terpengaruh; ini hanya pelonggaran batas, bukan perubahan
            // tipe atau penghapusan data.
            $table->string('BOSnetszProductId', 50)->nullable()->change();
            $table->string('SAPszProductId', 50)->nullable()->change();
            $table->string('szBarcode', 100)->nullable()->change();
            $table->string('szBarcodeSekunder', 100)->nullable()->change();
            $table->string('szBarcodeTersier', 100)->nullable()->change();
            $table->string('szCompUomId', 50)->nullable()->change();
            $table->string('szCompUomDesc', 100)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('npn', function (Blueprint $table) {
            $table->string('BOSnetszProductId', 20)->nullable()->change();
            $table->string('SAPszProductId', 20)->nullable()->change();
            $table->string('szBarcode', 20)->nullable()->change();
            $table->string('szBarcodeSekunder', 20)->nullable()->change();
            $table->string('szBarcodeTersier', 20)->nullable()->change();
            $table->string('szCompUomId', 20)->nullable()->change();
            $table->string('szCompUomDesc', 50)->nullable()->change();
        });
    }
};
