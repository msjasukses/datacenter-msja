@extends('layouts.app')
@section('title', 'Import Ubah Password '.$cfg['label'])
@section('breadcrumb', 'Data Center / Import Ubah Password')

@php
    $kunciLabel = implode(' / ', array_map('strtoupper', $cfg['kunci']));
@endphp

@section('content')
<x-page-header title="Import Ubah Password" subtitle="Ganti password banyak akun siswa atau guru sekaligus lewat file Excel">
    <x-slot:action>
        <a href="{{ route($tipe === 'siswa' ? 'siswa.index' : 'guru.index') }}" class="btn-secondary">
            <x-icon name="{{ $tipe === 'siswa' ? 'users' : 'user-tie' }}" class="w-4 h-4"/> Data {{ $cfg['label'] }}
        </a>
    </x-slot:action>
</x-page-header>

{{-- Tab Siswa / Guru --}}
<div class="flex gap-1 p-1 mb-4 bg-white border border-slate-200 rounded-xl w-fit shadow-soft">
    @foreach(['siswa' => ['Siswa', 'users'], 'guru' => ['Guru', 'user-tie']] as $key => [$lbl, $ico])
        <a href="{{ route('ubah-password.index', ['tipe' => $key]) }}"
           class="flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-semibold transition
                  {{ $tipe === $key ? 'bg-brand-600 text-white shadow-soft' : 'text-ink-600 hover:bg-brand-50 hover:text-brand-700' }}">
            <x-icon name="{{ $ico }}" class="w-4 h-4"/> Password {{ $lbl }}
        </a>
    @endforeach
</div>

<div class="grid lg:grid-cols-2 gap-6">
    <div class="space-y-6">
        {{-- Langkah 1: unduh template --}}
        <form method="GET" action="{{ route('ubah-password.template', $tipe) }}" class="card card-pad space-y-4">
            <h3 class="font-semibold text-ink-900">1. Unduh Template</h3>
            <p class="text-xs text-ink-600">
                Template berisi daftar {{ number_format($total) }} akun {{ strtolower($cfg['label']) }} yang sudah ada
                yang diambil langsung dari database (identitas{{ $tipe === 'siswa' ? ', rombel' : '' }} &amp; tanggal lahir),
                dengan kolom <code>password</code> kosong. Tinggal isi password baru pada baris yang ingin diubah.
            </p>

            @if($tipe === 'siswa')
                <label class="block">
                    <span class="label">Rombel (opsional)</span>
                    <select name="rombel" class="select w-full">
                        <option value="">Semua siswa</option>
                        @foreach($rombelList as $rb)
                            <option value="{{ $rb->id }}">{{ $rb->nama_rombel }}</option>
                        @endforeach
                    </select>
                </label>
            @endif

            <div class="pt-2 border-t border-slate-100">
                <button class="btn-secondary">Unduh Template {{ $cfg['label'] }}</button>
            </div>
        </form>

        {{-- Langkah 2: upload --}}
        <form method="POST" action="{{ route('ubah-password.import', $tipe) }}" enctype="multipart/form-data"
              class="card card-pad space-y-4">
            @csrf
            <h3 class="font-semibold text-ink-900">2. Upload File Password {{ $cfg['label'] }}</h3>

            <label class="block">
                <span class="label">Pilih file (.xlsx, .xls, .csv)</span>
                <input type="file" name="file" accept=".xlsx,.xls,.csv" required
                       class="input file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:bg-brand-50 file:text-brand-700 file:font-semibold">
                @error('file')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                <p class="mt-1 text-xs text-ink-500">Maks. 5 MB.</p>
            </label>

            <label class="flex items-start gap-2 text-sm text-ink-700">
                <input type="checkbox" name="unlock" value="1" checked class="mt-0.5 rounded border-slate-300">
                <span>Buka juga kunci akun yang sedang terkunci (karena salah login berulang).</span>
            </label>

            <div class="flex items-center gap-2 pt-2 border-t border-slate-100">
                <button class="btn-primary"
                        onclick="return confirm('Password akun {{ strtolower($cfg['label']) }} pada file akan diganti. Lanjutkan?')">
                    Mulai Ubah Password
                </button>
            </div>

            @if(session('importNotes') && count(session('importNotes')))
                <div class="p-3 rounded-lg bg-sky-50 border border-sky-200 text-xs text-sky-700 space-y-0.5">
                    @foreach(session('importNotes') as $note)<div>{{ $note }}</div>@endforeach
                </div>
            @endif

            @if(session('importErrors') && count(session('importErrors')))
                <div class="p-3 rounded-lg bg-rose-50 border border-rose-200 text-sm">
                    <div class="font-semibold text-rose-700 mb-2">{{ count(session('importErrors')) }} baris gagal:</div>
                    <ul class="list-disc pl-5 text-rose-600 text-xs space-y-0.5 max-h-48 overflow-auto">
                        @foreach(session('importErrors') as $err)<li>{{ $err }}</li>@endforeach
                    </ul>
                </div>
            @endif
        </form>
    </div>

    <div class="card card-pad space-y-4 text-sm">
        <div>
            <h3 class="font-semibold text-ink-900">Format File</h3>
            <code class="mt-2 block text-[10px] bg-slate-50 p-2 rounded border border-slate-200 break-all">
                {{ implode(' | ', $cfg['headers']) }}
            </code>
        </div>
        <ul class="text-xs text-ink-600 list-disc pl-5 space-y-1">
            <li>Akun dicocokkan lewat <strong>{{ $kunciLabel }}</strong> — cukup salah satu terisi.
                Kolom nama{{ $tipe === 'siswa' ? ', rombel,' : '' }} dan tanggal_lahir hanya sebagai keterangan.</li>
            <li>Baris dengan <code>password</code> <strong>kosong dilewati</strong>; password lamanya tidak berubah.</li>
            <li>Password minimal <strong>{{ \App\Services\Master\PasswordExcelService::MIN_LENGTH }} karakter</strong>.</li>
            <li>Agar password berupa angka (mis. tanggal lahir <code>01022010</code>) tidak kehilangan angka 0 di depan,
                biarkan kolom bertipe <em>Text</em> seperti di template.</li>
            <li>Header boleh tidak di baris pertama; kolom lain di file diabaikan.</li>
            <li>Akun yang sama muncul dua kali → hanya baris pertama yang dipakai.</li>
        </ul>
        <div class="p-3 rounded-lg bg-amber-50 border border-amber-200 text-xs text-amber-800">
            File ini berisi password dalam bentuk teks biasa. Hapus file setelah selesai dan bagikan password
            ke {{ strtolower($cfg['label']) }} lewat jalur yang aman.
        </div>
    </div>
</div>
@endsection
