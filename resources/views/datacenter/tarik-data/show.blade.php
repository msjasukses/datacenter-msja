@extends('layouts.app')
@section('title', 'Tarik Data')
@section('breadcrumb', 'Data Center / Tarik Data / '.($sesi->nama_sumber ?: $sesi->host))

@php
    $berjalan = $sesi->status === \App\Models\TarikData::BERJALAN;
    $perluOtp = $sesi->status === \App\Models\TarikData::PERLU_OTP;
    $putus    = ! $sesi->cookie && $sesi->status !== \App\Models\TarikData::SELESAI;
    $dijeda   = $sesi->status === \App\Models\TarikData::TERHUBUNG && $sesi->pengaturan && $sesi->posisi < $sesi->jumlah_antrean;
    $pilih    = $sesi->status === \App\Models\TarikData::TERHUBUNG && ! $dijeda && ! $putus;
@endphp

@section('content')
<x-page-header :title="'Tarik Data — '.($sesi->nama_sumber ?: $sesi->host)" :subtitle="$sesi->url_sumber">
    <x-slot:action>
        @include('datacenter.tarik-data.status', ['status' => $sesi->status])
        <a href="{{ route('tarik-data.index') }}" class="btn-secondary ml-2">Kembali</a>
    </x-slot:action>
</x-page-header>

{{-- ===== Langkah 1b: OTP ===== --}}
@if($perluOtp && ! $putus)
    <form method="POST" action="{{ route('tarik-data.otp', $sesi) }}" class="card card-pad space-y-4 max-w-md">
        @csrf
        <h3 class="font-semibold text-ink-900">Verifikasi OTP Akun Sumber</h3>
        <p class="text-xs text-ink-600">Akun admin di Data Center sumber memakai verifikasi 2 langkah. Kode OTP sudah dikirim
            oleh Data Center sumber ke email / nomor HP akun tersebut.</p>
        <label class="block">
            <span class="label">Kode OTP</span>
            <input type="text" name="kode" required inputmode="numeric" maxlength="8" class="input tracking-widest" autocomplete="one-time-code">
            @error('kode')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
        </label>
        <button class="btn-primary">Verifikasi</button>
    </form>
@endif

{{-- ===== Sesi login berakhir: hubungkan ulang ===== --}}
@if($putus)
    <form method="POST" action="{{ route('tarik-data.hubungkan-ulang', $sesi) }}" class="card card-pad space-y-4 max-w-xl">
        @csrf
        <h3 class="font-semibold text-ink-900">Hubungkan Ulang</h3>
        <p class="text-xs text-ink-600">Sesi login ke Data Center sumber sudah berakhir.
            @if($sesi->pengaturan && $sesi->posisi < $sesi->jumlah_antrean)
                Penarikan akan dilanjutkan dari data ke-{{ $sesi->posisi + 1 }} setelah terhubung.
            @endif
        </p>
        <div class="grid md:grid-cols-2 gap-4">
            <label class="block">
                <span class="label">Email admin sumber</span>
                <input type="text" name="username" required class="input" autocomplete="off">
            </label>
            <label class="block">
                <span class="label">Password</span>
                <input type="password" name="password" required class="input" autocomplete="new-password">
            </label>
        </div>
        <button class="btn-primary">Hubungkan Ulang</button>
    </form>
@endif

