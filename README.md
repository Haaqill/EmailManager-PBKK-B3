# AGIM: Agentic Gmail Inbox Manager

AGIM adalah aplikasi desktop untuk merapikan inbox Gmail dengan bantuan agen AI. Agen membaca
sejumlah thread, mengklasifikasikan kategori dan prioritas, mengusulkan aksi (label, arsip,
Sampah, draf balasan), lalu **menunggu persetujuan pengguna** sebelum menjalankan apa pun.
Aplikasi tidak pernah mengirim atau menghapus permanen email.

Proyek kelompok mata kuliah Pemrograman Berbasis Kerangka Kerja (PBKK), Departemen Teknik
Informatika, Institut Teknologi Sepuluh Nopember.

## Unduh AGIM untuk Windows (64-bit)

**[Unduh AGIM dari halaman Releases](https://github.com/Haaqill/EmailManager-PBKK-B3/releases)**

Di halaman itu, buka rilis terbaru, lalu pada bagian **Assets** unduh `AGIM-<versi>-setup.exe`. Setelah selesai,
klik dua kali untuk memulai instalasi, lalu buka AGIM.

- **SmartScreen:** installer belum ditandatangani, jadi Windows mungkin menampilkan
  "Windows protected your PC". Klik **More info**, lalu **Run anyway**.
- **Login Gmail:** aplikasi belum terverifikasi Google, jadi jumlah akun yang bisa terhubung
  dibatasi. Akun harus didaftarkan sebagai penguji, atau muncul layar "Google hasn't verified
  this app" (klik **Advanced**, lalu **Go to AGIM**).
- **Kunci Senopati:** isi di **Pengaturan**. Senopati hanya bisa diakses dari jaringan atau VPN
  kampus; di luar itu AGIM memakai Ollama lokal bila terpasang.

Jika muncul **Mode demo**, aplikasi memakai data contoh. Menjalankan Ollama saja
tidak menghubungkan AGIM ke Gmail. Untuk menjalankan agen secara terpisah, ikuti
[panduan menjalankan AGIM dengan agen](./docs/menjalankan-dengan-agen.md).

## Fitur utama

- **Persetujuan manusia:** item yang tidak diputuskan tidak dijalankan (default-deny); aksi Sampah
  dikonfirmasi per item.
- **Perlindungan data pribadi:** isi email diredaksi menjadi placeholder sebelum dikirim ke LLM,
  dan isi email diperlakukan sebagai data, bukan perintah.
- **Pemrosesan asinkron:** pemindaian dan sinkronisasi batch berjalan di queue sehingga antarmuka
  tetap responsif.
- **Obrolan dengan LLM:** jawaban bertahap di antrean, riwayat sesi, dan cadangan provider (Senopati, lalu Ollama).
- **Aplikasi desktop:** dikemas dengan NativePHP, tanpa instalasi PHP atau server oleh pengguna.

## Arsitektur

```
Laravel (root repo)                                  Agen Python (gmail-agent/)
├─ Autentikasi (Breeze), UI Livewire                 ├─ Redaksi PII
├─ Obrolan ─► LLM (Senopati, cadangan Ollama)        ├─ Klien Gmail (mock / OAuth)
├─ API /api/chat-ai (Sanctum, SSE)                   ├─ Workflow LangGraph
├─ /batch ─► AgentClient ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ► │  scan → classify → draft → review → execute
│            (driver fake atau http)                └─ Evaluasi klasifikasi (eval/)
├─ Queue worker + scheduler
└─ SQLite (pengguna, obrolan, batch, log tool)
```

Secara bawaan, `AGENT_DRIVER=fake` menjalankan simulasi batch. Dengan `AGENT_DRIVER=http`,
Laravel menghubungi agen FastAPI melalui `AGENT_URL` atau memakai agen bawaan aplikasi desktop
jika URL kosong dan berkas agen tersedia.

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

Installer Windows dibuat dengan NativePHP dan hanya dapat dibuat di Windows. Ada dua jenis:

- **Installer lengkap** (dengan agen Gmail): `AGENT_DRIVER=http`, `AGENT_URL` dan `AGENT_TOKEN`
  dikosongkan. Token dibuat otomatis oleh aplikasi saat pertama dijalankan.
- **Installer demo**: `AGENT_DRIVER=fake`; lewati langkah 3 dan 4 di bawah.

Prasyarat tambahan untuk installer lengkap: Python (3.13 dipakai tim; 3.12 sudah dicoba dan
dependensinya terpasang) dan `credentials.json` OAuth bertipe **Desktop app** di `gmail-agent/`
(lihat [`gmail-agent/README.md`](./gmail-agent/README.md)). Gunakan konfigurasi OAuth khusus
distribusi dan daftarkan akun penguji sebagai *Test user*.

```powershell
# 1. Dependensi dan .env (isi AGENT_DRIVER=http, AGENT_URL= dan AGENT_TOKEN= kosong)
composer install
Copy-Item .env.example .env
php artisan key:generate
npm install

# 2. Taruh credentials.json di gmail-agent/ (installer lengkap)

# 3. Bangun agen Python (installer lengkap)
cd gmail-agent
py -3.13 -m venv .venv
.venv\Scripts\Activate.ps1
pip install -r requirements.txt
pytest
.\build_agent.ps1          # hasil: ..\agent-dist\agim-agent\agim-agent.exe
deactivate
cd ..

# 4. Bangun installer
php artisan native:install --no-interaction
npm run build
php artisan native:build win x64        # hasil: nativephp/electron/dist/AGIM-1.0.0-setup.exe
```

Nama berkas hasil build harus `AGIM-<versi>-setup.exe` (huruf besar-kecil diperhatikan) saat
dilampirkan ke GitHub Release. Bila versi berubah, tidak ada tautan yang perlu diubah karena README mengarah ke halaman Releases.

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
| Ja'far Balyan Al Karim | 5025241040 | Mengintegrasikan agen Gmail ke aplikasi desktop, mengatur batas waktu tiap penyedia AI, menulis panduan packaging Windows, menyesuaikan konfigurasi jendela NativePHP, serta merapikan README dan dokumentasi API, skema data, dan cara menjalankan agen. |
| Hanif Aqil Janardana | 5025241111 | Membangun server FastAPI, BatchManager, endpoint batch, registri SQLite, dan login Gmail non-blocking beserta tesnya. Menyiapkan kerangka awal Laravel Breeze. |
| Dafa Kumara Sahasika | 5025241112 | Menghubungkan autentikasi Gmail ke Laravel, membuat HttpAgentClient dan FakeAgentClient, serta memindahkan sinkronisasi dan eksekusi batch ke queue. Menambahkan validasi versi rencana, penanganan retry, dan tes HTTP serta queue. |
| Royan Habibi Alfatih | 5025241115 | Membangun UI Livewire untuk chat, batch, review, dan Pengaturan. Mengerjakan workflow LangGraph, redaksi PII, dan evaluasi klasifikasi. Menambahkan kontrol aksi per email, pencabutan koneksi Gmail, pengaturan Senopati dan Ollama, serta uji awal build NativePHP. |
