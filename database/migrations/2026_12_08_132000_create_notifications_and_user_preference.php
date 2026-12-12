<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('type');
                $table->morphs('notifiable');
                $table->text('data');
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'recibir_notificaciones_correo')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->boolean('recibir_notificaciones_correo')->default(true)->after('remember_token');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'recibir_notificaciones_correo')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('recibir_notificaciones_correo');
            });
        }
    }
};
