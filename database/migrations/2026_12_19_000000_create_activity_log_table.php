<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('activity_log', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_uuid')->unique();
            $table->string('log_name')->nullable()->index();
            $table->text('description');
            $table->nullableMorphs('subject', 'subject');
            $table->string('event')->nullable();
            $table->nullableMorphs('causer', 'causer');
            $table->uuid('correlation_id')->index();
            $table->json('attribute_changes')->nullable();
            $table->json('properties')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Refuse la suppression de l'historique Audit par un rollback standard.
     *
     * Procédure exceptionnelle si une suppression de table devait un jour être
     * explicitement autorisée :
     * 1. décision formelle et validation explicite (ticket et revue dédiés) ;
     * 2. sauvegarde ou archivage complet de la table activity_log hors base ;
     * 3. intervention manuelle contrôlée sur la base cible, hors rollback
     *    Laravel standard et hors code applicatif ;
     * 4. vérification post-opération et traçabilité de l'opération.
     */
    public function down(): void
    {
        throw new LogicException(
            'La table activity_log contient l’historique Audit et ne peut pas être supprimée par un rollback Laravel standard. '
            .'Toute suppression éventuelle exige une procédure exceptionnelle explicitement autorisée (sauvegarde préalable et intervention manuelle contrôlée).',
        );
    }
};
