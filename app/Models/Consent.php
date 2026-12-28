<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Riwayat izin DPA dari versi lama. Tidak lagi menentukan akses; hanya ikut dihapus bersama akun mahasiswanya. */
class Consent extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['granted' => 'boolean', 'changed_at' => 'datetime'];
    }
}
