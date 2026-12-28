<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notaria_tarifas')) {
            Schema::create('notaria_tarifas', static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('notaria_id');
                $table->string('concepto', 150);
                $table->decimal('monto', 10, 2);
                $table->boolean('activo')->default(true);
                $table->timestamps();

                $table->index(['notaria_id', 'activo'], 'nt_notaria_activo_idx');
                $table->unique(['notaria_id', 'concepto'], 'nt_notaria_concepto_uq');
                $table->foreign('notaria_id', 'nt_notaria_fk')
                    ->references('id')
                    ->on('notarias')
                    ->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notaria_tarifas');
    }
};