{{-- ===== Langkah 2: pilih data ===== --}}
@if($pilih)
    <form method="POST" action="{{ route('tarik-data.mulai', $sesi) }}" class="card card-pad space-y-4 max-w-2xl">
        @csrf
        <h3 class="font-semibold text-ink-900">2. Pilih Data yang Ditarik</h3>
        @error('data')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror

        <label class="flex items-center gap-2 text-sm font-medium text-ink-800 pb-2 border-b border-slate-100">
            <input type="checkbox" id="pilihSemua" checked class="rounded border-slate-300 text-brand-600 focus:ring-brand-500">
            Pilih semua
        </label>
        <div class="grid sm:grid-cols-2 gap-2">
            @foreach($pilihan as $kode => $def)
                <label class="flex items-start gap-2 text-sm text-ink-700 p-2 rounded-lg hover:bg-slate-50">
                    <input type="checkbox" name="data[]" value="{{ $kode }}" class="pilih-data mt-0.5 rounded border-slate-300 text-brand-600 focus:ring-brand-500"
                           @checked(in_array($kode, old('data', $sesi->pengaturan['data'] ?? array_keys($pilihan)), true))>
                    <span>
                        {{ $def['label'] }}
                        <span class="block text-[11px] text-ink-500">{{ $def['jenis'] === 'excel' ? 'via Export Excel sumber' : 'dibaca dari form edit sumber' }}</span>
                    </span>
                </label>
            @endforeach
        </div>
        <p class="text-xs text-ink-500">Rombel, penugasan, dan kelas moving merujuk tahun ajaran, jurusan, mapel, dan guru —
            ikutkan master data bila di aplikasi ini belum ada.</p>
        <div class="pt-2 border-t border-slate-100">
            <button class="btn-primary"><x-icon name="download" class="w-4 h-4"/> Mulai Tarik</button>
        </div>
    </form>
@endif

{{-- ===== Langkah 3: kemajuan & hasil ===== --}}
@if($sesi->pengaturan && ! $pilih)
    <div class="card card-pad space-y-4" id="kartu-kemajuan">
        <div class="flex items-center justify-between gap-3">
            <h3 class="font-semibold text-ink-900">Kemajuan</h3>
            <div class="flex gap-2">
                @if($berjalan)
                    <form method="POST" action="{{ route('tarik-data.jeda', $sesi) }}">@csrf<button class="btn-secondary">Jeda</button></form>
                @elseif($dijeda && ! $putus)
                    <form method="POST" action="{{ route('tarik-data.lanjutkan', $sesi) }}">@csrf<button class="btn-primary">Lanjutkan</button></form>
                @endif
            </div>
        </div>

        <div>
            <div class="flex justify-between text-xs text-ink-600 mb-1">
                <span id="teks-tahap">
                    @if($berjalan) Menarik {{ $pilihan[$sesi->antrean[$sesi->posisi] ?? '']['label'] ?? '' }}…
                    @elseif($sesi->status === 'selesai') Selesai {{ $sesi->selesai_at?->format('d/m/Y H:i') }}
                    @else Dihentikan @endif
                </span>
                <span id="teks-posisi">{{ $sesi->posisi }} / {{ $sesi->jumlah_antrean }}</span>
            </div>
            <div class="h-3 rounded-full bg-slate-100 overflow-hidden">
                <div id="bar" class="h-full bg-brand-600 transition-all" style="width: {{ $sesi->status === 'selesai' ? 100 : $sesi->persen }}%"></div>
            </div>
        </div>

        <p id="pesan" class="hidden p-3 rounded-lg bg-rose-50 border border-rose-200 text-sm text-rose-700"></p>

        <div class="overflow-x-auto">
            <table class="table-modern w-full">
                <thead><tr><th>Data</th><th class="text-right">Berhasil</th><th class="text-right">Gagal</th><th>Status</th></tr></thead>
                <tbody>
                    @foreach($sesi->antrean ?? [] as $i => $kode)
                        @php $h = $sesi->hasil[$kode] ?? null; @endphp
                        <tr data-kode="{{ $kode }}">
                            <td>{{ $pilihan[$kode]['label'] ?? $kode }}</td>
                            <td class="text-right sel-sukses">{{ $h['sukses'] ?? '-' }}</td>
                            <td class="text-right sel-gagal">{{ $h['gagal'] ?? '-' }}</td>
                            <td class="sel-status">
                                @if($i < $sesi->posisi) <span class="{{ $h ? 'badge-success' : 'badge-danger' }}">{{ $h ? 'Selesai' : 'Gagal' }}</span>
                                @elseif($i === $sesi->posisi && $berjalan) <span class="badge-brand">Diproses…</span>
                                @else <span class="badge-muted">Menunggu</span> @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <div id="kotak-galat" class="{{ count($sesi->galat ?? []) ? '' : 'hidden' }} card card-pad mt-6">
        <div class="font-semibold text-rose-700 mb-2"><span id="jumlah-galat">{{ count($sesi->galat ?? []) }}</span> baris/data gagal</div>
        <ul id="daftar-galat" class="list-disc pl-5 text-rose-600 text-xs space-y-0.5 max-h-72 overflow-auto">
            @foreach($sesi->galat ?? [] as $g)<li>{{ $g }}</li>@endforeach
        </ul>
    </div>

    @if(count($sesi->catatan ?? []))
        <div class="card card-pad mt-6">
            <div class="font-semibold text-amber-800 mb-2">Master data dibuat otomatis saat import — mohon diperiksa:</div>
            <ul class="list-disc pl-5 text-amber-700 text-xs space-y-0.5 max-h-72 overflow-auto">
                @foreach($sesi->catatan as $c)<li>{{ $c }}</li>@endforeach
            </ul>
        </div>
    @endif

    @if($sesi->status === 'selesai')
        <div class="mt-6">
            <a href="{{ route('tarik-data.index') }}" class="btn-secondary">Tarik lagi dari awal</a>
        </div>
    @endif
