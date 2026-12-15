<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pengecualian email per user (opt-out). Satu baris = satu user yang tidak
     * boleh menerima email untuk pasangan dokumen + trigger tertentu. Sentinel
     * `*` dipakai (bukan NULL) agar unique index benar-benar menolak duplikat
     * — di MySQL beberapa baris NULL dianggap berbeda.
     */
    public function up(): void
    {
        Schema::create('email_opt_outs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('document_type', 50)->default('*');
            $table->string('trigger', 50)->default('*');
            $table->timestamps();

            $table->unique(['user_id', 'document_type', 'trigger'], 'email_opt_outs_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_opt_outs');
    }
};
