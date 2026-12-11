<?php

namespace App\Services\Master;

use App\Models\Guru;
use App\Models\Jurusan;
use App\Models\RombonganBelajar;
use App\Models\TahunAjaran;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Import / Export Rombongan Belajar + Wali Kelas (Excel).
 *
 * Kolom (baris 1):
 *   nama_rombel | tingkat | kode_jurusan | tahun_ajaran | nip_wali_kelas | kapasitas
 *
 * - nama_rombel    : wajib. Kunci unik bersama tahun_ajaran (upsert berdasarkan ini).
 * - tingkat        : wajib, angka (7-12, dst — sesuai Tingkat Kelas aktif).
 * - kode_jurusan   : opsional, kode jurusan (harus sudah terdaftar kalau diisi).
 * - tahun_ajaran   : opsional. Nama TA persis. Kosong -> pakai TA aktif.
 * - nip_wali_kelas : opsional, NIP guru (harus sudah terdaftar kalau diisi).
 * - kapasitas      : opsional, angka. Kosong -> default 36.
 */
class RombelExcelService
{
    public const HEADERS = [
        'nama_rombel', 'tingkat', 'kode_jurusan', 'tahun_ajaran', 'nip_wali_kelas', 'kapasitas',
    ];

    public function import(UploadedFile $file): ImportResult
    {
        $spreadsheet = IOFactory::load($file->getRealPath());
        $sheet = $spreadsheet->getActiveSheet();
        $data  = $sheet->toArray(null, true, true, false);
        $result = new ImportResult();

        if (count($data) < 2) return $result;

        $headers = array_map(fn ($v) => trim(strtolower((string) $v)), array_shift($data));
        $taAktif = TahunAjaran::aktif();

        // Cache lookup biar cepat (natural key -> id)
        $jurusanCache = Jurusan::pluck('id', 'kode_jurusan');
        $guruCache    = Guru::pluck('id', 'nip');
        $taCache      = TahunAjaran::pluck('id', 'nama_tahun_ajaran');

        foreach ($data as $i => $row) {
            $line = $i + 2;

            // Baris kosong (template/export memformat kolom sampai baris 9999) dilewati.
            if (trim(implode('', array_map(fn ($v) => (string) $v, $row))) === '') {
                continue;
            }

            try {
                $assoc = [];
                foreach ($headers as $idx => $h) {
                    $assoc[$h] = $row[$idx] ?? null;
                }

                $namaRombel = trim((string) ($assoc['nama_rombel'] ?? ''));
                $tingkat    = trim((string) ($assoc['tingkat'] ?? ''));
                $kodeJurusan = trim((string) ($assoc['kode_jurusan'] ?? ''));
                $namaTa     = trim((string) ($assoc['tahun_ajaran'] ?? ''));
                $nipWali    = trim((string) ($assoc['nip_wali_kelas'] ?? ''));
                $kapasitas  = trim((string) ($assoc['kapasitas'] ?? ''));

                if ($namaRombel === '' || $tingkat === '') {
                    throw new \RuntimeException('nama_rombel & tingkat wajib diisi');
                }

                $taId = null;
                if ($namaTa !== '') {
                    $taId = $taCache[$namaTa] ?? null;
                    if (! $taId) throw new \RuntimeException("Tahun ajaran '{$namaTa}' tidak ditemukan");
                } else {
                    if (! $taAktif) throw new \RuntimeException('Tidak ada Tahun Ajaran aktif');
                    $taId = $taAktif->id;
                }

                $jurusanId = null;
                if ($kodeJurusan !== '') {
                    $jurusanId = $jurusanCache[$kodeJurusan] ?? null;
                    if (! $jurusanId) throw new \RuntimeException("Jurusan kode '{$kodeJurusan}' tidak ditemukan");
                }

                $waliId = null;
                if ($nipWali !== '') {
                    $waliId = $guruCache[$nipWali] ?? null;
                    if (! $waliId) throw new \RuntimeException("Guru NIP '{$nipWali}' tidak ditemukan");
                }

                RombonganBelajar::updateOrCreate(
                    ['nama_rombel' => $namaRombel, 'tahun_ajaran_id' => $taId],
                    [
                        'tingkat' => (int) $tingkat,
                        'jurusan_id' => $jurusanId,
                        'wali_kelas_id' => $waliId,
                        'kapasitas' => $kapasitas !== '' ? (int) $kapasitas : 36,
                    ]
                );

                $result->success++;
            } catch (\Throwable $e) {
                $result->failed++;
                $result->errors[] = "Baris {$line}: ".$e->getMessage();
            }
        }

        return $result;
    }

