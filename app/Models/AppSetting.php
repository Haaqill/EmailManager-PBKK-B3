<?php

namespace App\Models;

use App\Casts\InstallEncrypted;
use Illuminate\Database\Eloquent\Model;

/**
 * Satu pengaturan per instalasi. Nilai selalu terenkripsi di database dengan kunci instalasi
 * (bukan APP_KEY, yang sama di semua installer) dan tidak boleh ditulis ke log atau ditampilkan
 * utuh di UI.
 */
class AppSetting extends Model
{
    protected $fillable = ['key', 'value'];

    protected $hidden = ['value'];

    protected function casts(): array
    {
        return ['value' => InstallEncrypted::class];
    }
}
