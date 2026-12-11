<?php

declare(strict_types=1);

namespace App\Exports;

use App\Services\Import\DataImport;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * An empty import template: the heading row only, so nothing typed as an
 * example can be imported by mistake. What each column means is shown on
 * the Import page.
 */
class ImportTemplateExport implements FromArray, ShouldAutoSize, WithHeadings, WithTitle
{
    public function __construct(public string $kind) {}

    /** @return array<int, array<int, string>> */
    public function array(): array
    {
        return [];
    }

    /** @return array<int, string> */
    public function headings(): array
    {
        return array_keys(DataImport::columns($this->kind));
    }

    public function title(): string
    {
        return ucfirst($this->kind);
    }
}
