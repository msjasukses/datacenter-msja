<?php

namespace App\Services\TarikData;

use RuntimeException;

/**
 * Kegagalan yang pesannya layak ditunjukkan ke admin apa adanya — login
 * ditolak, alamat tidak bisa dihubungi, aplikasi tidak dikenali, dsb.
 */
class GagalTarik extends RuntimeException
{
    /** Sesi login di sumber sudah berakhir; perlu login ulang. */
    public static function sesiBerakhir(): self
    {
        return new self('Sesi login di Data Center sumber sudah berakhir. Hubungkan ulang dengan memasukkan password.', 419);
    }

    /** Akun sumber memakai verifikasi 2 langkah (OTP). */
    public static function perluOtp(): self
    {
        return new self('Akun ini memakai verifikasi OTP. Masukkan kode OTP yang dikirim oleh Data Center sumber.', 428);
    }

    public function sesiHabis(): bool
    {
        return $this->getCode() === 419;
    }

    public function butuhOtp(): bool
    {
        return $this->getCode() === 428;
    }
}
