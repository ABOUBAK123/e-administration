<?php

namespace App\Imports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** Lecture de la 1re feuille (« Utilisateurs ») du fichier d'import ; la feuille « Aide » est ignorée. */
class UsersImport implements ToCollection, WithHeadingRow, WithMultipleSheets
{
    public Collection $rows;

    public function __construct()
    {
        $this->rows = collect();
    }

    public function sheets(): array
    {
        return [0 => $this];
    }

    public function collection(Collection $collection): void
    {
        $this->rows = $collection;
    }
}
