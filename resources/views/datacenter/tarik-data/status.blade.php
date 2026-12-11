@php
    $peta = [
        'perlu_otp' => ['badge-warning', 'Menunggu OTP'],
        'terhubung' => ['badge-info', 'Terhubung'],
        'berjalan'  => ['badge-brand', 'Berjalan'],
        'selesai'   => ['badge-success', 'Selesai'],
        'gagal'     => ['badge-danger', 'Gagal'],
    ];
    [$kelas, $teks] = $peta[$status] ?? ['badge-muted', $status];
@endphp
<span class="{{ $kelas }}">{{ $teks }}</span>
