<?php

namespace App\Services\Master;

use App\Models\Guru;
use App\Models\RombonganBelajar;
use App\Models\Siswa;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Import ubah password massal untuk akun Siswa & Guru via Excel.
 *
 * Format file (header dicari otomatis di 20 baris pertama):
 *   Siswa : nisn | nis | nama_siswa | rombel | tanggal_lahir | password
 *   Guru  : nip  | nuptk | nama_ptk | tanggal_lahir | password
 *
 * - Akun dicocokkan lewat kunci (siswa: NISN lalu NIS; guru: NIP lalu NUPTK).
 *   Kolom nama / rombel hanya informasi, tidak dipakai untuk mencocokkan.
 * - Baris dengan password kosong dilewati (password lama tetap).
 * - Password minimal self::MIN_LENGTH karakter (sama dengan form edit).
 * - Opsional: buka kunci akun yang terkunci karena salah login.
 */
class PasswordExcelService
{
    public const MIN_LENGTH = 6;

    protected const HEADER_SCAN_ROWS = 20;

    /** Konfigurasi per tipe akun. */
    public static function tipe(string $tipe): array
    {
        return match ($tipe) {
            'siswa' => [
                'model'   => Siswa::class,
                'label'   => 'Siswa',
                'nama'    => 'nama_siswa',
                'kunci'   => ['nisn', 'nis'],
                'headers' => ['nisn', 'nis', 'nama_siswa', 'rombel', 'tanggal_lahir', 'password'],
                'aliases' => [
                    'nisn' => 'nisn', 'nis' => 'nis', 'nipd' => 'nis',
                    'nama' => 'nama', 'nama siswa' => 'nama', 'nama peserta didik' => 'nama', 'nama lengkap' => 'nama',
                    'rombel' => 'rombel', 'kelas' => 'rombel',
                ],
            ],
            'guru' => [
                'model'   => Guru::class,
                'label'   => 'Guru',
                'nama'    => 'nama_ptk',
                'kunci'   => ['nip', 'nuptk'],
                'headers' => ['nip', 'nuptk', 'nama_ptk', 'tanggal_lahir', 'password'],
                'aliases' => [
                    'nip' => 'nip', 'nuptk' => 'nuptk',
                    'nama' => 'nama', 'nama ptk' => 'nama', 'nama guru' => 'nama', 'nama lengkap' => 'nama',
                ],
            ],
            default => abort(404),
        };
    }

    public function import(string $tipe, UploadedFile $file, bool $unlock = false): ImportResult
    {
        $cfg = self::tipe($tipe);
        $result = new ImportResult();

        // formatData = false supaya NISN/NIP panjang tidak berubah jadi float.
        $data = IOFactory::load($file->getRealPath())
            ->getActiveSheet()->toArray(null, true, false, false);

        $map = $this->aliasMap($cfg);
        $headerRow = $this->locateHeaderRow($data, $map, $cfg['kunci']);
        if ($headerRow === null) {
            $result->failed++;
            $result->errors[] = 'Header kolom tidak ditemukan. File harus memuat kolom '
                .strtoupper(implode(' / ', $cfg['kunci'])).' dan kolom password. Gunakan template yang disediakan.';
            return $result;
        }

        $cols = $this->mapColumns($data[$headerRow], $map);
        $dilewati = 0;
        $sudahDiproses = [];

        foreach ($data as $rowNo => $row) {
            if ($rowNo <= $headerRow || ! $this->hasContent($row)) continue;

            $assoc = [];
            foreach ($cols as $idx => $field) {
                $assoc[$field] ??= $row[$idx] ?? null;
            }

            $baris = 'Baris '.($rowNo + 1);
            $kunciNilai = [];
            foreach ($cfg['kunci'] as $k) {
                $kunciNilai[$k] = $this->text($assoc[$k] ?? null);
            }
            $label = trim(implode(' ', array_filter($kunciNilai)).' '.$this->text($assoc['nama'] ?? null));

            // Password dibaca mentah (tanpa trim di tengah); spasi di ujung dibuang.
            $password = $this->text($assoc['password'] ?? null);
            if ($password === '') {
                $dilewati++;
                continue;
            }

            if (! array_filter($kunciNilai)) {
                $result->failed++;
                $result->errors[] = "{$baris}: ".strtoupper(implode('/', $cfg['kunci'])).' kosong.';
                continue;
            }

            if (mb_strlen($password) < self::MIN_LENGTH) {
                $result->failed++;
                $result->errors[] = "{$baris} ({$label}): password minimal ".self::MIN_LENGTH.' karakter.';
                continue;
            }

            $akun = $this->findAkun($cfg, $kunciNilai);
            if (! $akun) {
                $result->failed++;
                $result->errors[] = "{$baris} ({$label}): akun {$cfg['label']} tidak ditemukan.";
                continue;
            }

            if (isset($sudahDiproses[$akun->id])) {
                $result->failed++;
                $result->errors[] = "{$baris} ({$label}): duplikat — akun ini sudah diubah di baris {$sudahDiproses[$akun->id]}.";
                continue;
            }

            try {
                $update = ['password' => Hash::make($password)];
                if ($unlock) {
                    $update['failed_login_count'] = 0;
                    $update['locked_until'] = null;
                }
                $akun->forceFill($update)->save();
                $sudahDiproses[$akun->id] = $rowNo + 1;
                $result->success++;
            } catch (\Throwable $e) {
                $result->failed++;
                $result->errors[] = "{$baris} ({$label}): ".$e->getMessage();
            }
        }

        if ($dilewati) {
            $result->notes[] = "{$dilewati} baris dilewati karena kolom password kosong (password lama tetap).";
        }

        return $result;
    }

