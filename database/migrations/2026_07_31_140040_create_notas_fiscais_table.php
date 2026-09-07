<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notas_fiscais', function (Blueprint $table) {
            $table->id();

            // O que originou a nota no domínio do host: qualquer model que
            // implemente ClickNfse\Contracts\Faturavel. Sem chave estrangeira,
            // porque a lib não conhece — nem deve conhecer — as tabelas do host.
            $table->morphs('faturavel');
            // Uma nota por faturável. É a barreira final contra webhook duplicado.
            $table->unique(['faturavel_type', 'faturavel_id']);

            // Referência do host para auditoria (cIntContrib na DPS).
            $table->string('referencia_externa')->nullable();

            $table->unsignedTinyInteger('ambiente'); // 1 = Produção, 2 = Homologação
            $table->string('serie', 5);
            // Nulo apenas em nota INAPTA, que não chega a consumir sequência.
            $table->unsignedBigInteger('n_dps')->nullable();
            $table->string('dps_id', 45)->nullable()->unique(); // "DPS" + 42 dígitos
            $table->string('chave_acesso', 50)->nullable()->unique();
            $table->unsignedBigInteger('numero_nfse')->nullable();

            $table->string('status', 30)->index();
            $table->string('c_trib_nac', 10); // código de tributação nacional (cTribNac)
            $table->text('descricao_servico')->nullable(); // xDescServ, congelado na emissão
            $table->unsignedInteger('valor_servico'); // em centavos
            $table->date('competencia');

            // Snapshot do tomador no momento da emissão (o cadastro pode mudar depois).
            $table->string('tomador_documento', 14)->nullable();
            $table->string('tomador_tipo_doc', 4)->nullable(); // CPF | CNPJ
            $table->string('tomador_nome')->nullable();
            $table->string('tomador_email')->nullable();

            $table->longText('dps_xml')->nullable(); // XML assinado, exatamente como enviado
            $table->longText('nfse_xml')->nullable(); // XML autorizado, já descompactado
            $table->json('resposta_api')->nullable();
            $table->json('erros')->nullable(); // [{codigo, descricao, complemento}]
            $table->text('erro_mensagem')->nullable();
            $table->unsignedTinyInteger('tentativas')->default(0);

            $table->string('cancelamento_status', 30)->nullable();
            $table->string('cancelamento_tipo_evento', 6)->nullable(); // 101101 | 101103 | ...
            $table->unsignedSmallInteger('cancelamento_n_ped')->nullable();
            $table->string('cancelamento_evento_id', 62)->nullable();
            $table->string('cancelamento_motivo_codigo', 1)->nullable(); // 1 | 2 | 9
            $table->text('cancelamento_motivo')->nullable();
            $table->longText('cancelamento_xml')->nullable();
            $table->longText('cancelamento_retorno_xml')->nullable();
            $table->json('cancelamento_erros')->nullable();
            $table->timestamp('cancelado_at')->nullable();

            $table->timestamp('emitido_at')->nullable();
            $table->timestamps();

            // Traduz a regra E0014 (série + número + município + inscrição federal são
            // únicos) para uma constraint local: município e CNPJ são fixos por ambiente.
            // Notas INAPTA têm n_dps nulo e não disputam este índice.
            $table->unique(['ambiente', 'serie', 'n_dps']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notas_fiscais');
    }
};
