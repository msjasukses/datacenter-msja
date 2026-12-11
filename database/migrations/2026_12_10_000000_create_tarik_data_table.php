<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Riwayat sesi "Tarik Data" — menarik data induk (master, guru, rombel,
 * siswa, penugasan, kelas moving) dari aplikasi Data Center lain dengan
 * login sebagai admin di sana. Lihat App\Services\TarikData.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tarik_data', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('url_sumber', 255);
            $table->string('nama_sumber', 150)->nullable();
            // perlu_otp | terhubung | berjalan | selesai | gagal
            $table->string('status', 20)->default('terhubung');
            $table->text('cookie')->nullable();       // terenkripsi
            $table->json('pengaturan')->nullable();   // {data: [...]}
            $table->json('antrean')->nullable();      // [kode data, ...] urut dependensi
            $table->unsignedInteger('posisi')->default(0);
            $table->json('hasil')->nullable();        // {kode: {sukses, gagal}}
            $table->json('galat')->nullable();
            $table->json('catatan')->nullable();
            $table->timestamp('selesai_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tarik_data');
    }
};
