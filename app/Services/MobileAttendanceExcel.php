<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use RuntimeException;
use ZipArchive;

/** Rekap harian Excel asli, tanpa proses Office atau layanan pihak ketiga di hosting. */
final class MobileAttendanceExcel
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const HEADERS = [
        'B' => ['No.', 9], 'C' => ['Nama peserta', 29], 'D' => ['Status kehadiran', 25],
        'E' => ['Jam masuk (WIB)', 16], 'F' => ['Ketepatan masuk', 21],
        'G' => ['Jam pulang (WIB)', 16], 'H' => ['Status presensi pulang', 22],
        'I' => ['Tanggal presensi', 24], 'J' => ['Institusi asal', 29],
        'K' => ['Program', 18], 'L' => ['Email peserta', 34],
    ];

    public static function filename(string $day): string
    {
        return "Rekap-Presensi-DKP-{$day}.xlsx";
    }

    /** @param list<array<string, mixed>> $rows Hasil MobileAttendanceRoster::forDate(). */
    public function generate(string $day, array $rows): string
    {
        $last = 8 + max(1, count($rows));
        $parts = [
            'xl/workbook.xml' => '<workbook xmlns="'.self::MAIN.'" xmlns:r="'.self::REL.'">'
                .'<sheets><sheet name="Presensi harian" sheetId="1" r:id="rId1"/></sheets>'
                .'<definedNames><definedName name="_xlnm.Print_Titles" localSheetId="0">\'Presensi harian\'!$8:$8</definedName></definedNames></workbook>',
            'xl/styles.xml' => $this->styles(),
            'xl/worksheets/sheet1.xml' => $this->worksheet($day, $rows, $last),
            'xl/tables/table1.xml' => $this->table($last),
            '_rels/.rels' => $this->relationships(['officeDocument' => 'xl/workbook.xml']),
            'xl/_rels/workbook.xml.rels' => $this->relationships(['worksheet' => 'worksheets/sheet1.xml', 'styles' => 'styles.xml']),
            'xl/worksheets/_rels/sheet1.xml.rels' => $this->relationships(['table' => '../tables/table1.xml']),
        ];
        $types = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>';
        foreach (['xl/workbook.xml' => 'sheet.main', 'xl/styles.xml' => 'styles', 'xl/worksheets/sheet1.xml' => 'worksheet', 'xl/tables/table1.xml' => 'table'] as $path => $type) {
            $types .= '<Override PartName="/'.$path.'" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.'.$type.'+xml"/>';
        }
        $parts['[Content_Types].xml'] = $types.'</Types>';

        $path = tempnam(sys_get_temp_dir(), 'dkp-');
        if ($path === false) {
            throw new RuntimeException('Folder sementara tidak tersedia.');
        }
        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Arsip Excel tidak dapat dibuat.');
            }
            try {
                foreach ($parts as $name => $xml) {
                    if (! $zip->addFromString($name, $xml)) {
                        throw new RuntimeException('Bagian rekap tidak dapat disimpan.');
                    }
                }
            } finally {
                $closed = $zip->close();
            }
            if (! $closed || ($bytes = file_get_contents($path)) === false) {
                throw new RuntimeException('Rekap Excel tidak dapat dibaca.');
            }

            return $bytes;
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function relationships(array $targets): string
    {
        $xml = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $i = 1;
        foreach ($targets as $kind => $target) {
            $xml .= '<Relationship Id="rId'.$i++.'" Type="'.self::REL.'/'.$kind.'" Target="'.$target.'"/>';
        }

        return $xml.'</Relationships>';
    }

    private function table(int $last): string
    {
        $xml = '<table xmlns="'.self::MAIN.'" id="1" name="PresensiDKP" displayName="PresensiDKP" ref="B8:L'.$last.'" totalsRowShown="0">'
            .'<autoFilter ref="B8:L'.$last.'"/><tableColumns count="'.count(self::HEADERS).'">';
        $i = 1;
        foreach (self::HEADERS as [$header]) {
            $xml .= '<tableColumn id="'.$i++.'" name="'.$header.'"/>';
        }

        return $xml.'</tableColumns><tableStyleInfo name="TableStyleLight9" showFirstColumn="0" showLastColumn="0" showRowStripes="1" showColumnStripes="0"/></table>';
    }

    private function worksheet(string $day, array $rows, int $last): string
    {
        $date = CarbonImmutable::parse($day, 'UTC');
        $dateNumber = 25569 + intdiv($date->getTimestamp(), 86400);
        $xml = '<worksheet xmlns="'.self::MAIN.'" xmlns:r="'.self::REL.'">'
            .'<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><dimension ref="B2:L'.$last.'"/>'
            .'<sheetViews><sheetView showGridLines="0" workbookViewId="0"><pane xSplit="3" ySplit="8" topLeftCell="D9" activePane="bottomRight" state="frozen"/>'
            .'<selection pane="bottomRight" activeCell="D9" sqref="D9"/></sheetView></sheetViews>'
            .'<cols><col min="1" max="1" width="2" customWidth="1"/>';
        $head = '';
        foreach (self::HEADERS as $column => [$label, $width]) {
            $index = ord($column) - 64;
            $xml .= '<col min="'.$index.'" max="'.$index.'" width="'.$width.'" customWidth="1"/>';
            $head .= $this->text($column.'8', $label, 5);
        }

        $body = '';
        $totals = [];
        foreach ($rows as $i => $row) {
            $n = $i + 9;
            $status = match ($row['status']) {
                'onTime', 'late' => 'Hadir',
                'permission' => match ($row['leave']['type']) {
                    'sick' => 'Sakit',
                    'permit' => 'Izin',
                },
                'notCheckedIn' => 'Belum presensi masuk',
            };
            $arrival = match ($row['status']) {
                'onTime' => 'Tepat waktu',
                'late' => 'Terlambat',
                default => '—',
            };
            $departure = $row['checkOut'] ? 'Tercatat' : ($row['checkIn'] ? 'Belum tercatat' : '—');
            foreach ([$status, $arrival, $departure] as $label) {
                $totals[$label] = ($totals[$label] ?? 0) + 1;
            }
            $body .= '<row r="'.$n.'" ht="23">'
                .'<c r="B'.$n.'" s="6"><v>'.($i + 1).'</v></c>'
                .$this->text('C'.$n, $row['name'])
                .$this->text('D'.$n, $status, 6)
                .$this->time('E'.$n, $row['checkIn'])
                .$this->text('F'.$n, $arrival, 6)
                .$this->time('G'.$n, $row['checkOut'])
                .$this->text('H'.$n, $departure, 6)
                .'<c r="I'.$n.'" s="8"><v>'.$dateNumber.'</v></c>'
                .$this->text('J'.$n, $row['institution'] ?: 'Tidak tercantum')
                .$this->text('K'.$n, $row['activity'])
                .$this->text('L'.$n, $row['email']).'</row>';
        }

        $summary = [
            'C' => ['Total peserta', 'COUNT(B9:B'.$last.')', count($rows)],
        ];
        foreach (['D' => ['D', 'Hadir'], 'E' => ['F', 'Tepat waktu'], 'F' => ['F', 'Terlambat'],
            'G' => ['D', 'Izin'], 'H' => ['D', 'Sakit'], 'I' => ['D', 'Belum presensi masuk'], 'J' => ['H', 'Belum tercatat']] as $col => [$source, $value]) {
            $summary[$col] = [$col === 'J' ? 'Belum presensi pulang' : $value,
                'COUNTIF('.$source.'9:'.$source.$last.',"'.$value.'")', $totals[$value] ?? 0];
        }
        $labels = $counts = '';
        foreach ($summary as $col => [$label, $formula, $cached]) {
            $labels .= $this->text($col.'5', $label, 3);
            $counts .= '<c r="'.$col.'6" s="4"><f>'.$formula.'</f><v>'.$cached.'</v></c>';
        }
        $title = 'Rekap presensi peserta magang dan PKL';
        $subtitle = 'DKP Provinsi Jawa Timur, '.$date->locale('id')->isoFormat('dddd, D MMMM YYYY');
        $note = $rows === [] ? 'Tidak ada peserta pada tanggal ini.'
            : 'Jumlah hadir mencakup peserta yang tepat waktu dan terlambat. Tanda — berarti tidak ada catatan pada kolom tersebut.';

        return $xml.'</cols><sheetData><row r="1" ht="6" customHeight="1"/>'
            .'<row r="2" ht="27" customHeight="1">'.$this->text('B2', $title, 1).'</row>'
            .'<row r="3" ht="19" customHeight="1">'.$this->text('B3', $subtitle, 2).'</row>'
            .'<row r="4" ht="6" customHeight="1"/>'
            .'<row r="5" ht="22" customHeight="1">'.$labels.'</row>'
            .'<row r="6" ht="23" customHeight="1">'.$counts.'</row>'
            .'<row r="7" ht="24" customHeight="1">'.$this->text('B7', $note, 2).'</row>'
            .'<row r="8" ht="34" customHeight="1">'.$head.'</row>'.$body.'</sheetData>'
            .'<mergeCells count="3"><mergeCell ref="B2:L2"/><mergeCell ref="B3:L3"/><mergeCell ref="B7:L7"/></mergeCells>'
            .'<conditionalFormatting sqref="F9:F'.$last.'"><cfRule type="cellIs" dxfId="0" priority="1" operator="equal"><formula>"Terlambat"</formula></cfRule></conditionalFormatting>'
            .'<conditionalFormatting sqref="H9:H'.$last.'"><cfRule type="cellIs" dxfId="0" priority="2" operator="equal"><formula>"Belum tercatat"</formula></cfRule></conditionalFormatting>'
            .'<pageMargins left="0.25" right="0.25" top="0.5" bottom="0.5" header="0.2" footer="0.2"/>'
            .'<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
            .'<tableParts count="1"><tablePart r:id="rId1"/></tableParts></worksheet>';
    }

    /** Data peserta selalu teks literal, termasuk awalan =, +, - atau @. */
    private function text(string $cell, string $value, int $style = 9): string
    {
        $safe = htmlspecialchars($value, ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');

        return '<c r="'.$cell.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.$safe.'</t></is></c>';
    }

    private function time(string $cell, ?array $sample): string
    {
        if (! $sample) {
            return $this->text($cell, '—', 6);
        }
        $local = CarbonImmutable::parse($sample['at'])->timezone(MobileAttendanceRoster::ZONE);
        $fraction = ($local->hour * 60 + $local->minute) / 1440;

        return '<c r="'.$cell.'" s="7"><v>'.$fraction.'</v></c>';
    }

    private function styles(): string
    {
        $xml = '<styleSheet xmlns="'.self::MAIN.'"><numFmts count="2">'
            .'<numFmt numFmtId="164" formatCode="hh:mm"/><numFmt numFmtId="165" formatCode="dd/mm/yyyy"/></numFmts>'
            .'<fonts count="5">';
        foreach ([[10, '18334B', false], [15, '0C2340', true], [10, '365875', false], [10, 'FFFFFF', true], [11, '0A537C', true]] as [$size, $color, $bold]) {
            $xml .= '<font>'.($bold ? '<b/>' : '').'<sz val="'.$size.'"/><color rgb="FF'.$color.'"/><name val="Helvetica Neue"/></font>';
        }
        $xml .= '</fonts><fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF164F83"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FFE7F2FA"/></patternFill></fill></fills>'
            .'<borders count="2"><border/><border><bottom style="thin"><color rgb="FFB9D4E8"/></bottom></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>';
        // Urutan gaya sel: normal, judul, catatan, label dan nilai ringkasan,
        // kepala tabel, isi tengah, jam, tanggal, teks panjang.
        $styles = [
            [0, 0, 0, 0, 'general'], [1, 0, 1, 0, 'left'], [2, 0, 0, 0, 'left'],
            [0, 3, 0, 0, 'center'], [4, 3, 1, 1, 'center'], [3, 2, 0, 0, 'center'],
            [0, 0, 1, 0, 'center'], [0, 0, 1, 164, 'center'], [0, 0, 1, 165, 'center'], [0, 0, 1, 0, 'left'],
        ];
        $xml .= '<cellXfs count="'.count($styles).'">';
        foreach ($styles as [$font, $fill, $border, $format, $align]) {
            $xml .= '<xf xfId="0" fontId="'.$font.'" fillId="'.$fill.'" borderId="'.$border.'" numFmtId="'.$format.'"'
                .' applyAlignment="1" applyFont="1" applyFill="1" applyBorder="1" applyNumberFormat="1">'
                .'<alignment horizontal="'.$align.'" vertical="center" wrapText="1"/></xf>';
        }

        return $xml.'</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'<dxfs count="1"><dxf><font><b/><color rgb="FF904200"/></font>'
            .'<fill><patternFill><bgColor rgb="FFFFF2D8"/></patternFill></fill></dxf></dxfs></styleSheet>';
    }
}
