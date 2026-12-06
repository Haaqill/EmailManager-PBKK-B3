<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu pengaturan per instalasi. Nilai selalu terenkripsi di database (cast encrypted,
 * memakai APP_KEY) dan tidak boleh ditulis ke log atau ditampilkan utuh di UI.
 */
class AppSetting extends Model
{
    protected $fillable = ['key', 'value'];

    protected $hidden = ['value'];

    protected function casts(): array
    {
        return ['value' => 'encrypted'];
    }
}
