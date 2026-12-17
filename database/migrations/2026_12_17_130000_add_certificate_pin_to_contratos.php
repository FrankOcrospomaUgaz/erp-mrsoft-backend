<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('contratos', 'certificado_pin')) {
            Schema::table('contratos', function (Blueprint $table) {
                $table->text('certificado_pin')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('contratos', 'certificado_pin')) {
            Schema::table('contratos', function (Blueprint $table) {
                $table->dropColumn('certificado_pin');
            });
        }
    }
};
