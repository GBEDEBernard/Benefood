<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stocke le lieu structuré choisi lors de l'activation du compte.
     *
     * Les colonnes libres (city, area, address) restent intactes : elles
     * continuent à alimenter les écrans historiques et les documents.
     */
    public function up(): void
    {
        Schema::table('client_profiles', function (Blueprint $table): void {
            $table->string('place_country_code', 2)->nullable();
            $table->string('place_country_name', 120)->nullable();
            $table->foreignId('place_department_id')->nullable()->constrained('geo_divisions')->nullOnDelete();
            $table->string('place_department_name', 120)->nullable();
            $table->foreignId('place_commune_id')->nullable()->constrained('geo_divisions')->nullOnDelete();
            $table->string('place_commune_name', 120)->nullable();
            $table->foreignId('place_arrondissement_id')->nullable()->constrained('geo_divisions')->nullOnDelete();
            $table->string('place_arrondissement_name', 120)->nullable();
            $table->foreignId('place_quartier_id')->nullable()->constrained('geo_localities')->nullOnDelete();
            $table->string('place_quartier_name', 120)->nullable();
            $table->text('place_address_complement')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('client_profiles', function (Blueprint $table): void {
            $table->dropForeign(['place_department_id']);
            $table->dropForeign(['place_commune_id']);
            $table->dropForeign(['place_arrondissement_id']);
            $table->dropForeign(['place_quartier_id']);
            $table->dropColumn([
                'place_country_code',
                'place_country_name',
                'place_department_id',
                'place_department_name',
                'place_commune_id',
                'place_commune_name',
                'place_arrondissement_id',
                'place_arrondissement_name',
                'place_quartier_id',
                'place_quartier_name',
                'place_address_complement',
            ]);
        });
    }
};
