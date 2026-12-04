<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Vários emitentes no mesmo banco.
     *
     * Cada emitente (CNPJ) tem a própria numeração de DPS: a rejeição E0014 olha
     * série, número, município e inscrição federal, então dois CNPJs podem usar
     * o mesmo número sem conflito na Sefin — e não podem disputar o mesmo
     * contador aqui. As linhas existentes ficam com o emitente do config.
     */
    public function up(): void
    {
        Schema::table('nfse_sequencias', function (Blueprint $table) {
            $table->string('emitente', 64)->default('padrao')->after('id');
        });

        Schema::table('nfse_sequencias', function (Blueprint $table) {
            $table->dropUnique(['ambiente', 'serie']);
            $table->unique(['emitente', 'ambiente', 'serie']);
        });

        Schema::table('notas_fiscais', function (Blueprint $table) {
            $table->string('emitente', 64)->default('padrao')->after('id')->index();

            // Dados fiscais da nota cancelada quando ela é substituída por uma
            // nova emissão do mesmo faturável (NfseEmissaoService::emitirNovamente).
            $table->json('versoes_anteriores')->nullable();
        });

        Schema::table('notas_fiscais', function (Blueprint $table) {
            $table->dropUnique(['ambiente', 'serie', 'n_dps']);
            $table->unique(['emitente', 'ambiente', 'serie', 'n_dps']);
        });
    }

    /**
     * Com mais de um emitente, números iguais em CNPJs diferentes são legítimos
     * e o índice antigo (sem emitente) não cabe mais nos dados. Nesse caso ele
     * não é recriado: desfazer a migration não pode falhar por isso.
     */
    public function down(): void
    {
        $numerosRepetidos = DB::table('notas_fiscais')
            ->whereNotNull('n_dps')
            ->select('ambiente', 'serie', 'n_dps')
            ->groupBy('ambiente', 'serie', 'n_dps')
            ->havingRaw('count(*) > 1')
            ->exists();

        $sequenciasRepetidas = DB::table('nfse_sequencias')
            ->select('ambiente', 'serie')
            ->groupBy('ambiente', 'serie')
            ->havingRaw('count(*) > 1')
            ->exists();

        Schema::table('notas_fiscais', function (Blueprint $table) use ($numerosRepetidos) {
            $table->dropUnique(['emitente', 'ambiente', 'serie', 'n_dps']);

            if (! $numerosRepetidos) {
                $table->unique(['ambiente', 'serie', 'n_dps']);
            }
        });

        Schema::table('notas_fiscais', function (Blueprint $table) {
            $table->dropIndex(['emitente']);
            $table->dropColumn(['emitente', 'versoes_anteriores']);
        });

        Schema::table('nfse_sequencias', function (Blueprint $table) use ($sequenciasRepetidas) {
            $table->dropUnique(['emitente', 'ambiente', 'serie']);

            if (! $sequenciasRepetidas) {
                $table->unique(['ambiente', 'serie']);
            }
        });

        Schema::table('nfse_sequencias', function (Blueprint $table) {
            $table->dropColumn('emitente');
        });
    }
};
