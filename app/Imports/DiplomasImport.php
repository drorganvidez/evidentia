<?php

namespace App\Imports;

use Maatwebsite\Excel\Concerns\Import;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * Sheet of diplomas to issue in batch: columns uvus or correo (email), nombre, motivo, texto, horas and fecha.
 */
class DiplomasImport implements Import, WithHeadingRow {}
