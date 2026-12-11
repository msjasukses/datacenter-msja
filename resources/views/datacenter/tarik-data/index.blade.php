@extends('layouts.app')
@section('title', 'Tarik Data')
@section('breadcrumb', 'Data Center / Tarik Data')

@section('content')
<x-page-header title="Tarik Data" subtitle="Ambil data induk dari aplikasi Data Center lain dengan login admin di sana"/>

<div class="grid lg:grid-cols-2 gap-6">
    <form method="POST" action="{{ route('tarik-data.hubungkan') }}" class="card card-pad space-y-4">
        @csrf
        <h3 class="font-semibold text-ink-900">1. Hubungkan ke Data Center Sumber</h3>

        <label class="block">
            <span class="label">Alamat Data Center <span class="text-rose-500">*</span></span>
            <input type="text" name="url" value="{{ old('url') }}" required class="input"
                   placeholder="https://smpn40.cyberedugarage.id/datacenter/login">
            <p class="mt-1 text-xs text-ink-500">Boleh tempel alamat halaman login atau dashboard-nya.</p>
            @error('url')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
        </label>

        <div class="grid md:grid-cols-2 gap-4">
            <label class="block">
                <span class="label">Email admin sumber <span class="text-rose-500">*</span></span>
                <input type="text" name="username" value="{{ old('username') }}" required class="input" autocomplete="off">
                @error('username')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
            </label>
            <label class="block">
                <span class="label">Password <span class="text-rose-500">*</span></span>
                <input type="password" name="password" required class="input" autocomplete="new-password">
                @error('password')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
            </label>
        </div>

        <label class="flex items-start gap-2 text-sm text-ink-700">
            <input type="checkbox" name="berwenang" value="1" @checked(old('berwenang'))
                   class="mt-0.5 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
            <span>Saya berwenang mengambil data dari Data Center tersebut (milik sekolah sendiri / atas izin pengelolanya).</span>
        </label>
        @error('berwenang')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror

        <div class="pt-2 border-t border-slate-100">
            <button class="btn-primary"><x-icon name="arrow-right" class="w-4 h-4"/> Hubungkan</button>
        </div>
    </form>

    <div class="card card-pad space-y-3 text-sm">
        <h3 class="font-semibold text-ink-900">Cara kerja</h3>
        <ol class="list-decimal pl-5 text-xs text-ink-600 space-y-1.5">
            <li>Aplikasi ini login ke Data Center sumber dengan akun admin yang Anda masukkan
                (bila akun memakai OTP, Anda akan diminta kodenya). Password <strong>tidak disimpan</strong> —
                yang disimpan hanya cookie sesi, terenkripsi, dan dibuang setelah selesai.</li>
            <li>Pilih data yang akan ditarik. Urutannya diatur otomatis: master data → guru → rombel → siswa →
                penugasan guru mapel → kelas moving.</li>
            <li>Guru, rombel, siswa, penugasan, dan kelas moving diambil dari <em>Export Excel</em> di sumber lalu
                dimasukkan lewat mesin <em>Import</em> yang sama — aturan pencocokannya sama persis
                (NISN untuk siswa, NIP/NUPTK untuk guru, kode untuk master).</li>
            <li>Data yang sudah ada <strong>diperbarui</strong>, yang belum ada <strong>ditambahkan</strong>.
                Tidak ada data lokal yang dihapus.</li>
        </ol>
        <div class="p-3 rounded-lg bg-amber-50 border border-amber-200 text-xs text-amber-800 space-y-1">
            <div class="font-semibold">Perlu diketahui</div>
            <ul class="list-disc pl-5 space-y-0.5">
                <li>Password siswa/guru <strong>tidak ikut</strong> (sumber tidak pernah mengeluarkannya). Akun baru
                    mendapat password bawaan import: NISN untuk siswa. Akun yang sudah ada tetap memakai password lamanya.</li>
                <li>Rombel siswa dan penugasan guru mapel diambil untuk <strong>tahun ajaran aktif</strong> saja;
                    riwayat rombel siswa di tahun ajaran lama tidak ikut. Ikutkan <em>Tahun Ajaran</em> supaya TA aktif di sini sama dengan sumber.</li>
                <li>Foto, profil sekolah, dan pengguna admin tidak ikut ditarik.</li>
            </ul>
        </div>
    </div>
</div>

<div class="card mt-6">
    <div class="card-header"><h3 class="font-semibold text-ink-900">Riwayat Penarikan</h3></div>
    <div class="overflow-x-auto">
        <table class="table-modern w-full">
            <thead>
                <tr><th>Waktu</th><th>Sumber</th><th>Oleh</th><th>Status</th><th>Kemajuan</th><th></th></tr>
            </thead>
            <tbody>
                @forelse($riwayat as $r)
                    <tr>
                        <td class="whitespace-nowrap">{{ $r->created_at->format('d/m/Y H:i') }}</td>
                        <td>
                            <div class="font-medium text-ink-900">{{ $r->nama_sumber ?: $r->host }}</div>
                            <div class="text-xs text-ink-500">{{ $r->url_sumber }}</div>
                        </td>
                        <td>{{ $r->user?->name ?? '-' }}</td>
                        <td>@include('datacenter.tarik-data.status', ['status' => $r->status])</td>
                        <td>{{ $r->pengaturan ? $r->posisi.' / '.$r->jumlah_antrean.' data' : '-' }}</td>
                        <td class="text-right whitespace-nowrap">
                            <a href="{{ route('tarik-data.show', $r) }}" class="btn-secondary">Buka</a>
                            <form method="POST" action="{{ route('tarik-data.destroy', $r) }}" class="inline"
                                  onsubmit="return confirm('Hapus riwayat ini? Data yang sudah ditarik tetap tersimpan.')">
                                @csrf @method('DELETE')
                                <button class="btn-ghost p-2 text-rose-600"><x-icon name="trash" class="w-4 h-4"/></button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-ink-500 py-6">Belum ada penarikan.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
