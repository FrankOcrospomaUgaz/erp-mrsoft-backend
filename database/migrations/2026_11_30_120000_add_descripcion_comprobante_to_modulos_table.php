<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modulos', function (Blueprint $table) {
            if (!Schema::hasColumn('modulos', 'descripcion_comprobante')) {
                $table->string('descripcion_comprobante', 250)->nullable()->after('descripcion_contrato');
            }
        });
    }

    public function down(): void
    {
        Schema::table('modulos', function (Blueprint $table) {
            if (Schema::hasColumn('modulos', 'descripcion_comprobante')) {
                $table->dropColumn('descripcion_comprobante');
            }
        });
    }
};
