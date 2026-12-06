<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Kunci Senopati disimpan, diganti, atau dihapus lewat Pengaturan.
 *
 * Tidak membawa kuncinya: pendengar membaca nilai terbaru dari LlmSettings::senopatiKey().
 * Dipakai packaging untuk meneruskan kunci ke agen Python dan menyalakan ulang agen.
 */
class LlmKeyChanged
{
    use Dispatchable;
}
