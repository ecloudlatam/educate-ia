<?php

namespace App\Roster\Infrastructure;

use App\Roster\Application\Ports\SpreadsheetReader;

final class XlsxReader implements SpreadsheetReader
{
    public function text(string $path): string
    {
        if ($path === '' || ! class_exists(\ZipArchive::class)) {
            return '';
        }

        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            return '';
        }

        try {
            $sharedStrings = [];
            $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($sharedXml !== false) {
                $sx = @simplexml_load_string($sharedXml);
                if ($sx !== false) {
                    foreach ($sx->si as $si) {
                        $text = '';
                        if (isset($si->t)) {
                            $text = (string) $si->t;
                        } else {
                            foreach ($si->r as $run) {
                                $text .= (string) $run->t;
                            }
                        }
                        $sharedStrings[] = $text;
                    }
                }
            }

            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            if ($sheetXml === false) {
                return '';
            }
            $sheet = @simplexml_load_string($sheetXml);
            if ($sheet === false || ! isset($sheet->sheetData->row)) {
                return '';
            }

            $lines = [];
            foreach ($sheet->sheetData->row as $row) {
                $rowCells = [];
                foreach ($row->c as $cell) {
                    $type = (string) ($cell['t'] ?? '');
                    $val = (string) ($cell->v ?? '');
                    if ($type === 's' && isset($sharedStrings[(int) $val])) {
                        $val = $sharedStrings[(int) $val];
                    } elseif ($type === 'inlineStr' && isset($cell->is->t)) {
                        $val = (string) $cell->is->t;
                    }
                    if (trim($val) !== '') {
                        $rowCells[] = trim($val);
                    }
                }
                if ($rowCells !== []) {
                    $lines[] = implode(' | ', $rowCells);
                }
            }

            return implode("\n", $lines);
        } finally {
            $zip->close();
        }
    }
}
