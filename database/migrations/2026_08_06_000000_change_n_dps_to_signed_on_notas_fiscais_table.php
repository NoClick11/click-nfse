<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // n_dps precisa aceitar valores negativos: notas INAPTA não reservam
        // número real na sequência e usam -pagamento_id para permanecerem
        // únicas entre si sem colidir com números de DPS reais (sempre > 0).
        DB::statement('ALTER TABLE notas_fiscais MODIFY n_dps BIGINT NOT NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE notas_fiscais MODIFY n_dps BIGINT UNSIGNED NOT NULL');
    }
};
