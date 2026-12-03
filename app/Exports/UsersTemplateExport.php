<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Modèle d'import des utilisateurs : feuille « Utilisateurs » (à remplir) + feuille « Aide »
 * listant les administrations, profils, sous-entités et rôles valides.
 */
class UsersTemplateExport implements WithMultipleSheets
{
    public const HEADINGS = [
        'nom', 'prenoms', 'email', 'telephone', 'role', 'profil',
        'type_administration', 'administration', 'sous_entite', 'statut', 'mot_de_passe',
    ];

    /** @param array<int, array<int, string>> $helpRows lignes de la feuille d'aide (type, administration, code, profils, sous-entités) */
    public function __construct(private array $helpRows = [], private bool $scoped = false)
    {
    }

    public function sheets(): array
    {
        return [new UsersTemplateSheet($this->scoped), new UsersTemplateHelpSheet($this->helpRows)];
    }
}

class UsersTemplateSheet implements FromArray, WithHeadings, WithTitle
{
    public function __construct(private bool $scoped)
    {
    }

    public function title(): string
    {
        return 'Utilisateurs';
    }

    public function headings(): array
    {
        return UsersTemplateExport::HEADINGS;
    }

    public function array(): array
    {
        return [[
            'KONE', 'Aminata', 'aminata.kone@example.ci', '+2250700000000', 'user', 'AGENT',
            $this->scoped ? '' : 'emitter', $this->scoped ? '' : 'CODE_OU_NOM_ADMINISTRATION', '', 'active', '',
        ]];
    }
}

class UsersTemplateHelpSheet implements FromArray, WithHeadings, WithTitle
{
    public function __construct(private array $rows)
    {
    }

    public function title(): string
    {
        return 'Aide';
    }

    public function headings(): array
    {
        return ['type_administration', 'administration (nom)', 'administration (code)', 'profils disponibles', 'sous_entite (codes)'];
    }

    public function array(): array
    {
        $legend = [
            [],
            ['Colonnes obligatoires : nom, email, profil.'],
            ['role : user, manager, signer ou admin (défaut : user).'],
            ['statut : active, inactive ou suspended (défaut : active).'],
            ['type_administration : emitter (émettrice) ou recipient (destinataire). Facultatif pour un administrateur rattaché à une administration.'],
            ['mot_de_passe : facultatif (8 caractères minimum). Vide = l\'utilisateur utilise « Mot de passe oublié » à sa première connexion.'],
        ];

        return array_merge($this->rows, $legend);
    }
}
