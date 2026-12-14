# AGIM: Agentic Gmail Inbox Manager

AGIM adalah aplikasi desktop untuk merapikan inbox Gmail dengan bantuan agen AI. Agen membaca
sejumlah thread, mengklasifikasikan kategori dan prioritas, mengusulkan aksi (label, arsip,
Sampah, draf balasan), lalu **menunggu persetujuan pengguna** sebelum menjalankan apa pun.
Aplikasi tidak pernah mengirim atau menghapus permanen email.

Proyek kelompok mata kuliah Pemrograman Berbasis Kerangka Kerja (PBKK), Departemen Teknik
Informatika, Institut Teknologi Sepuluh Nopember.

## Fitur utama

- **Persetujuan manusia:** item yang tidak diputuskan tidak dijalankan (default-deny); aksi Sampah
  dikonfirmasi per item.
- **Perlindungan data pribadi:** isi email diredaksi menjadi placeholder sebelum dikirim ke LLM,
  dan isi email diperlakukan sebagai data, bukan perintah.
- **Pemrosesan asinkron:** pemindaian dan sinkronisasi batch berjalan di queue sehingga antarmuka
  tetap responsif.
- **Obrolan dengan LLM:** streaming, riwayat sesi, dan cadangan provider (Senopati, lalu Ollama).
- **Aplikasi desktop:** dikemas dengan NativePHP, tanpa instalasi PHP atau server oleh pengguna.

## Arsitektur

```
Laravel (root repo)                                  Agen Python (gmail-agent/)
├─ Autentikasi (Breeze), UI Livewire                 ├─ Redaksi PII
├─ Obrolan ─► LLM (Senopati, cadangan Ollama)        ├─ Klien Gmail (mock / OAuth)
├─ API /api/chat-ai (Sanctum, SSE)                   ├─ Workflow LangGraph
├─ /batch ─► AgentClient ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ► │  scan → classify → draft → review → execute
│            (driver fake; driver http belum ada)    └─ Evaluasi klasifikasi (eval/)
├─ Queue worker + scheduler
└─ SQLite (pengguna, obrolan, batch, log tool)
```

Garis putus-putus menandakan koneksi yang belum tersedia saat runtime: halaman `/batch` saat ini
memakai agen tiruan. Status lengkap per komponen ada di [`docs/status-proyek.md`](./docs/status-proyek.md).

| Lapisan | Teknologi |
|---|---|
| Web | Laravel 13, Livewire 4, Tailwind 3, Breeze, Sanctum, SQLite |
| Desktop | NativePHP (`nativephp/desktop`) |
| Agen | Python 3.13, LangGraph, Pydantic, klien OpenAI-compatible, Google API client |
| LLM | Senopati (`qwen3:14b`) dengan cadangan Ollama lokal (`qwen3:4b`) |

## Menjalankan aplikasi

Prasyarat: PHP 8.3 atau lebih baru (ekstensi `pdo_sqlite` aktif), Composer 2, dan Node.js/npm.
Semua perintah dijalankan dari root repo (contoh untuk Windows PowerShell).

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
New-Item -ItemType File -Path database\database.sqlite -Force
php artisan migrate --seed
npm install
npm run build
php artisan serve
```

Akun demo (hanya lokal): `demo@inbox-manager.test` / `password`.

Catatan:

- Jangan menjalankan `migrate:fresh` pada basis data pengembangan yang sudah berisi riwayat, karena
  perintah itu menghapus seluruh data. Setelah menarik perubahan baru, cukup `php artisan migrate`.
- Fitur queue membutuhkan worker. Pada pengembangan, `composer run dev` menjalankan server, worker,
  scheduler, dan Vite sekaligus.
- Untuk memakai agen Python sungguhan, lihat
  [`docs/menjalankan-dengan-agen.md`](./docs/menjalankan-dengan-agen.md).

## Pengujian

```powershell
php artisan test                          # tes Laravel (PHPUnit)
vendor\bin\pint --preset psr12 --test     # gaya kode PHP
```

Agen Python memiliki suite terpisah (`pytest`, dijalankan dari `gmail-agent/`). Seluruh tes berjalan
tanpa jaringan karena LLM dan Gmail di-mock.

## Packaging desktop

```powershell
npm run build
php artisan native:build win x64        # hasil: nativephp/electron/dist/
```

Panduan lengkap, daftar pemeriksaan sebelum rilis, dan pemecahan masalah ada di
[`docs/packaging.md`](./docs/packaging.md).

## Struktur repositori

```
app/, routes/, database/,
resources/, tests/, config/    Aplikasi Laravel (namespace App\)
gmail-agent/                   Agen Python (lihat gmail-agent/README.md)
contracts/                     JSON Schema kontrak Laravel dan agen
docs/                          Dokumentasi teknis
```

## Dokumentasi

| Dokumen | Isi |
|---|---|
| [`docs/status-proyek.md`](./docs/status-proyek.md) | Ringkasan proyek, status komponen, utang teknis, langkah berikutnya |
| [`docs/packaging.md`](./docs/packaging.md) | Panduan membangun dan menguji installer desktop |
| [`docs/native-build.md`](./docs/native-build.md) | Hasil percobaan build NativePHP |
| [`docs/menjalankan-dengan-agen.md`](./docs/menjalankan-dengan-agen.md) | Menjalankan Laravel bersama agen Python dan konfigurasi model AI |
| [`docs/api-chat.md`](./docs/api-chat.md) | API chat LLM (Tugas P11): endpoint, kode error, pengujian manual |
| [`docs/skema-data.md`](./docs/skema-data.md) | Skema basis data, relasi, dan pemetaan keluaran agen (Tugas P9) |
| [`docs/contract-laravel-python.md`](./docs/contract-laravel-python.md) | Kontrak data dan perintah Laravel dan agen |
| [`docs/demo-skenario.md`](./docs/demo-skenario.md) | Langkah demo halaman `/batch` |
| [`docs/evaluasi-confidence.md`](./docs/evaluasi-confidence.md) | Metode dan hasil evaluasi klasifikasi |

## Anggota kelompok

| Nama | NRP | Peran dan kontribusi |
|---|---|---|
| Ja'far Balyan Al Karim | 5025241040 | _(isi)_ |
| Hanif Aqil Janardana | 5025241111 | _(isi)_ |
| Dafa Kumara Sahasika | 5025241112 | _(isi)_ |
| Royan Habibi Alfatih | 5025241115 | _(isi)_ |
