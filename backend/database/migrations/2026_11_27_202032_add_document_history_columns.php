<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Historisation des pièces remplacées : l'ancienne pièce passe au statut
     * `superseded` et garde un lien vers la pièce qui l'a remplacée.
     */
    public function up(): void
    {
        foreach (['client_documents', 'driver_documents', 'vendor_documents'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $table->foreignUuid('replaces_document_id')
                    ->nullable()
                    ->constrained($tableName)
                    ->nullOnDelete();
            });
        }

        // `vendor_documents` possède déjà cet index dans sa migration d'origine.
        foreach (['client_documents', 'driver_documents'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->index('status');
            });
        }
    }

    public function down(): void
    {
        foreach (['client_documents', 'driver_documents'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropIndex(['status']);
            });
        }

        foreach (['client_documents', 'driver_documents', 'vendor_documents'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropForeign(['replaces_document_id']);
                $table->dropColumn('replaces_document_id');
            });
        }
    }
};
