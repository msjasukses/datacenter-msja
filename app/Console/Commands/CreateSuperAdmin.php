<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * Buat / perbarui akun Super Admin tersembunyi.
 *
 * Hak aksesnya setara admin (akses penuh, lihat HasRbac), tetapi akun ini
 * TIDAK tampil di menu Akun Pengguna dan tidak bisa diubah/dihapus dari sana,
 * sehingga hanya bisa dikelola lewat perintah ini.
 *
 * Pemakaian:
 *   php artisan user:superadmin superadmin@contoh.com
 *   php artisan user:superadmin superadmin@contoh.com --name="Super Admin"
 */
class CreateSuperAdmin extends Command
{
    protected $signature = 'user:superadmin {email : Email untuk login}
        {--name=Super Administrator : Nama tampilan}';

    protected $description = 'Buat/perbarui akun Super Admin tersembunyi (tidak tampil di Akun Pengguna)';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        if (Validator::make(['email' => $email], ['email' => 'required|email|max:255'])->fails()) {
            $this->error('Email tidak valid.');
            return self::FAILURE;
        }

        $password = (string) $this->secret('Password (min. 8 karakter)');
        if (mb_strlen($password) < 8 || $password !== (string) $this->secret('Ulangi password')) {
            $this->error('Password kosong/kurang dari 8 karakter atau konfirmasi tidak cocok.');
            return self::FAILURE;
        }

        $role = Role::firstOrCreate(['name' => 'super-admin'],
            ['label' => 'Super Administrator', 'is_system' => true]);

        $user = User::updateOrCreate(['email' => $email], [
            'name'               => (string) $this->option('name'),
            'password'           => Hash::make($password),
            'role'               => 'admin',
            'role_id'            => $role->id,
            'account_status'     => 'active',
            'is_aktif'           => true,
            'failed_login_count' => 0,
            'locked_until'       => null,
        ]);

        $this->info(($user->wasRecentlyCreated ? 'Akun dibuat' : 'Akun diperbarui').": {$email} (tersembunyi dari Akun Pengguna).");

        return self::SUCCESS;
    }
}