    public function export(?\Illuminate\Database\Eloquent\Collection $items = null): StreamedResponse
    {
        $items ??= RombonganBelajar::with('jurusan', 'tahunAjaran', 'waliKelas')
            ->orderBy('tingkat')->orderBy('nama_rombel')->get();

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Rombongan Belajar');

        $sheet->fromArray([self::HEADERS], null, 'A1');
        $this->styleHeader($sheet, count(self::HEADERS));
        $this->forceTextColumns($sheet, count(self::HEADERS));

        $rows = $items->map(fn ($r) => [
            $r->nama_rombel,
            $r->tingkat,
            optional($r->jurusan)->kode_jurusan,
            optional($r->tahunAjaran)->nama_tahun_ajaran,
            optional($r->waliKelas)->nip,
            $r->kapasitas,
        ])->toArray();

        $this->writeRowsAsText($sheet, $rows, 2);

        foreach (range('A', chr(64 + count(self::HEADERS))) as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        return $this->stream($spreadsheet, 'data-rombel-'.date('Ymd-His').'.xlsx');
    }

    public function template(): StreamedResponse
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Template Rombel');

        $sheet->fromArray([self::HEADERS], null, 'A1');
        $this->styleHeader($sheet, count(self::HEADERS));
        $this->forceTextColumns($sheet, count(self::HEADERS));

        $this->writeRowsAsText($sheet, [
            ['X IPA 1',  '10', 'IPA', '', '198001012000031000', '36'],
            ['XI IPS 2', '11', 'IPS', '2024/2025 - Ganjil', '198502102001012001', '32'],
            ['7-1',      '7',  '',    '', '', ''],
        ], 2);

        foreach (range('A', chr(64 + count(self::HEADERS))) as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        return $this->stream($spreadsheet, 'template-import-rombel.xlsx');
    }

    /* ---------- helpers (sama seperti service Excel lainnya) ---------- */

    protected function styleHeader($sheet, int $colCount): void
    {
        $range = 'A1:'.chr(64 + $colCount).'1';
        $sheet->getStyle($range)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1F47F5');
        $sheet->getStyle($range)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    }

    protected function forceTextColumns($sheet, int $colCount, int $maxRow = 9999): void
    {
        $lastCol = chr(64 + $colCount);
        $sheet->getStyle("A2:{$lastCol}{$maxRow}")
            ->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        for ($i = 1; $i <= $colCount; $i++) {
            $col = chr(64 + $i);
            $sheet->getStyle($col)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        }
    }

    protected function writeRowsAsText($sheet, array $rows, int $startRow = 2): void
    {
        foreach ($rows as $rIdx => $row) {
            $r = $startRow + $rIdx;
            $cIdx = 0;
            foreach ($row as $value) {
                $col = chr(65 + $cIdx);
                $sheet->setCellValueExplicit("{$col}{$r}", (string) ($value ?? ''), DataType::TYPE_STRING);
                $cIdx++;
            }
        }
    }

    protected function stream(Spreadsheet $spreadsheet, string $filename): StreamedResponse
    {
        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        return response()->streamDownload(fn () => $writer->save('php://output'), $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
