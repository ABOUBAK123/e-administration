<?php

namespace App\Imports;

use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Concerns\WithCustomCsvSettings;

/** Liste d'une colonne (grades, catégories, emplois…) : lit les lignes brutes du fichier. */
class ReferenceListImport implements ToArray, WithCustomCsvSettings
{
    /** @var array<int,array<int,mixed>> */
    public array $rows = [];

    public function array(array $array): void
    {
        $this->rows = $array;
    }

    public function getCsvSettings(): array
    {
        return ['delimiter' => ';', 'input_encoding' => 'UTF-8'];
    }
}
