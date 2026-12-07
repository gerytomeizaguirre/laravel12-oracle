<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pedido del usuario: un proyecto externo o híbrido puede tener varios contratistas, cada uno con su contrato.
 * Se copia el contratista único que ya tuviera cada proyecto y los contratistas de sus tareas. Las columnas
 * anteriores (proyectos_infraestructura.contratista_id y contrato) se conservan sin uso, para no perder historia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contratistas_proyecto', function (Blueprint $t) {
            $t->id();
            $t->foreignId('proyecto_infraestructura_id')->constrained('proyectos_infraestructura', indexName: 'contratistas_proyecto_proyecto_fk')->restrictOnDelete();
            $t->foreignId('proveedor_id')->constrained('proveedores', indexName: 'contratistas_proyecto_proveedor_fk')->restrictOnDelete();
            $t->string('contrato', 150)->nullable();
            $t->foreignId('registrado_por_id')->nullable()->constrained('users', indexName: 'contratistas_proyecto_registrado_fk')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['proyecto_infraestructura_id', 'proveedor_id'], 'contratistas_proyecto_unico');
        });

        $ahora = now();
        foreach (DB::table('proyectos_infraestructura')->whereNotNull('contratista_id')->orderBy('id')->get(['id', 'contratista_id', 'contrato', 'creado_por_id']) as $p) {
            DB::table('contratistas_proyecto')->insert(['proyecto_infraestructura_id' => $p->id, 'proveedor_id' => $p->contratista_id,
                'contrato' => $p->contrato, 'registrado_por_id' => $p->creado_por_id, 'created_at' => $ahora, 'updated_at' => $ahora]);
        }
        $deTareas = DB::table('tareas_trabajo')->whereNotNull('proyecto_infraestructura_id')->whereNotNull('contratista_id')
            ->select('proyecto_infraestructura_id', 'contratista_id')->distinct()->get();
        foreach ($deTareas as $t) {
            $existe = DB::table('contratistas_proyecto')->where('proyecto_infraestructura_id', $t->proyecto_infraestructura_id)
                ->where('proveedor_id', $t->contratista_id)->exists();
            if (! $existe) {
                DB::table('contratistas_proyecto')->insert(['proyecto_infraestructura_id' => $t->proyecto_infraestructura_id, 'proveedor_id' => $t->contratista_id,
                    'contrato' => null, 'created_at' => $ahora, 'updated_at' => $ahora]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('contratistas_proyecto');
    }
};
