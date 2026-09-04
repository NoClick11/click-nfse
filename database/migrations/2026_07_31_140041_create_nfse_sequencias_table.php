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
        // Numeração sequencial da DPS por ambiente e série.
        //
        // O número não pode ser reutilizado (regra E0014), mas a legislação da NFS-e
        // Nacional admite lacunas na sequência. Isso permite alocar o número e
        // persistir a nota antes de qualquer chamada HTTP: se o envio falhar, o
        // retry reaproveita o mesmo número em vez de queimar outro.
        Schema::create('nfse_sequencias', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('ambiente'); // 1 = Produção, 2 = Homologação
            $table->string('serie', 5);
            $table->unsignedBigInteger('ultimo_numero')->default(0);
            $table->timestamps();

            $table->unique(['ambiente', 'serie']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('nfse_sequencias');
    }
};
