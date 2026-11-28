<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

/**
 * Halaman Pengaturan: koneksi Gmail (GmailConnection) dan status model AI (LlmStatus).
 */
class SettingsController extends Controller
{
    public function index(): View
    {
        return view('settings.index');
    }
}
