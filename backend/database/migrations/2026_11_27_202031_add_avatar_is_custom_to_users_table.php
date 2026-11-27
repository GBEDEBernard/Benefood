<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Un avatar déjà choisi avant cette migration ne doit jamais être écrasé
     * par une simple photo du titulaire renvoyée lors d'une activation.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('avatar_is_custom')->default(false)->after('avatar_path');
        });

        DB::table('users')
            ->whereNotNull('avatar_path')
            ->where('avatar_path', '!=', '')
            ->update(['avatar_is_custom' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('avatar_is_custom');
        });
    }
};
