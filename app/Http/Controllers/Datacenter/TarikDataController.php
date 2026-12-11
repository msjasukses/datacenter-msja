<?php

namespace App\Http\Controllers\Datacenter;

use App\Http\Controllers\Controller;
use App\Models\TarikData;
use App\Services\TarikData\GagalTarik;
use App\Services\TarikData\TarikDataService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/**
 * Tarik data induk dari aplikasi Data Center lain (khusus admin).
 *
 * Alurnya: masukkan alamat + akun admin sumber (+ OTP bila ada) → pilih data
 * → data ditarik bertahap lewat permintaan AJAX ke langkah().
 * Lihat App\Services\TarikData\TarikDataService.
 */
class TarikDataController extends Controller
{
    public function __construct(protected TarikDataService $tarik) {}

    public function index()
    {
        return view('datacenter.tarik-data.index', [
            'riwayat' => TarikData::with('user')->latest()->limit(20)->get(),
        ]);
    }

    /** Langkah 1 — login ke sumber. */
    public function hubungkan(Request $r)
    {
        $data = $r->validate([
            'url' => 'required|string|max:255',
            'username' => 'required|string|max:150',
            'password' => 'required|string|max:255',
            'berwenang' => 'accepted',
        ], [
            'berwenang.accepted' => 'Centang pernyataan bahwa Anda berwenang mengambil data dari Data Center tersebut.',
        ], [
            'url' => 'Alamat Data Center', 'username' => 'Email admin',
        ]);

        $this->panjangkanWaktu(120);

        try {
            $sesi = $this->tarik->hubungkan($data['url'], $data['username'], $data['password'], Auth::id());
        } catch (GagalTarik $e) {
            return back()->withInput($r->except('password'))->with('error', $e->getMessage());
        }

        return redirect()->route('tarik-data.show', $sesi)->with(
            'success',
            $sesi->status === TarikData::PERLU_OTP
                ? 'Login diterima. Masukkan kode OTP yang dikirim Data Center sumber.'
                : 'Terhubung ke '.($sesi->nama_sumber ?: $sesi->host).'. Pilih data yang akan ditarik.'
        );
    }

    /** Langkah 1b — verifikasi OTP akun sumber. */
    public function otp(Request $r, TarikData $tarikData)
    {
        $data = $r->validate(['kode' => 'required|string|min:4|max:8']);

        if ($tarikData->status !== TarikData::PERLU_OTP) {
            return redirect()->route('tarik-data.show', $tarikData);
        }

        try {
            $this->tarik->verifikasiOtp($tarikData, $data['kode']);
        } catch (GagalTarik $e) {
            if ($e->sesiHabis()) {
                $tarikData->update(['status' => TarikData::GAGAL, 'cookie' => null]);
            }

            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('tarik-data.show', $tarikData)->with('success', 'Verifikasi OTP berhasil. Pilih data yang akan ditarik.');
    }

    /** Hubungkan ulang sesi yang login-nya kedaluwarsa, tanpa kehilangan posisi. */
    public function hubungkanUlang(Request $r, TarikData $tarikData)
    {
        $data = $r->validate([
            'username' => 'required|string|max:150',
            'password' => 'required|string|max:255',
        ]);

        $this->panjangkanWaktu(120);

        try {
            $this->tarik->hubungkan($tarikData->url_sumber, $data['username'], $data['password'], Auth::id(), $tarikData);
        } catch (GagalTarik $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('tarik-data.show', $tarikData)->with('success', 'Terhubung kembali.');
    }

    /** Pilih data (terhubung) atau kemajuan (berjalan/selesai), tergantung status sesi. */
    public function show(TarikData $tarikData)
    {
        return view('datacenter.tarik-data.show', [
            'sesi' => $tarikData,
            'pilihan' => TarikDataService::DATA,
        ]);
    }

    public function mulai(Request $r, TarikData $tarikData)
    {
        $data = $r->validate([
            'data' => 'required|array|min:1',
            'data.*' => ['string', Rule::in(array_keys(TarikDataService::DATA))],
        ], [], ['data' => 'Data yang ditarik']);

        if ($tarikData->status === TarikData::BERJALAN) {
            return back()->with('error', 'Penarikan sedang berjalan.');
        }

        if (! $tarikData->cookie) {
            return back()->with('error', 'Sesi login ke sumber sudah berakhir. Hubungkan ulang terlebih dahulu.');
        }

        $this->tarik->mulai($tarikData, $data['data']);

        return redirect()->route('tarik-data.show', $tarikData);
    }

    /** Langkah 3 — dipanggil berulang oleh halaman kemajuan (AJAX). */
    public function langkah(TarikData $tarikData)
    {
        // Import ratusan siswa (hash password akun baru) bisa memakan waktu lama.
        $this->panjangkanWaktu(0);

        // Dua tab yang membuka sesi yang sama tidak boleh menarik bersamaan.
        $kunci = Cache::lock('tarik-data:'.$tarikData->id, 900);

        if (! $kunci->get()) {
            return response()->json($this->ringkasan($tarikData->fresh()) + ['sibuk' => true]);
        }

        try {
            $this->tarik->langkah($tarikData);
        } catch (GagalTarik $e) {
            return response()->json($this->ringkasan($tarikData->fresh()) + ['pesan' => $e->getMessage()], 409);
        } finally {
            $kunci->release();
        }

        return response()->json($this->ringkasan($tarikData->fresh()));
    }

    public function jeda(TarikData $tarikData)
    {
        if ($tarikData->status === TarikData::BERJALAN) {
            $tarikData->update(['status' => TarikData::TERHUBUNG]);
        }

        return redirect()->route('tarik-data.show', $tarikData)->with('success', 'Penarikan dihentikan sementara.');
    }

    public function lanjutkan(TarikData $tarikData)
    {
        if ($tarikData->status === TarikData::TERHUBUNG && $tarikData->pengaturan && $tarikData->cookie) {
            $tarikData->update(['status' => TarikData::BERJALAN]);
        }

        return redirect()->route('tarik-data.show', $tarikData);
    }

    public function destroy(TarikData $tarikData)
    {
        $tarikData->delete();

        return redirect()->route('tarik-data.index')
            ->with('success', 'Riwayat penarikan dihapus. Data yang sudah ditarik tetap tersimpan.');
    }

    // =====================================================================

    /** @return array<string, mixed> */
    protected function ringkasan(TarikData $sesi): array
    {
        $berikut = $sesi->antrean[$sesi->posisi] ?? null;

        return [
            'status' => $sesi->status,
            'posisi' => $sesi->posisi,
            'total' => $sesi->jumlah_antrean,
            'persen' => $sesi->persen,
            'berikut' => $berikut ? TarikDataService::DATA[$berikut]['label'] : null,
            'hasil' => $sesi->hasil ?? [],
            'galat' => array_slice($sesi->galat ?? [], -30),
            'jumlah_galat' => count($sesi->galat ?? []),
        ];
    }

    protected function panjangkanWaktu(int $detik): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit($detik);
        }
    }
}
