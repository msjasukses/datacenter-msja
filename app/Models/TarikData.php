<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu sesi penarikan data dari aplikasi Data Center lain.
 *
 * Lihat migration create_tarik_data_table dan App\Services\TarikData.
 */
class TarikData extends Model
{
    protected $table = 'tarik_data';

    public const PERLU_OTP = 'perlu_otp';

    public const TERHUBUNG = 'terhubung';

    public const BERJALAN = 'berjalan';

    public const SELESAI = 'selesai';

    public const GAGAL = 'gagal';

    /** Batas galat/catatan yang disimpan, supaya kolomnya tidak membengkak. */
    public const MAKS_GALAT = 300;

    protected $fillable = [
        'user_id', 'url_sumber', 'nama_sumber', 'status', 'cookie', 'pengaturan',
        'antrean', 'posisi', 'hasil', 'galat', 'catatan', 'selesai_at',
    ];

    protected $casts = [
        'cookie' => 'encrypted:array',
        'pengaturan' => 'array',
        'antrean' => 'array',
        'hasil' => 'array',
        'galat' => 'array',
        'catatan' => 'array',
        'selesai_at' => 'datetime',
    ];

    protected $hidden = ['cookie'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function getJumlahAntreanAttribute(): int
    {
        return count($this->antrean ?? []);
    }

    public function getPersenAttribute(): int
    {
        $total = $this->jumlah_antrean;

        return $total === 0 ? 0 : (int) floor($this->posisi / $total * 100);
    }

    public function getHostAttribute(): string
    {
        return (string) parse_url($this->url_sumber, PHP_URL_HOST);
    }

    public function catatGalat(string $pesan): void
    {
        $this->tambah('galat', $pesan);
    }

    public function catatCatatan(string $pesan): void
    {
        $this->tambah('catatan', $pesan);
    }

    protected function tambah(string $kolom, string $pesan): void
    {
        $isi = $this->{$kolom} ?? [];

        if (count($isi) < self::MAKS_GALAT) {
            $isi[] = $pesan;
            $this->{$kolom} = $isi;
        }
    }
}
