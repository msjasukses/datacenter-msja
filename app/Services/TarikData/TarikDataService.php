<?php

namespace App\Services\TarikData;

use App\Models\Jurusan;
use App\Models\MataPelajaran;
use App\Models\TahunAjaran;
use App\Models\TarikData;
use App\Models\TingkatKelas;
use App\Services\Master\GuruExcelService;
use App\Services\Master\GuruMapelExcelService;
use App\Services\Master\KelasMovingExcelService;
use App\Services\Master\RombelExcelService;
use App\Services\Master\SiswaExcelService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Pengatur alur tarik data: hubungkan (login, OTP) → pilih data → tarik bertahap.
 *
 * Satu langkah() = satu jenis data, dijalankan dari halaman peramban (AJAX),
 * bukan antrean pekerja: di hosting bersama pekerja antrean sering tidak
 * tersedia, sedangkan satu permintaan panjang terputus batas waktu PHP.
 * Posisinya tersimpan di tabel, jadi penarikan bisa dilanjutkan kapan saja.
 *
 * Data yang punya export Excel diunduh lalu dimasukkan lewat *ExcelService
 * yang sama dengan menu Import — aturan pencocokan & upsert-nya sama persis.
 * Master data tanpa export dibaca dari form edit di sumber.
 */
class TarikDataService
{
    /**
     * Jenis data yang bisa ditarik, URUT DEPENDENSI (yang dibutuhkan lebih dulu).
     *
     * @var array<string, array<string, mixed>>
     */
    public const DATA = [
        'tahun-ajaran' => [
            'label' => 'Tahun Ajaran', 'jenis' => 'master', 'model' => TahunAjaran::class,
            'kunci' => 'kode_tahun_ajaran',
            'kolom' => ['kode_tahun_ajaran', 'nama_tahun_ajaran', 'tanggal_mulai', 'tanggal_selesai', 'is_aktif'],
        ],
        'tingkat-kelas' => [
            'label' => 'Tingkat Kelas', 'jenis' => 'master', 'model' => TingkatKelas::class,
            'kunci' => 'kode',
            'kolom' => ['kode', 'nama', 'nomor', 'jenjang', 'urutan', 'is_aktif'],
        ],
        'jurusan' => [
            'label' => 'Jurusan', 'jenis' => 'master', 'model' => Jurusan::class,
            'kunci' => 'kode_jurusan',
            'kolom' => ['kode_jurusan', 'nama_jurusan', 'singkatan', 'deskripsi', 'is_aktif'],
        ],
        'mapel' => [
            'label' => 'Mata Pelajaran', 'jenis' => 'master', 'model' => MataPelajaran::class,
            'kunci' => 'kode_mapel',
            'kolom' => ['kode_mapel', 'nama_mapel', 'kelompok', 'tingkat', 'jurusan_id', 'deskripsi', 'is_aktif'],
        ],
        'guru' => [
            'label' => 'Data Guru', 'jenis' => 'excel', 'service' => GuruExcelService::class,
            'export' => '/guru/export/excel',
        ],
        'rombel' => [
            'label' => 'Rombongan Belajar & Wali Kelas', 'jenis' => 'excel', 'service' => RombelExcelService::class,
            'export' => '/rombel/export/excel',
        ],
        'siswa' => [
            'label' => 'Data Siswa (+ rombel saat ini)', 'jenis' => 'excel', 'service' => SiswaExcelService::class,
            'export' => '/siswa/export/excel',
        ],
        'guru-mapel' => [
            'label' => 'Penugasan Guru Mapel', 'jenis' => 'excel', 'service' => GuruMapelExcelService::class,
            'export' => '/guru-mapel/export/excel',
            // File-nya tanpa kolom tahun ajaran dan import selalu memasang ke TA
            // aktif — jadi ambil hanya penugasan TA aktif di sumber, supaya
            // penugasan TA lama tidak tercampur & membuat rombel palsu.
            'ta_aktif' => true,
        ],
        'kelas-moving' => [
            'label' => 'Kelas Moving + Anggota', 'jenis' => 'excel', 'service' => KelasMovingExcelService::class,
            'export' => '/kelas-moving/export/excel',
        ],
    ];

    protected const KOLOM_ANGKA = ['nomor', 'urutan', 'tingkat'];

