<?php

use App\Models\AdministrationProfile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * L'onglet Réception du module courrier dépend désormais de la permission « courrier.reception »
     * (avant : « courrier.liste »). Les profils qui avaient « Liste des courriers » conservent
     * leur accès en recevant « Réception ».
     */
    public function up(): void
    {
        if (!Schema::hasTable('administration_profiles')) {
            return;
        }

        AdministrationProfile::query()->get()->each(function (AdministrationProfile $profile) {
            $permissions = $profile->permissions;
            if (!is_array($permissions)) {
                return;
            }
            $menu = $permissions['menuPermissions'] ?? [];
            if (!is_array($menu) || !in_array('courrier.liste', $menu, true) || in_array('courrier.reception', $menu, true)) {
                return;
            }
            $menu[] = 'courrier.reception';
            $permissions['menuPermissions'] = array_values($menu);
            $profile->permissions = $permissions;
            $profile->save();
        });
    }

    public function down(): void
    {
        // Données de permissions : pas de retour arrière automatique.
    }
};
