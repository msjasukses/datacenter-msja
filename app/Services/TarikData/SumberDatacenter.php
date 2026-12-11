<?php

namespace App\Services\TarikData;

use DOMDocument;
use DOMElement;
use DOMXPath;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * Klien untuk aplikasi Data Center lain (aplikasi ini juga — Humam Studio,
 * mis. https://smpn40.cyberedugarage.id/datacenter).
 *
 * Login lewat form admin biasa (/login: _token, username, password), lalu
 * membaca data persis seperti yang dilihat admin di sana:
 *  - /{guru|rombel|siswa|guru-mapel|kelas-moving}/export/excel
 *      berkas Excel yang formatnya sama dengan template import aplikasi ini,
 *      sehingga bisa langsung diserahkan ke *ExcelService::import().
 *  - /{tahun-ajaran|tingkat-kelas|jurusan|mapel}?page=n  →  /{..}/{id}/edit
 *      master data yang tidak punya export: isinya dibaca dari form edit,
 *      karena nama field form = nama kolom tabel.
 */
class SumberDatacenter
{
    protected CookieJar $jar;

    /** @var array<string, mixed> */
    protected array $opsiKoneksi;

    /** Batas halaman daftar master yang ditelusuri. */
    protected const MAKS_HALAMAN = 100;

    /**
     * @param  string  $dasar  alamat dasar, mis. https://x.cyberedugarage.id/datacenter
     * @param  array<int, array<string, mixed>>  $cookie
     */
    public function __construct(protected string $dasar, array $cookie = [])
    {
        $this->dasar = rtrim($dasar, '/');
        $this->jar = new CookieJar(false, $cookie);
        $this->opsiKoneksi = PengamanUrl::opsiKoneksi($this->dasar);
    }

    /** Alamat dasar dari alamat apa pun yang ditempel admin (halaman login, dashboard, dsb). */
    public static function alamatDasar(string $alamat): string
    {
        return (string) preg_replace(
            '#/(login|logout|dashboard|otp|siswa|guru|guru-mapel|rombel|mapel|jurusan|tahun-ajaran|tingkat-kelas|kelas-moving|profil|pengaturan)(/.*)?$#i',
            '',
            rtrim($alamat, '/')
        );
    }

    /** Apakah halaman login ini milik aplikasi Data Center? */
    public static function kenali(string $htmlLogin): bool
    {
        return str_contains($htmlLogin, 'name="username"')
            && str_contains($htmlLogin, 'name="_token"')
            && stripos($htmlLogin, 'Data Center') !== false;
    }

    // =====================================================================

    /**
     * Login sebagai admin. Melempar GagalTarik::perluOtp() bila akun memakai
     * OTP — cookie sesinya tetap disimpan untuk verifikasiOtp().
     */
    public function login(string $username, string $password): void
    {
        $token = $this->tokenDari($this->get('/login', [], false)->body());

        $jawab = $this->kirim('/login', [
            '_token' => $token,
            'username' => $username,
            'password' => $password,
        ]);

        $tujuan = $this->jalurTujuan($jawab);

        if (! $jawab->redirect() || preg_match('#/login/?$#', $tujuan)) {
            throw new GagalTarik('Login ke Data Center sumber ditolak. Periksa email dan password admin (atau akun sedang dikunci sementara).');
        }

        if (preg_match('#/account/(\w+)#', $tujuan, $m)) {
            throw new GagalTarik("Akun di Data Center sumber berstatus \"{$m[1]}\", tidak bisa dipakai.");
        }

        $this->pastikanAkses();
    }

    /** Kirim kode OTP untuk sesi yang tertahan di halaman /otp. */
    public function verifikasiOtp(string $kode): void
    {
        $token = $this->tokenDari($this->get('/otp', [], false)->body());

        $jawab = $this->kirim('/otp/verify', ['_token' => $token, 'code' => $kode]);

        if (preg_match('#/otp/?$#', $this->jalurTujuan($jawab))) {
            throw new GagalTarik('Kode OTP salah atau sudah kedaluwarsa.');
        }

        $this->pastikanAkses();
    }

    /** Nama sekolah dari judul halaman ("Dashboard · SMP Negeri 40 Jakarta"). */
    public function namaSumber(): ?string
    {
        $judul = trim($this->xpath($this->get('/dashboard')->body())->evaluate('string(//title)'));
        $bagian = preg_split('/\s+[·|\-]\s+/u', html_entity_decode($judul));

        return $bagian ? (trim((string) end($bagian)) ?: null) : null;
    }

    /**
     * Unduh berkas export Excel, simpan ke berkas sementara.
     *
     * @return string  path berkas sementara (hapus sesudah dipakai)
     */
    public function unduhExport(string $jalur, array $query = []): string
    {
        $jawab = $this->get($jalur, $query);
        $isi = $jawab->body();

        // Berkas .xlsx adalah ZIP — selalu diawali "PK".
        if (! str_starts_with($isi, 'PK')) {
            throw new GagalTarik("Unduhan {$jalur} bukan berkas Excel. Pastikan akun sumber punya akses ke menu tersebut.");
        }

        $path = tempnam(sys_get_temp_dir(), 'tarik').'.xlsx';
        file_put_contents($path, $isi);

        return $path;
    }

    /**
     * Semua alamat halaman edit dari daftar sebuah master data.
     *
     * @return array<int, string>  jalur relatif, mis. /jurusan/3/edit
     */
    public function daftarEdit(string $sumberDaya): array
    {
        $hasil = [];
        $pola = '#'.preg_quote($this->jalurDasar().'/'.$sumberDaya, '#').'/(\d+)/edit/?$#';

        for ($hal = 1; $hal <= self::MAKS_HALAMAN; $hal++) {
            $xp = $this->xpath($this->get('/'.$sumberDaya, ['page' => $hal])->body());
            $baru = 0;

            foreach ($xp->query('//a[@href]') as $a) {
                /** @var DOMElement $a */
                $jalur = (string) parse_url($a->getAttribute('href'), PHP_URL_PATH);

                if (preg_match($pola, $jalur, $m) && ! isset($hasil[$m[1]])) {
                    $hasil[$m[1]] = "/{$sumberDaya}/{$m[1]}/edit";
                    $baru++;
                }
            }

            // Halaman sesudah yang terakhir menampilkan daftar kosong.
            if ($baru === 0) {
                break;
            }

            $this->jeda();
        }

        return array_values($hasil);
    }

    /**
     * Isi form edit sebagai [field => nilai]. Untuk <select> juga disertakan
     * "{field}__teks" (label opsi terpilih) karena ID di sumber tidak sama
     * dengan ID lokal.
     *
     * @return array<string, string|null>
     */
    public function bacaForm(string $jalur): array
    {
        $xp = $this->xpath($this->get($jalur)->body());
        $form = $xp->query('//form[.//input[@name="_method"]]')->item(0) ?? $xp->query('//main//form')->item(0);

        if (! $form) {
            throw new GagalTarik("Form di {$jalur} tidak ditemukan.");
        }

        $data = [];

        foreach ($xp->query('.//input[@name] | .//select[@name] | .//textarea[@name]', $form) as $el) {
            /** @var DOMElement $el */
            $nama = $el->getAttribute('name');

            if (in_array($nama, ['_token', '_method'], true) || str_contains($nama, '[')) {
                continue;
            }

            switch (strtolower($el->tagName)) {
                case 'textarea':
                    $data[$nama] = $el->textContent;
                    break;
                case 'select':
                    $pilih = $xp->query('.//option[@selected]', $el)->item(0);
                    $data[$nama] = $pilih instanceof DOMElement ? $pilih->getAttribute('value') : '';
                    $data[$nama.'__teks'] = $pilih ? trim($pilih->textContent) : null;
                    break;
                default:
                    $jenis = strtolower($el->getAttribute('type') ?: 'text');
                    if (in_array($jenis, ['checkbox', 'radio'], true)) {
                        // Pola <input hidden value=0> + <input checkbox value=1>: yang
                        // dicentang menimpa nilai hidden, persis seperti saat dikirim.
                        if ($el->hasAttribute('checked')) {
                            $data[$nama] = $el->getAttribute('value');
                        }
                    } elseif (! in_array($jenis, ['submit', 'button', 'file', 'password'], true)) {
                        $data[$nama] = $el->getAttribute('value');
                    }
            }
        }

        return array_map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v, $data);
    }

    /** ID tahun ajaran yang aktif di sumber (dari form edit-nya), null bila tidak ada. */
    public function idTahunAjaranAktif(): ?int
    {
        foreach ($this->daftarEdit('tahun-ajaran') as $jalur) {
            if ((int) ($this->bacaForm($jalur)['is_aktif'] ?? 0) === 1 && preg_match('#/(\d+)/edit$#', $jalur, $m)) {
                return (int) $m[1];
            }
        }

        return null;
    }

    /** @return array<int, array<string, mixed>> */
    public function cookie(): array
    {
        return $this->jar->toArray();
    }

    // =====================================================================

    /** Pastikan sesi sudah lolos OTP dan akunnya bisa membuka menu data. */
    protected function pastikanAkses(): void
    {
        $jawab = $this->get('/siswa', [], false);
        $tujuan = $this->jalurTujuan($jawab);

        if ($jawab->redirect() && preg_match('#/otp/?$#', $tujuan)) {
            throw GagalTarik::perluOtp();
        }

        if ($jawab->redirect() && preg_match('#/login/?$#', $tujuan)) {
            throw GagalTarik::sesiBerakhir();
        }

        if ($jawab->status() === 403) {
            throw new GagalTarik('Login berhasil, tetapi akun ini tidak punya akses ke menu Data Siswa di sumber. Gunakan akun admin.');
        }

        if (! $jawab->successful()) {
            throw new GagalTarik("Data Center sumber menjawab HTTP {$jawab->status()} saat membuka menu Data Siswa.");
        }
    }

    protected function klien(bool $ikutiAlih = true): PendingRequest
    {
        $dasar = $this->dasar;

        return Http::withOptions($this->opsiKoneksi + [
            'cookies' => $this->jar,
            // Pengalihan hanya diikuti di host yang sama — tanpa ini, sumber
            // bisa mengalihkan peladen ke alamat internal (SSRF).
            'allow_redirects' => $ikutiAlih ? [
                'max' => 5,
                'protocols' => ['http', 'https'],
                'track_redirects' => true,
                'on_redirect' => function (RequestInterface $req, $res, UriInterface $uri) use ($dasar) {
                    if (! PengamanUrl::hostSama((string) $uri, $dasar)) {
                        throw new GagalTarik('Data Center sumber mengalihkan ke host lain; penarikan dihentikan.');
                    }
                },
            ] : false,
        ])
            ->withUserAgent('Mozilla/5.0 (compatible; TarikDataCenter/1.0)')
            ->timeout(120)
            ->connectTimeout(10);
    }

    /** @param  array<string, mixed>  $query */
    protected function get(string $jalur, array $query = [], bool $ikutiAlih = true): Response
    {
        try {
            $jawab = $this->klien($ikutiAlih)->get($this->dasar.$jalur, $query);
        } catch (ConnectionException $e) {
            throw new GagalTarik('Data Center sumber tidak bisa dihubungi: '.$e->getMessage());
        }

        if (! $ikutiAlih) {
            return $jawab;
        }

        // Sesi yang berakhir dialihkan kembali ke halaman login / OTP.
        $akhir = $this->jalurAkhir($jawab);

        if ($jalur !== '/login' && preg_match('#/login/?$#', $akhir)) {
            throw GagalTarik::sesiBerakhir();
        }

        if ($jalur !== '/otp' && preg_match('#/otp/?$#', $akhir)) {
            throw GagalTarik::perluOtp();
        }

        if (in_array($jawab->status(), [401, 419], true)) {
            throw GagalTarik::sesiBerakhir();
        }

        if (! $jawab->successful()) {
            throw new GagalTarik("Data Center sumber menjawab HTTP {$jawab->status()} untuk {$jalur}.");
        }

        return $jawab;
    }

    /** POST form tanpa mengikuti pengalihan. */
    protected function kirim(string $jalur, array $data): Response
    {
        try {
            return $this->klien(false)
                ->asForm()
                ->withHeaders(['Referer' => $this->dasar.$jalur])
                ->post($this->dasar.$jalur, $data);
        } catch (ConnectionException $e) {
            throw new GagalTarik('Data Center sumber tidak bisa dihubungi: '.$e->getMessage());
        }
    }

    protected function tokenDari(string $html): string
    {
        $token = $this->xpath($html)->evaluate('string(//input[@name="_token"]/@value)');

        if ($token === '') {
            throw new GagalTarik('Halaman sumber tidak memuat token CSRF; formatnya mungkin sudah berubah.');
        }

        return $token;
    }

    /** Jalur header Location dari jawaban pengalihan. */
    protected function jalurTujuan(Response $jawab): string
    {
        return (string) parse_url((string) $jawab->header('Location'), PHP_URL_PATH);
    }

    /** Jalur URL terakhir sesudah pengalihan diikuti. */
    protected function jalurAkhir(Response $jawab): string
    {
        $riwayat = $jawab->header('X-Guzzle-Redirect-History');

        if ($riwayat !== '') {
            $daftar = array_map('trim', explode(',', $riwayat));

            return (string) parse_url((string) end($daftar), PHP_URL_PATH);
        }

        return (string) ($jawab->effectiveUri()?->getPath() ?? '');
    }

    /** Jalur dasar, mis. "/datacenter" untuk https://host/datacenter. */
    protected function jalurDasar(): string
    {
        return rtrim((string) parse_url($this->dasar, PHP_URL_PATH), '/');
    }

    protected function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $sebelumnya = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($sebelumnya);

        return new DOMXPath($dom);
    }

    protected function jeda(): void
    {
        $ms = (int) config('services.tarik_data.jeda_ms', 200);

        if ($ms > 0 && ! app()->runningUnitTests()) {
            usleep($ms * 1000);
        }
    }
}