    /**
     * Langkah 1 — kenali aplikasi, login, catat sesinya. Bila akun memakai
     * OTP, sesi disimpan berstatus PERLU_OTP dan menunggu verifikasiOtp().
     */
    public function hubungkan(string $alamat, string $username, string $password, ?int $userId, ?TarikData $sesi = null): TarikData
    {
        $dasar = $sesi?->url_sumber ?? $this->kenali($alamat);
        $sumber = new SumberDatacenter($dasar);

        $perluOtp = false;

        try {
            $sumber->login($username, $password);
        } catch (GagalTarik $e) {
            if (! $e->butuhOtp()) {
                throw $e;
            }
            $perluOtp = true;
        }

        $sesi ??= TarikData::create([
            'user_id' => $userId,
            'url_sumber' => $dasar,
            'status' => TarikData::TERHUBUNG,
        ]);

        $sesi->cookie = $sumber->cookie();

        if ($perluOtp) {
            $sesi->status = TarikData::PERLU_OTP;
        } else {
            $this->tandaiTerhubung($sesi, $sumber);
        }

        $sesi->save();

        return $sesi;
    }

    /** Langkah 1b — kirim kode OTP untuk sesi PERLU_OTP. */
    public function verifikasiOtp(TarikData $sesi, string $kode): TarikData
    {
        $sumber = $this->sumber($sesi);
        $sumber->verifikasiOtp($kode);

        $sesi->cookie = $sumber->cookie();
        $this->tandaiTerhubung($sesi, $sumber);
        $sesi->save();

        return $sesi;
    }

    /**
     * Langkah 2 — simpan pilihan data, susun antrean urut dependensi.
     *
     * @param  array<int, string>  $data
     */
    public function mulai(TarikData $sesi, array $data): TarikData
    {
        $sesi->update([
            'pengaturan' => ['data' => $data],
            'antrean' => array_values(array_intersect(array_keys(self::DATA), $data)),
            'posisi' => 0,
            'hasil' => [],
            'galat' => [],
            'catatan' => [],
            'status' => TarikData::BERJALAN,
            'selesai_at' => null,
        ]);

        return $sesi;
    }

    /** Langkah 3 — tarik SATU jenis data berikutnya di antrean. */
    public function langkah(TarikData $sesi): TarikData
    {
        if ($sesi->status !== TarikData::BERJALAN) {
            return $sesi;
        }

        $kode = $sesi->antrean[$sesi->posisi] ?? null;

        if ($kode !== null) {
            try {
                $sumber = $this->sumber($sesi);
                $def = self::DATA[$kode];

                [$sukses, $gagal] = $def['jenis'] === 'excel'
                    ? $this->tarikExcel($sesi, $sumber, $kode, $def)
                    : $this->tarikMaster($sesi, $sumber, $kode, $def);

                $hasil = $sesi->hasil ?? [];
                $hasil[$kode] = ['sukses' => $sukses, 'gagal' => $gagal];
                $sesi->hasil = $hasil;
                $sesi->cookie = $sumber->cookie();
            } catch (GagalTarik $e) {
                if ($e->sesiHabis() || $e->butuhOtp()) {
                    $sesi->status = TarikData::GAGAL;
                    $sesi->cookie = null;
                    $sesi->catatGalat($e->getMessage());
                    $sesi->save();

                    throw $e;
                }

                $sesi->catatGalat(self::DATA[$kode]['label'].': '.$e->getMessage());
            } catch (\Throwable $e) {
                Log::warning('Tarik data gagal', ['sesi' => $sesi->id, 'data' => $kode, 'galat' => $e->getMessage()]);
                $sesi->catatGalat(self::DATA[$kode]['label'].': '.$e->getMessage());
            }

            $sesi->posisi++;
        }

        if ($sesi->posisi >= $sesi->jumlah_antrean) {
            $sesi->status = TarikData::SELESAI;
            $sesi->selesai_at = now();
            $sesi->cookie = null; // sesi login sumber tidak diperlukan lagi
        }

        $sesi->save();

        return $sesi;
    }

    /** Klien yang sudah memegang cookie login sesi ini. */
    public function sumber(TarikData $sesi): SumberDatacenter
    {
        if (! $sesi->cookie) {
            throw GagalTarik::sesiBerakhir();
        }

        return new SumberDatacenter($sesi->url_sumber, $sesi->cookie);
    }

    // =====================================================================

    /** @return array{0: int, 1: int} */
    protected function tarikExcel(TarikData $sesi, SumberDatacenter $sumber, string $kode, array $def): array
    {
        $query = [];

        if (! empty($def['ta_aktif'])) {
            $taId = $sumber->idTahunAjaranAktif();

            if ($taId === null) {
                throw new GagalTarik('tahun ajaran aktif di sumber tidak ditemukan.');
            }

            $query['ta'] = $taId;
        }

        $path = $sumber->unduhExport($def['export'], $query);

        try {
            $berkas = new UploadedFile($path, "{$kode}.xlsx", null, null, true);
            $hasil = app($def['service'])->import($berkas);
        } finally {
            @unlink($path);
        }

        foreach ($hasil->errors as $galat) {
            $sesi->catatGalat("{$def['label']}: {$galat}");
        }
        foreach ($hasil->notes as $catatan) {
            $sesi->catatCatatan("{$def['label']}: {$catatan}");
        }

        return [$hasil->success, $hasil->failed];
    }

