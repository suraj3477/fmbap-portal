<?php

namespace App\Services;

use App\Models\Scheme;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class SchemeExcelService
{
    /**
     * Generate an official FMBAP Excel template (.xlsx)
     * supporting both Reporting Officer sheet columns and columns 5-15.
     */
    public function generateTemplate(): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('FMBAP Schemes');

        // Main Title Header
        $sheet->mergeCells('A1:U1');
        $sheet->setCellValue('A1', 'STATUS OF FMBAP SCHEMES TAKEN UP UNDER FMBAP DURING XI PLAN, XII PLAN AND BEYOND XII PLAN');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF1E3A8A'));
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Subtitle Header
        $sheet->mergeCells('A2:U2');
        $sheet->setCellValue('A2', '(Figures in Rs. Lakh | Supports 90:10, 80:20, 70:30, 60:40, 50:50, 100:0 Funding Ratios)');
        $sheet->getStyle('A2')->getFont()->setItalic(true)->setSize(10)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF4B5563'));
        $sheet->getStyle('A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $headers = [
            'A4' => 'Sl. No.',
            'B4' => 'Scheme Code No.',
            'C4' => 'Name of Division',
            'D4' => 'Name of scheme',
            'E4' => 'Plan Period',
            'F4' => 'Sanctioned / Estimated Cost (Lakh)',
            'G4' => 'Physical status',
            'H4' => 'Physical progress (%)',
            'I4' => 'Executed Amount (Lakh)',
            'J4' => 'Central Share (%)',
            'K4' => 'State Share (%)',
            'L4' => 'Central Share (Lakh)',
            'M4' => 'State Share (Lakh)',
            'N4' => 'C.S. Released / Utilised (Lakh)',
            'O4' => 'S. Share Released / Utilised (Lakh)',
            'P4' => 'Total Fund utilised (Lakh)',
            'Q4' => 'C.S. Balance / Fund req CS (Lakh)',
            'R4' => 'State Share Balance / Fund req SS (Lakh)',
            'S4' => 'Funding Proposal / Req Total (Lakh)',
            'T4' => 'State',
            'U4' => 'River Basin',
        ];

        foreach ($headers as $cell => $text) {
            $sheet->setCellValue($cell, $text);
        }

        $headerRange = 'A4:U4';
        $sheet->getStyle($headerRange)->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFFFFFFF'));
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1E40AF');
        $sheet->getStyle($headerRange)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $sheet->getRowDimension(4)->setRowHeight(36);

        $sampleRows = [
            [
                1, 'AS-1', 'North Lakhimpur',
                'R/S to Kakoi R/B embankment from Lilabari T.G. to Kadam including breach closing work with A/E measures.',
                'XI Plan', 299.93, 'Completed', 100.00, 299.94,
                90, 10, 269.94, 30.00,
                269.94, 30.00, 299.94,
                0.00, 0.00, 0.00,
                'Assam', 'Brahmaputra',
            ],
            [
                2, 'AS-2101', 'Chirang',
                'Protection of Villages Durgapur, Dababeel, Chotonilibari, Debargaon ... from the erosion of river Aie',
                'Beyond XII Plan', 11594.50, 'Ongoing', 70.00, 6817.00,
                90, 10, 10435.05, 1159.45,
                5658.00, 1159.00, 6817.00,
                3370.69, 0.00, 3370.69,
                'Assam', 'Brahmaputra',
            ],
        ];

        $rowNum = 5;
        foreach ($sampleRows as $row) {
            $sheet->fromArray($row, null, 'A' . $rowNum);
            $rowNum++;
        }

        $dataRange = 'A5:U' . ($rowNum - 1);
        $sheet->getStyle($dataRange)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFE5E7EB'));

        foreach (range('A', 'U') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        $sheet->getColumnDimension('D')->setAutoSize(false)->setWidth(45);

        $tempPath = tempnam(sys_get_temp_dir(), 'fmbap_template_') . '.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        return $tempPath;
    }

    public static function normalizeName(?string $name): string
    {
        if ($name === null) return '';
        $name = strtolower(trim($name));
        return preg_replace('/\s+/', ' ', $name);
    }

    public static function cleanKey(?string $name): string
    {
        return preg_replace('/[^a-z0-9]/', '', self::normalizeName($name));
    }

    /**
     * Parse an uploaded Excel or CSV file (single-sheet or multi-sheet BB reporting officer workbook).
     */
    public function parseExcelFile(string $filePath): array
    {
        $spreadsheet = IOFactory::load($filePath);

        $existingSchemes = Scheme::all(['id', 'scheme_code', 'scheme_name']);
        $existingByCode = [];
        $existingByCleanName = [];

        foreach ($existingSchemes as $es) {
            $cKey = strtolower(trim($es->scheme_code));
            $nKey = self::cleanKey($es->scheme_name);
            if (!empty($cKey)) $existingByCode[$cKey] = $es;
            if (!empty($nKey)) $existingByCleanName[$nKey] = $es;
        }

        $seenInSheetCleanNames = [];
        $seenInSheetCodes = [];
        $parsedRows = [];

        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $title = trim($sheet->getTitle());
            if (str_contains(strtolower($title), 'abstract')) {
                continue; // skip consolidated summary sheet
            }

            $rowsFromSheet = $this->parseWorksheet(
                $sheet,
                $existingByCode,
                $existingByCleanName,
                $seenInSheetCodes,
                $seenInSheetCleanNames
            );

            foreach ($rowsFromSheet as $r) {
                $parsedRows[] = $r;
            }
        }

        return $parsedRows;
    }

    protected function detectStateFromTitle(string $text): ?string
    {
        $low = strtolower(trim($text));
        if (str_contains($low, 'arunachal') || $low === 'a.p') return 'Arunachal Pradesh';
        if (str_contains($low, 'assam')) return 'Assam';
        if (str_contains($low, 'manipur')) return 'Manipur';
        if (str_contains($low, 'meghalaya')) return 'Meghalaya';
        if (str_contains($low, 'mizoram')) return 'Mizoram';
        if (str_contains($low, 'nagaland')) return 'Nagaland';
        if (str_contains($low, 'sikkim')) return 'Sikkim';
        if (str_contains($low, 'tripura')) return 'Tripura';
        if (str_contains($low, 'west bengal') || $low === 'wb') return 'West Bengal';
        return null;
    }

    protected function parseWorksheet(
        \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet,
        array $existingByCode,
        array $existingByCleanName,
        array &$seenInSheetCodes,
        array &$seenInSheetCleanNames
    ): array {
        $highestRow = $sheet->getHighestRow();
        $highestColumn = $sheet->getHighestColumn();
        $highestColIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestColumn);

        $sheetState = $this->detectStateFromTitle($sheet->getTitle());
        if (!$sheetState) {
            for ($r = 1; $r <= min(4, $highestRow); $r++) {
                $cellA = trim((string) $sheet->getCell([1, $r])->getFormattedValue());
                $sheetState = $this->detectStateFromTitle($cellA);
                if ($sheetState) break;
            }
        }

        $headerRowIndex = null;
        $columnMap = [];

        for ($r = 1; $r <= min(10, $highestRow); $r++) {
            $rowValues = [];
            for ($c = 1; $c <= $highestColIndex; $c++) {
                $val = trim((string) $sheet->getCell([$c, $r])->getFormattedValue());
                $rowValues[$c] = $val;
            }

            $hasCode = false;
            $hasName = false;
            foreach ($rowValues as $text) {
                $clean = strtolower($text);
                if (str_contains($clean, 'code') || str_contains($clean, 'sl. no') || str_contains($clean, 'sl no')) {
                    $hasCode = true;
                }
                if (str_contains($clean, 'scheme') || str_contains($clean, 'division') || str_contains($clean, 'estimated') || str_contains($clean, 'executed')) {
                    $hasName = true;
                }
            }

            if ($hasCode && $hasName) {
                $headerRowIndex = $r;

                // Check sub-header row right below headerRowIndex (CS / SS / Total merged headers in BB Excel)
                $nextRowValues = [];
                if ($r + 1 <= $highestRow) {
                    for ($c = 1; $c <= $highestColIndex; $c++) {
                        $nextRowValues[$c] = strtolower(trim((string) $sheet->getCell([$c, $r + 1])->getFormattedValue()));
                    }
                }
                $hasSubHeaderCsSs = in_array('cs', $nextRowValues, true) || in_array('ss', $nextRowValues, true);

                $utilStartCol = null;
                $reqStartCol = null;

                foreach ($rowValues as $colIdx => $text) {
                    $clean = preg_replace('/[^a-z0-9]/', '', strtolower($text));
                    if (empty($clean)) continue;

                    if (str_contains($clean, 'schemecode') || $clean === 'code' || str_contains($clean, 'schemecodeno')) {
                        $columnMap['scheme_code'] = $colIdx;
                    } elseif (str_contains($clean, 'division')) {
                        $columnMap['division'] = $colIdx;
                    } elseif (str_contains($clean, 'namescheme') || str_contains($clean, 'nameofscheme') || str_contains($clean, 'nameofthescheme')) {
                        $columnMap['scheme_name'] = $colIdx;
                    } elseif (str_contains($clean, 'plan')) {
                        $columnMap['plan_period'] = $colIdx;
                    } elseif (str_contains($clean, 'executed')) {
                        $columnMap['executed_amount_lakh'] = $colIdx;
                    } elseif (str_contains($clean, 'centralsharepct')) {
                        $columnMap['central_share_pct'] = $colIdx;
                    } elseif (str_contains($clean, 'statesharepct')) {
                        $columnMap['state_share_pct'] = $colIdx;
                    } elseif (str_contains($clean, 'centralshare') && !str_contains($clean, 'pct')) {
                        $columnMap['explicit_cs_lakh'] = $colIdx;
                    } elseif (str_contains($clean, 'stateshare') && !str_contains($clean, 'pct') && !str_contains($clean, 'balance') && !str_contains($clean, 'released')) {
                        $columnMap['explicit_ss_lakh'] = $colIdx;
                    } elseif (str_contains($clean, 'estimated') || str_contains($clean, 'sanctioned')) {
                        $columnMap['estimated_cost_lakh'] = $colIdx;
                    } elseif ($clean === 'physicalstatus') {
                        $columnMap['physical_status'] = $colIdx;
                    } elseif (str_contains($clean, 'progress')) {
                        $columnMap['physical_progress_pct'] = $colIdx;
                    } elseif ((str_contains($clean, 'utilised') || str_contains($clean, 'utilized')) && str_contains($clean, 'cs')) {
                        $columnMap['fund_utilised_cs_lakh'] = $colIdx;
                    } elseif ((str_contains($clean, 'utilised') || str_contains($clean, 'utilized')) && str_contains($clean, 'ss')) {
                        $columnMap['fund_utilised_ss_lakh'] = $colIdx;
                    } elseif ((str_contains($clean, 'utilised') || str_contains($clean, 'utilized')) && str_contains($clean, 'total')) {
                        $columnMap['fund_utilised_total_lakh'] = $colIdx;
                    } elseif ((str_contains($clean, 'utilised') || str_contains($clean, 'utilized')) && !str_contains($clean, 'cs') && !str_contains($clean, 'ss')) {
                        $utilStartCol = $colIdx;
                    } elseif ((str_contains($clean, 'requirement') || str_contains($clean, 'proposal') || str_contains($clean, 'req')) && str_contains($clean, 'cs')) {
                        $columnMap['fund_req_cs_lakh'] = $colIdx;
                    } elseif ((str_contains($clean, 'requirement') || str_contains($clean, 'proposal') || str_contains($clean, 'req')) && str_contains($clean, 'ss')) {
                        $columnMap['fund_req_ss_lakh'] = $colIdx;
                    } elseif ((str_contains($clean, 'requirement') || str_contains($clean, 'proposal') || str_contains($clean, 'req')) && str_contains($clean, 'total')) {
                        $columnMap['fund_req_total_lakh'] = $colIdx;
                    } elseif (str_contains($clean, 'fundrequirement')) {
                        $reqStartCol = $colIdx;
                    } elseif ($clean === 'state') {
                        $columnMap['state'] = $colIdx;
                    } elseif (str_contains($clean, 'basin') || str_contains($clean, 'river')) {
                        $columnMap['river_basin'] = $colIdx;
                    }
                }

                // If BB multi-row merged headers ("Total Fund utilised" spanning CS/SS/Total) were used
                if ($hasSubHeaderCsSs) {
                    if ($utilStartCol !== null) {
                        $columnMap['fund_utilised_cs_lakh']    = $utilStartCol;
                        $columnMap['fund_utilised_ss_lakh']    = $utilStartCol + 1;
                        $columnMap['fund_utilised_total_lakh'] = $utilStartCol + 2;
                    }
                    if ($reqStartCol !== null) {
                        $columnMap['fund_req_cs_lakh']    = $reqStartCol;
                        $columnMap['fund_req_ss_lakh']    = $reqStartCol + 1;
                        $columnMap['fund_req_total_lakh'] = $reqStartCol + 2;
                    }
                    $headerRowIndex = $r + 1;
                }
                break;
            }
        }

        if (!$headerRowIndex) {
            return [];
        }

        $parsedRows = [];
        $currentPlanPeriod = 'XI Plan';

        for ($r = $headerRowIndex + 1; $r <= $highestRow; $r++) {
            $firstCell = trim((string) $sheet->getCell([1, $r])->getFormattedValue());
            $firstLow = strtolower($firstCell);

            // Detect plan period banners ("Schemes taken up during XII Plan", "beyond XII Plan")
            if (str_contains($firstLow, 'beyond xii')) {
                $currentPlanPeriod = 'Beyond XII Plan';
                continue;
            } elseif (str_contains($firstLow, 'xii plan') && !str_contains($firstLow, 'beyond')) {
                $currentPlanPeriod = 'XII Plan';
                continue;
            } elseif (str_contains($firstLow, 'xi plan')) {
                $currentPlanPeriod = 'XI Plan';
                continue;
            }

            // Skip header column number row (e.g., Manipur row: 1, 2, 3...)
            $secondCell = trim((string) $sheet->getCell([2, $r])->getFormattedValue());
            if ($firstCell === '1' && $secondCell === '2') {
                continue;
            }

            $rawCode = isset($columnMap['scheme_code']) ? trim((string) $sheet->getCell([$columnMap['scheme_code'], $r])->getFormattedValue()) : '';
            $rawName = isset($columnMap['scheme_name']) ? trim((string) $sheet->getCell([$columnMap['scheme_name'], $r])->getFormattedValue()) : '';

            // Skip Total / Sub Total / Grand Total / empty formula rows
            if (
                empty($rawCode) && empty($rawName)
                || str_contains($firstLow, 'total')
                || str_contains(strtolower($rawCode), 'total')
                || str_contains(strtolower($rawName), 'total')
                || empty($rawCode)
            ) {
                continue;
            }

            $schemeCode = $rawCode;
            if ($currentPlanPeriod === 'Beyond XII Plan' && $sheetState === 'Arunachal Pradesh' && in_array($schemeCode, ['ArP-1', 'ArP-2'], true)) {
                $schemeCode .= '-B12';
            }
            $schemeName = $rawName ?: ('Untitled Scheme (' . $schemeCode . ')');

            $cleanName = self::cleanKey($schemeName);
            $cleanCode = strtolower(trim($schemeCode));

            $isDuplicate = false;
            $duplicateReason = null;
            $matchedCode = null;

            if (isset($existingByCode[$cleanCode])) {
                $isDuplicate = true;
                $matched = $existingByCode[$cleanCode];
                $matchedCode = $matched->scheme_code;
                $duplicateReason = "Already in portal ({$matchedCode}) — will update";
            } elseif (in_array($cleanCode, $seenInSheetCodes, true)) {
                $isDuplicate = true;
                $duplicateReason = "Repeated code in spreadsheet ({$schemeCode})";
            }

            if (!empty($cleanName)) $seenInSheetCleanNames[] = $cleanName;
            if (!empty($cleanCode)) $seenInSheetCodes[] = $cleanCode;

            $division = isset($columnMap['division']) ? trim((string) $sheet->getCell([$columnMap['division'], $r])->getFormattedValue()) : null;
            $planPeriod = isset($columnMap['plan_period']) ? trim((string) $sheet->getCell([$columnMap['plan_period'], $r])->getFormattedValue()) : $currentPlanPeriod;
            $planPeriod = $planPeriod ?: $currentPlanPeriod;

            $estimatedLakh = isset($columnMap['estimated_cost_lakh'])
                ? (float) $sheet->getCell([$columnMap['estimated_cost_lakh'], $r])->getCalculatedValue()
                : (isset($columnMap['executed_amount_lakh']) ? (float) $sheet->getCell([$columnMap['executed_amount_lakh'], $r])->getCalculatedValue() : 0.0);

            $rawStatusCell = isset($columnMap['physical_status']) ? trim((string) $sheet->getCell([$columnMap['physical_status'], $r])->getFormattedValue()) : '';
            $rawStatusCalc = isset($columnMap['physical_status']) ? $sheet->getCell([$columnMap['physical_status'], $r])->getCalculatedValue() : null;
            $explicitProgressVal = isset($columnMap['physical_progress_pct']) ? $sheet->getCell([$columnMap['physical_progress_pct'], $r])->getCalculatedValue() : null;

            $progressPct = null;
            $status = 'Ongoing';

            if ($explicitProgressVal !== null && $explicitProgressVal !== '') {
                $numP = (float) str_replace('%', '', (string) $explicitProgressVal);
                $progressPct = ($numP > 0 && $numP <= 1) ? round($numP * 100, 2) : round($numP, 2);
                $status = $rawStatusCell ?: ($progressPct >= 100 ? 'Completed' : 'Ongoing');
            } elseif (strcasecmp($rawStatusCell, 'Completed') === 0 || strcasecmp((string) $rawStatusCalc, 'Completed') === 0) {
                $status = 'Completed';
                $progressPct = 100.0;
            } elseif (preg_match('/(\d+(?:\.\d+)?)\s*%/', $rawStatusCell, $m)) {
                $progressPct = round((float) $m[1], 2);
                $status = $progressPct >= 100 ? 'Completed' : 'Ongoing';
            } elseif (is_numeric($rawStatusCalc)) {
                $numP = (float) $rawStatusCalc;
                $progressPct = ($numP > 0 && $numP <= 1) ? round($numP * 100, 2) : round($numP, 2);
                $status = $progressPct >= 100 ? 'Completed' : ($progressPct > 0 ? 'Ongoing' : 'Not Started');
            } else {
                $status = $rawStatusCell ?: 'Ongoing';
                $progressPct = (strcasecmp($status, 'Completed') === 0) ? 100.0 : 0.0;
            }

            $fundUtilCs  = isset($columnMap['fund_utilised_cs_lakh']) ? round(max(0, (float) $sheet->getCell([$columnMap['fund_utilised_cs_lakh'], $r])->getCalculatedValue()), 2) : 0.0;
            $fundUtilSs  = isset($columnMap['fund_utilised_ss_lakh']) ? round(max(0, (float) $sheet->getCell([$columnMap['fund_utilised_ss_lakh'], $r])->getCalculatedValue()), 2) : 0.0;
            $fundUtilTot = isset($columnMap['fund_utilised_total_lakh']) ? round(max(0, (float) $sheet->getCell([$columnMap['fund_utilised_total_lakh'], $r])->getCalculatedValue()), 2) : round($fundUtilCs + $fundUtilSs, 2);

            $fundReqCs  = isset($columnMap['fund_req_cs_lakh']) ? round(max(0, (float) $sheet->getCell([$columnMap['fund_req_cs_lakh'], $r])->getCalculatedValue()), 2) : 0.0;
            $fundReqSs  = isset($columnMap['fund_req_ss_lakh']) ? round(max(0, (float) $sheet->getCell([$columnMap['fund_req_ss_lakh'], $r])->getCalculatedValue()), 2) : 0.0;
            $fundReqTot = isset($columnMap['fund_req_total_lakh']) ? round(max(0, (float) $sheet->getCell([$columnMap['fund_req_total_lakh'], $r])->getCalculatedValue()), 2) : round($fundReqCs + $fundReqSs, 2);

            $executedLakh = isset($columnMap['executed_amount_lakh'])
                ? round(max(0, (float) $sheet->getCell([$columnMap['executed_amount_lakh'], $r])->getCalculatedValue()), 2)
                : $fundUtilTot;

            $explicitCsLakh = isset($columnMap['explicit_cs_lakh']) ? round(max(0, (float) $sheet->getCell([$columnMap['explicit_cs_lakh'], $r])->getCalculatedValue()), 2) : null;
            $explicitSsLakh = isset($columnMap['explicit_ss_lakh']) ? round(max(0, (float) $sheet->getCell([$columnMap['explicit_ss_lakh'], $r])->getCalculatedValue()), 2) : null;

            $state = isset($columnMap['state']) ? trim((string) $sheet->getCell([$columnMap['state'], $r])->getFormattedValue()) : ($sheetState ?? 'Assam');
            if (empty($state)) $state = $sheetState ?? 'Assam';

            $riverBasin = isset($columnMap['river_basin']) ? trim((string) $sheet->getCell([$columnMap['river_basin'], $r])->getFormattedValue()) : 'Brahmaputra';
            if (empty($riverBasin)) $riverBasin = 'Brahmaputra';

            $sanctionedCr = round($estimatedLakh / 100, 2);
            $executedCr = round($executedLakh / 100, 2);

            $csTotalLakh = $fundUtilCs + $fundReqCs;
            $ssTotalLakh = $fundUtilSs + $fundReqSs;

            if (isset($columnMap['central_share_pct'])) {
                $centralSharePct = (int) round((float) $sheet->getCell([$columnMap['central_share_pct'], $r])->getCalculatedValue());
                $stateSharePct = isset($columnMap['state_share_pct'])
                    ? (int) round((float) $sheet->getCell([$columnMap['state_share_pct'], $r])->getCalculatedValue())
                    : (100 - $centralSharePct);
                $centralShareCr = $explicitCsLakh !== null ? round($explicitCsLakh / 100, 2) : round($sanctionedCr * ($centralSharePct / 100), 2);
                $stateShareCr = $explicitSsLakh !== null ? round($explicitSsLakh / 100, 2) : round($sanctionedCr * ($stateSharePct / 100), 2);
            } elseif ($explicitCsLakh !== null) {
                $centralSharePct = $estimatedLakh > 0 ? (int) round(($explicitCsLakh / $estimatedLakh) * 100) : 90;
                $stateSharePct = 100 - $centralSharePct;
                $centralShareCr = round($explicitCsLakh / 100, 2);
                $stateShareCr = $explicitSsLakh !== null ? round($explicitSsLakh / 100, 2) : round(max(0, $estimatedLakh - $explicitCsLakh) / 100, 2);
            } elseif ($estimatedLakh > 0 && abs(($csTotalLakh + $ssTotalLakh) - $estimatedLakh) <= 1.2) {
                $centralSharePct = max(0, min(100, (int) round(($csTotalLakh / $estimatedLakh) * 100)));
                $stateSharePct = 100 - $centralSharePct;
                $centralShareCr = round($csTotalLakh / 100, 2);
                $stateShareCr = round($ssTotalLakh / 100, 2);
            } else {
                $centralSharePct = ($planPeriod === 'XII Plan') ? 70 : 90;
                $stateSharePct = 100 - $centralSharePct;
                $centralShareCr = round($sanctionedCr * ($centralSharePct / 100), 2);
                $stateShareCr = round($sanctionedCr * ($stateSharePct / 100), 2);
            }

            $parsedRows[] = [
                'scheme_code'              => $schemeCode,
                'scheme_name'              => $schemeName,
                'division'                 => $division ?: ($state . ' WRD'),
                'district'                 => $division ?: $state,
                'plan_period'              => $planPeriod ?: 'XI Plan',
                'estimated_cost_lakh'      => round($estimatedLakh, 2),
                'sanctioned_amount_cr'     => $sanctionedCr,
                'executed_amount_cr'       => $executedCr,
                'physical_status'          => $status ?: 'Ongoing',
                'physical_progress_pct'    => round($progressPct, 2),
                'fund_utilised_cs_lakh'    => $fundUtilCs,
                'fund_utilised_ss_lakh'    => $fundUtilSs,
                'fund_utilised_total_lakh' => $fundUtilTot,
                'fund_req_cs_lakh'         => $fundReqCs,
                'fund_req_ss_lakh'         => $fundReqSs,
                'fund_req_total_lakh'      => $fundReqTot,
                'central_share_pct'        => $centralSharePct,
                'state_share_pct'          => $stateSharePct,
                'central_share_cr'         => $centralShareCr,
                'state_share_cr'           => $stateShareCr,
                'state_share_released_cr'  => round($fundUtilSs / 100, 2),
                'project_type'             => 'Flood Management',
                'state'                    => $state,
                'river_basin'              => $riverBasin,
                'is_active'                => true,
                'is_duplicate'             => $isDuplicate,
                'duplicate_reason'         => $duplicateReason,
                'matched_code'             => $matchedCode,
            ];
        }

        return $parsedRows;
    }

    /**
     * Import or update parsed scheme rows into the database.
     */
    public function importRows(array $rows): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        $processedCleanNames = [];
        $processedCodes = [];
        $allSchemes = Scheme::all();

        foreach ($rows as $item) {
            $rawName = trim($item['scheme_name'] ?? '');
            $rawCode = trim($item['scheme_code'] ?? '');

            if (empty($rawName) && empty($rawCode)) {
                continue;
            }

            $cleanName = self::cleanKey($rawName);
            $cleanCode = strtolower($rawCode);

            $existingScheme = null;
            if (!empty($rawCode)) {
                $existingScheme = $allSchemes->first(fn($s) => strtolower(trim($s->scheme_code)) === $cleanCode);
            } elseif (!empty($cleanName)) {
                $existingScheme = $allSchemes->first(fn($s) => self::cleanKey($s->scheme_name) === $cleanName);
            }

            $isBatchDuplicate = false;
            if (!empty($cleanCode)) {
                if (in_array($cleanCode, $processedCodes, true)) $isBatchDuplicate = true;
            } elseif (!empty($cleanName) && in_array($cleanName, $processedCleanNames, true)) {
                $isBatchDuplicate = true;
            }

            $estLakh = (float) ($item['estimated_cost_lakh'] ?? 0);
            $sanctionedCr = $item['sanctioned_amount_cr'] ?? round($estLakh / 100, 2);
            $csPct = (int) ($item['central_share_pct'] ?? 90);
            $ssPct = (int) ($item['state_share_pct'] ?? (100 - $csPct));

            $data = [
                'scheme_code'              => $rawCode ?: ($existingScheme ? $existingScheme->scheme_code : ('SCH-' . strtoupper(uniqid()))),
                'scheme_name'              => $rawName ?: ($existingScheme ? $existingScheme->scheme_name : 'Untitled Scheme'),
                'division'                 => $item['division'] ?? null,
                'district'                 => $item['district'] ?? $item['division'] ?? null,
                'state'                    => $item['state'] ?? 'Assam',
                'river_basin'              => $item['river_basin'] ?? 'Brahmaputra',
                'plan_period'              => $item['plan_period'] ?? 'XI Plan',
                'estimated_cost_lakh'      => $estLakh,
                'sanctioned_amount_cr'     => $sanctionedCr,
                'executed_amount_cr'       => $item['executed_amount_cr'] ?? round(((float) ($item['fund_utilised_total_lakh'] ?? 0)) / 100, 2),
                'fund_utilised_cs_lakh'    => $item['fund_utilised_cs_lakh'] ?? null,
                'fund_utilised_ss_lakh'    => $item['fund_utilised_ss_lakh'] ?? null,
                'fund_utilised_total_lakh' => $item['fund_utilised_total_lakh'] ?? null,
                'fund_req_cs_lakh'         => $item['fund_req_cs_lakh'] ?? null,
                'fund_req_ss_lakh'         => $item['fund_req_ss_lakh'] ?? null,
                'fund_req_total_lakh'      => $item['fund_req_total_lakh'] ?? null,
                'physical_status'          => $item['physical_status'] ?? 'Ongoing',
                'physical_progress_pct'    => $item['physical_progress_pct'] ?? 0,
                'central_share_pct'        => $csPct,
                'state_share_pct'          => $ssPct,
                'central_share_cr'         => $item['central_share_cr'] ?? round($sanctionedCr * ($csPct / 100), 2),
                'state_share_cr'           => $item['state_share_cr'] ?? round($sanctionedCr * ($ssPct / 100), 2),
                'state_share_released_cr'  => $item['state_share_released_cr'] ?? round(((float) ($item['fund_utilised_ss_lakh'] ?? 0)) / 100, 2),
                'project_type'             => $item['project_type'] ?? 'Flood Management',
                'is_active'                => true,
            ];

            if ($existingScheme) {
                $existingScheme->update($data);
                $updated++;
                if (!empty($cleanName)) $processedCleanNames[] = $cleanName;
                if (!empty($cleanCode)) $processedCodes[] = $cleanCode;
            } elseif ($isBatchDuplicate) {
                $skipped++;
            } else {
                $data['scheme_code'] = !empty($rawCode) ? $rawCode : ('SCH-' . strtoupper(uniqid()));
                $newScheme = Scheme::create($data);
                $allSchemes->push($newScheme);
                $created++;
                if (!empty($cleanName)) $processedCleanNames[] = $cleanName;
                if (!empty($cleanCode)) $processedCodes[] = $cleanCode;
            }
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'total'   => count($rows),
        ];
    }
}