    /**
     * Template berisi daftar akun yang sudah ada dengan kolom password kosong,
     * supaya admin cukup mengisi password baru di baris yang ingin diubah.
     */
    public function template(string $tipe, ?int $rombelId = null): StreamedResponse
    {
        $cfg = self::tipe($tipe);
        $headers = $cfg['headers'];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Password '.$cfg['label']);

        $sheet->fromArray([$headers], null, 'A1');
        $lastCol = Coordinate::stringFromColumnIndex(count($headers));
        $head = $sheet->getStyle("A1:{$lastCol}1");
        $head->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $head->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1F47F5');
        $head->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Data akun diambil langsung dari database: admin tinggal mengisi
        // kolom password pada baris yang ingin diubah.
        $rows = $tipe === 'siswa' ? $this->rowsSiswa($rombelId) : $this->rowsGuru();
        $lastRow = max(2, count($rows) + 1);

        // Format TEXT sebatas baris data: password angka (mis. 01022010) tidak
        // kehilangan angka 0, dan file tidak berisi ribuan baris kosong.
        $sheet->getStyle("A2:{$lastCol}{$lastRow}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);

        foreach ($rows as $i => $row) {
            foreach (array_values($row) as $c => $value) {
                $sheet->setCellValueExplicit(
                    Coordinate::stringFromColumnIndex($c + 1).($i + 2),
                    (string) ($value ?? ''), DataType::TYPE_STRING
                );
            }
        }

        // Sorot kolom password supaya jelas kolom mana yang diisi.
        $pwdCol = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("{$pwdCol}2:{$pwdCol}{$lastRow}")
            ->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFF7D6');

        for ($i = 1; $i <= count($headers); $i++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
        }
        $sheet->freezePane('A2');

        $suffix = '';
        if ($rombelId && $rb = RombonganBelajar::find($rombelId)) {
            $suffix = '-'.\Illuminate\Support\Str::slug($rb->nama_rombel);
        }

        $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
        return response()->streamDownload(
            fn () => $writer->save('php://output'),
            "template-ubah-password-{$tipe}{$suffix}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        );
    }

    protected function rowsSiswa(?int $rombelId): array
    {
        return Siswa::query()
            ->with('rombelSekarang.rombel')
            ->when($rombelId, fn ($q) => $q->whereHas('rombelSekarang', fn ($x) => $x->where('rombongan_belajar_id', $rombelId)))
            ->orderBy('nama_siswa')
            ->get()
            ->map(fn ($s) => [
                $s->nisn, $s->nis, $s->nama_siswa,
                optional($s->rombelSekarang?->rombel)->nama_rombel,
                optional($s->tanggal_lahir)->format('d-m-Y'), '',
            ])
            // Urut per rombel (7-1, 7-2, ..., 10-1) lalu nama; tanpa rombel di akhir.
            ->sortBy(fn ($r) => ($r[3] ?? 'zzz').'|'.$r[2], SORT_NATURAL | SORT_FLAG_CASE)
            ->values()->all();
    }

    protected function rowsGuru(): array
    {
        return Guru::orderBy('nama_ptk')->get()
            ->map(fn ($g) => [$g->nip, $g->nuptk, $g->nama_ptk, optional($g->tanggal_lahir)->format('d-m-Y'), ''])
            ->all();
    }

    /*    pencocokan    */

    protected function findAkun(array $cfg, array $kunciNilai)
    {
        foreach ($kunciNilai as $kolom => $nilai) {
            if ($nilai === '') continue;
            $akun = $cfg['model']::where($kolom, $nilai)->first();
            if ($akun) return $akun;
        }
        return null;
    }

    protected function aliasMap(array $cfg): array
    {
        return $cfg['aliases'] + [
            'password' => 'password', 'password baru' => 'password',
            'kata sandi' => 'password', 'kata sandi baru' => 'password', 'sandi' => 'password',
            str_replace('_', ' ', $cfg['nama']) => 'nama',
        ];
    }

    protected function locateHeaderRow(array $data, array $aliases, array $kunci): ?int
    {
        $batas = min(count($data), self::HEADER_SCAN_ROWS);
        for ($i = 0; $i < $batas; $i++) {
            $fields = array_values($this->mapColumns($data[$i], $aliases));
            if (in_array('password', $fields, true) && array_intersect($kunci, $fields)) {
                return $i;
            }
        }
        return null;
    }

    /** @return array<int,string> indeks kolom => field */
    protected function mapColumns(?array $headerRow, array $aliases): array
    {
        $map = [];
        foreach ($headerRow ?? [] as $idx => $label) {
            $key = trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(trim((string) $label))));
            if ($key !== '' && isset($aliases[$key])) {
                $map[$idx] = $aliases[$key];
            }
        }
        return $map;
    }

    protected function hasContent(?array $row): bool
    {
        foreach ($row ?? [] as $v) {
            if ($this->text($v) !== '') return true;
        }
        return false;
    }

    /** Nilai sel jadi string bersih; angka besar tidak jadi notasi ilmiah. */
    protected function text($value): string
    {
        if ($value === null || is_bool($value)) return '';
        if (is_float($value)) {
            return floor($value) == $value ? sprintf('%.0F', $value) : (string) $value;
        }
        if (is_int($value)) return (string) $value;
        $value = trim((string) $value);
        if (preg_match('/^\d+(\.\d+)?E\+\d+$/i', $value)) {
            return sprintf('%.0F', (float) $value);
        }
        return $value;
    }
}