    /** @return array{0: int, 1: int} */
    protected function tarikMaster(TarikData $sesi, SumberDatacenter $sumber, string $kode, array $def): array
    {
        $sukses = $gagal = 0;
        $jeda = (int) config('services.tarik_data.jeda_ms', 200);

        foreach ($sumber->daftarEdit($kode) as $jalur) {
            try {
                $form = $sumber->bacaForm($jalur);
                $this->simpanMaster($def, $form);
                $sukses++;
            } catch (GagalTarik $e) {
                if ($e->sesiHabis() || $e->butuhOtp()) {
                    throw $e;
                }
                $gagal++;
                $sesi->catatGalat("{$def['label']} ({$jalur}): {$e->getMessage()}");
            } catch (\Throwable $e) {
                $gagal++;
                $sesi->catatGalat("{$def['label']} ({$jalur}): {$e->getMessage()}");
            }

            if ($jeda > 0 && ! app()->runningUnitTests()) {
                usleep($jeda * 1000);
            }
        }

        return [$sukses, $gagal];
    }

    /** Upsert satu baris master berdasarkan kunci alaminya (kode). */
    protected function simpanMaster(array $def, array $form): void
    {
        $kunci = $form[$def['kunci']] ?? null;

        if ($kunci === null) {
            throw new GagalTarik("kolom {$def['kunci']} kosong.");
        }

        $nilai = [];

        foreach ($def['kolom'] as $kolom) {
            if ($kolom === 'jurusan_id') {
                // ID jurusan di sumber ≠ lokal: cocokkan lewat nama yang tampil.
                $teks = $form['jurusan_id__teks'] ?? null;
                $nilai[$kolom] = $form['jurusan_id'] && $teks
                    ? Jurusan::where('nama_jurusan', $teks)->value('id')
                    : null;
                continue;
            }

            if (! array_key_exists($kolom, $form)) {
                continue;
            }

            $v = $form[$kolom];
            $nilai[$kolom] = match (true) {
                $kolom === 'is_aktif' => (bool) (int) $v,
                in_array($kolom, self::KOLOM_ANGKA, true) => $v === null ? null : (int) $v,
                default => $v,
            };
        }

        DB::transaction(function () use ($def, $kunci, $nilai) {
            $def['model']::updateOrCreate([$def['kunci'] => $kunci], $nilai);

            // Hanya satu tahun ajaran yang boleh aktif (sama dengan TahunAjaranController).
            if ($def['model'] === TahunAjaran::class && ! empty($nilai['is_aktif'])) {
                TahunAjaran::where('kode_tahun_ajaran', '!=', $kunci)->update(['is_aktif' => false]);
            }
        });
    }

    protected function tandaiTerhubung(TarikData $sesi, SumberDatacenter $sumber): void
    {
        $sesi->status = $sesi->pengaturan && $sesi->posisi < $sesi->jumlah_antrean
            ? TarikData::BERJALAN   // hubungkan ulang: lanjutkan antrean lama
            : TarikData::TERHUBUNG;

        if (! $sesi->nama_sumber) {
            try {
                $sesi->nama_sumber = $sumber->namaSumber();
            } catch (\Throwable) {
                // nama hanya hiasan
            }
        }
    }

    /** Tentukan alamat dasar dan pastikan itu halaman login Data Center. */
    protected function kenali(string $alamat): string
    {
        $dasar = SumberDatacenter::alamatDasar(PengamanUrl::rapikan($alamat));

        try {
            $jawab = Http::withOptions(PengamanUrl::opsiKoneksi($dasar) + ['allow_redirects' => false])
                ->withUserAgent('Mozilla/5.0 (compatible; TarikDataCenter/1.0)')
                ->timeout(20)
                ->get($dasar.'/login');
        } catch (ConnectionException $e) {
            throw new GagalTarik('Data Center sumber tidak bisa dihubungi: '.$e->getMessage());
        }

        if (! $jawab->successful() || ! SumberDatacenter::kenali($jawab->body())) {
            throw new GagalTarik("Halaman {$dasar}/login bukan halaman login aplikasi Data Center. Periksa kembali alamatnya.");
        }

        if (PengamanUrl::hostSama($dasar, url('/')) && rtrim(parse_url($dasar, PHP_URL_PATH) ?? '', '/') === rtrim(parse_url(url('/'), PHP_URL_PATH) ?? '', '/')) {
            throw new GagalTarik('Alamat itu adalah aplikasi ini sendiri. Masukkan alamat Data Center lain.');
        }

        return $dasar;
    }
}
