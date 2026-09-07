<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('faturaveis_de_teste', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('valor_centavos')->default(0);
            $table->string('codigo_servico')->nullable();
            $table->text('descricao')->nullable();
            $table->string('referencia')->nullable();
            $table->timestamp('competencia')->nullable();
            $table->boolean('pago')->default(true);
            $table->boolean('estornado')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('faturaveis_de_teste');
    }
};
