<?php

namespace App\Http\Controllers\Datacenter;

use App\Http\Controllers\Controller;
use App\Models\RombonganBelajar;
use App\Services\Master\PasswordExcelService;
use Illuminate\Http\Request;

/**
 * Menu Import Ubah Password — ganti password banyak akun Siswa / Guru
 * sekaligus lewat file Excel.
 *
 *  - index    : halaman upload per tipe (siswa/guru)
 *  - template : unduh daftar akun dengan kolom password kosong
 *  - import   : proses file dan ganti password akun yang cocok
 */
class UbahPasswordController extends Controller
{
    public function __construct(protected PasswordExcelService $svc) {}

    public function index(Request $r)
    {
        $tipe = in_array($r->tipe, ['siswa', 'guru'], true) ? $r->tipe : 'siswa';
        $cfg = PasswordExcelService::tipe($tipe);

        $rombelList = $tipe === 'siswa'
            ? RombonganBelajar::whereHas('tahunAjaran', fn ($x) => $x->where('is_aktif', true))
                ->orderBy('tingkat')->orderBy('nama_rombel')->get()
            : collect();

        $total = $cfg['model']::count();

        return view('datacenter.ubah-password.index', compact('tipe', 'cfg', 'rombelList', 'total'));
    }

    public function template(Request $r, string $tipe)
    {
        return $this->svc->template($tipe, $r->integer('rombel') ?: null);
    }

    public function import(Request $r, string $tipe)
    {
        PasswordExcelService::tipe($tipe); // 404 untuk tipe tidak dikenal
        $r->validate(['file' => 'required|file|mimes:xlsx,xls,csv|max:5120']);

        // Hash bcrypt per baris cukup berat untuk ratusan siswa.
        set_time_limit(0);

        $result = $this->svc->import($tipe, $r->file('file'), $r->boolean('unlock'));

        return redirect()->route('ubah-password.index', ['tipe' => $tipe])
            ->with($result->success ? 'success' : 'error',
                "Ubah password selesai: {$result->success} akun berhasil, {$result->failed} gagal.")
            ->with('importErrors', $result->errors)
            ->with('importNotes', $result->notes);
    }
}
