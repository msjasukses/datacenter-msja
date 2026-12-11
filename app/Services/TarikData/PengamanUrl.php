<?php

namespace App\Services\TarikData;

/**
 * Penjaga alamat sumber yang dimasukkan admin.
 *
 * Fitur tarik data membuat peladen aplikasi ini menghubungi alamat yang
 * diketik pengguna. Tanpa penjagaan, alamat itu bisa diarahkan ke layanan
 * internal peladen sendiri (http://127.0.0.1:3306, http://169.254.169.254/
 * milik penyedia cloud, dsb. — celah SSRF). Karena itu alamatnya hanya boleh
 * http/https dan nama hostnya harus mengarah ke IP publik — kecuali
 * TARIK_DATA_IZINKAN_LOKAL dinyalakan, untuk Data Center sumber yang memang
 * berada di jaringan lokal yang sama.
 *
 * IP hasil pemeriksaan dikunci pada koneksi (CURLOPT_RESOLVE), sehingga nama
 * host tidak bisa "berganti arah" ke IP internal sesudah diperiksa.
 */
final class PengamanUrl
{
    /** Rapikan alamat: tambahkan https:// bila lupa, buang query/fragmen dan garis miring di ujung. */
    public static function rapikan(string $alamat): string
    {
        $alamat = trim($alamat);

        if ($alamat !== '' && ! preg_match('#^[a-z][a-z0-9+.-]*://#i', $alamat)) {
            $alamat = 'https://'.$alamat;
        }

        $bagian = parse_url($alamat);

        if (! $bagian || empty($bagian['host'])) {
            throw new GagalTarik('Alamat Data Center sumber tidak valid.');
        }

        $skema = strtolower($bagian['scheme'] ?? '');

        if (! in_array($skema, ['http', 'https'], true)) {
            throw new GagalTarik('Alamat Data Center sumber harus diawali http:// atau https://.');
        }

        $port = isset($bagian['port']) ? ':'.$bagian['port'] : '';
        $jalur = rtrim($bagian['path'] ?? '', '/');

        return $skema.'://'.strtolower($bagian['host']).$port.$jalur;
    }

    /**
     * Pastikan host alamat ini boleh dihubungi, lalu kembalikan opsi koneksi
     * yang mengunci IP-nya.
     *
     * @return array<string, mixed>  opsi Guzzle
     */
    public static function opsiKoneksi(string $alamat): array
    {
        $bagian = parse_url($alamat);
        $host = $bagian['host'] ?? '';
        $skema = strtolower($bagian['scheme'] ?? 'https');
        $port = $bagian['port'] ?? ($skema === 'http' ? 80 : 443);

        $ip = self::alamatIp($host);

        if ($ip === null) {
            throw new GagalTarik("Host \"{$host}\" tidak ditemukan. Periksa kembali alamatnya.");
        }

        if (! self::izinkanLokal() && ! self::ipPublik($ip)) {
            throw new GagalTarik(
                "Alamat \"{$host}\" mengarah ke jaringan lokal/internal dan tidak diizinkan. "
                .'Bila Data Center sumber memang berada di jaringan lokal, nyalakan TARIK_DATA_IZINKAN_LOKAL di .env.'
            );
        }

        $opsi = [];

        if (defined('CURLOPT_RESOLVE') && filter_var($host, FILTER_VALIDATE_IP) === false) {
            $opsi['curl'] = [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]];
        }

        return $opsi;
    }

    /** Apakah dua alamat berada pada host yang sama? */
    public static function hostSama(string $a, string $b): bool
    {
        $ha = strtolower((string) parse_url($a, PHP_URL_HOST));
        $hb = strtolower((string) parse_url($b, PHP_URL_HOST));

        return $ha !== '' && $ha === $hb;
    }

    public static function izinkanLokal(): bool
    {
        return (bool) config('services.tarik_data.izinkan_lokal', false);
    }

    protected static function alamatIp(string $host): ?string
    {
        $host = trim($host, '[]');

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $host;
        }

        $ip = gethostbyname($host);

        return $ip === $host ? null : $ip;
    }

    protected static function ipPublik(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }
}