@endif
@endsection

@push('scripts')
<script>
    document.getElementById('pilihSemua')?.addEventListener('change', function () {
        document.querySelectorAll('.pilih-data').forEach(cb => cb.checked = this.checked);
    });

    @if($berjalan)
    (function () {
        const url = @json(route('tarik-data.langkah', $sesi));
        const token = document.querySelector('meta[name=csrf-token]').content;
        const el = id => document.getElementById(id);
        let gagalBeruntun = 0;

        function tampilkan(d) {
            const selesai = d.status === 'selesai';
            el('bar').style.width = (selesai ? 100 : d.persen) + '%';
            el('teks-posisi').textContent = d.posisi + ' / ' + d.total;
            el('teks-tahap').textContent = selesai ? 'Selesai' : (d.berikut ? 'Menarik ' + d.berikut + '…' : 'Memproses…');

            document.querySelectorAll('tr[data-kode]').forEach((tr, i) => {
                const h = d.hasil[tr.dataset.kode];
                if (h) {
                    tr.querySelector('.sel-sukses').textContent = h.sukses;
                    tr.querySelector('.sel-gagal').textContent = h.gagal;
                }
                const st = tr.querySelector('.sel-status');
                if (i < d.posisi) st.innerHTML = h ? '<span class="badge-success">Selesai</span>' : '<span class="badge-danger">Gagal</span>';
                else if (i === d.posisi && !selesai) st.innerHTML = '<span class="badge-brand">Diproses…</span>';
            });

            if (d.jumlah_galat) {
                el('kotak-galat').classList.remove('hidden');
                el('jumlah-galat').textContent = d.jumlah_galat;
                el('daftar-galat').innerHTML = '';
                d.galat.forEach(g => {
                    const li = document.createElement('li');
                    li.textContent = g;
                    el('daftar-galat').appendChild(li);
                });
            }
        }

        async function jalan() {
            // Satu langkah = satu jenis data; import siswa bisa lama, jadi batasnya longgar.
            // Posisi tersimpan di peladen, jadi aman diulang bila permintaan terputus.
            const batal = new AbortController();
            const waktuHabis = setTimeout(() => batal.abort(), 900000);

            try {
                const r = await fetch(url, {
                    method: 'POST',
                    headers: {'X-CSRF-TOKEN': token, 'Accept': 'application/json'},
                    signal: batal.signal,
                });
                clearTimeout(waktuHabis);
                const d = await r.json();
                tampilkan(d);

                if (!r.ok) {
                    el('pesan').textContent = d.pesan || 'Terjadi kesalahan.';
                    el('pesan').classList.remove('hidden');
                    if (r.status === 409) { setTimeout(() => location.reload(), 2000); }
                    return;
                }
                gagalBeruntun = 0;

                if (d.status === 'berjalan') {
                    setTimeout(jalan, d.sibuk ? 3000 : 300);
                } else {
                    location.reload();
                }
            } catch (e) {
                clearTimeout(waktuHabis);
                if (++gagalBeruntun <= 5) {
                    setTimeout(jalan, 3000 * gagalBeruntun);
                } else {
                    el('pesan').textContent = 'Koneksi terputus. Muat ulang halaman untuk melanjutkan.';
                    el('pesan').classList.remove('hidden');
                }
            }
        }

        jalan();
    })();
    @endif
</script>
@endpush
