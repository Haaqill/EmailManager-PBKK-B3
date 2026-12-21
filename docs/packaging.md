# Panduan packaging desktop (NativePHP)

Dokumen ini menjelaskan cara menghasilkan installer desktop AGIM, pemeriksaan sebelum rilis, dan
pemecahan masalah. Hasil percobaan awal ada di [`native-build.md`](./native-build.md).

## 1. Prasyarat

| Kebutuhan | Keterangan |
|---|---|
| Sistem operasi | Windows 10/11 untuk installer `.exe`. Installer hanya dapat dibuat di OS targetnya. |
| PHP | 8.3 atau lebih baru, dengan `pdo_sqlite`, `mbstring`, `openssl`, `fileinfo`, `curl`, `zip` |
| Composer, Node.js, npm | Composer 2; Node.js versi LTS |
| Python (installer lengkap) | 3.13 (versi tim) atau 3.12, dengan `py` launcher |
| `gmail-agent/credentials.json` (installer lengkap) | OAuth client bertipe **Desktop app**; akun penguji didaftarkan sebagai *Test user* |
| Ruang disk | Sekitar 2 GB (dependensi, Electron, dan hasil build) |

## 2. Persiapan

Dari root repo:

```powershell
git pull
composer install
Copy-Item .env.example .env      # lewati bila .env sudah ada
php artisan key:generate
npm install
```

Atur `.env` sesuai jenis installer:

| Jenis | `AGENT_DRIVER` | `AGENT_URL` | `AGENT_TOKEN` |
|---|---|---|---|
| Lengkap (dengan agen Gmail) | `http` | kosong | kosong (dibuat otomatis oleh aplikasi) |
| Demo | `fake` | kosong | kosong |

`AGENT_URL` harus kosong; bila terisi, aplikasi tidak menyalakan agen yang dibundel.

### 2a. Bangun agen Python (hanya installer lengkap)

Taruh `credentials.json` (OAuth **Desktop app**) di `gmail-agent/`, lalu:

```powershell
cd gmail-agent
py -3.13 -m venv .venv
.venv\Scripts\Activate.ps1
pip install -r requirements.txt
pytest
.\build_agent.ps1
deactivate
cd ..
```

Hasil: `agent-dist/agim-agent/agim-agent.exe` beserta `credentials.json` di sampingnya. Folder
`agent-dist` diabaikan Git dan ikut terbundel saat `native:build`.

### 2b. Siapkan NativePHP dan frontend

```powershell
php artisan native:install --no-interaction
npm run build
```

## 3. Uji di mode pengembangan

```powershell
php artisan native:run
```

Jendela aplikasi harus terbuka. Daftar akun baru, lalu periksa `/chat`, `/batch`, `/riwayat`, dan
`/pengaturan`. Hentikan dengan menutup jendela.

## 4. Membuat installer

```powershell
php artisan native:build win x64
```

Hasil: `nativephp/electron/dist/AGIM-<versi>-setup.exe` (nama mengikuti nama aplikasi; periksa
dengan `dir nativephp\electron\dist\*.exe`). Folder
`dist` diabaikan Git; installer tidak di-commit, tetapi dilampirkan pada GitHub Release
(bagian 7).

Versi aplikasi diatur lewat `NATIVEPHP_APP_VERSION` di `.env` (bawaan `1.0.0`).

## 5. Daftar pemeriksaan sebelum rilis

| No | Pemeriksaan | Hasil yang diharapkan |
|---|---|---|
| 1 | `php artisan test` | Seluruh tes lolos (syarat tugas: minimal 5 tes) |
| 2 | Pasang installer di komputer yang **tidak memiliki PHP** | Terpasang dan terbuka tanpa instalasi lain |
| 3 | Registrasi, login, buka `/chat`, `/batch`, `/riwayat` | Halaman terbuka tanpa galat; spanduk "Mode demo" tidak tampil pada installer lengkap |
| 4 | Alur `/batch` hingga laporan | Pindai, review, setujui, jalankan, selesai; antarmuka tetap responsif |
| 5 | Tutup lalu buka aplikasi | Akun dan data tetap ada |
| 6 | Periksa isi bundel: ada `agent-dist/` (installer lengkap), tidak ada `gmail-agent/`, `.env` dev, atau kunci LLM | Sesuai `cleanup_exclude_files` dan `cleanup_env_keys` di `config/nativephp.php` |
| 7 | Unggah installer ke GitHub Release atau ZIP untuk LMS | Berkas dapat diunduh dan tidak rusak |

Pemeriksaan 2 belum pernah dilakukan (lihat `native-build.md`) dan wajib dilakukan sebelum
pengumpulan.

## 6. Pemecahan masalah

| Gejala | Penyebab | Penyelesaian |
|---|---|---|
| `does not provide an export named 'BrowserWindow'` | Terminal VS Code mewarisi `ELECTRON_RUN_AS_NODE` | `Remove-Item Env:ELECTRON_RUN_AS_NODE`, atau jalankan dari terminal di luar VS Code |
| `Electron uninstall` saat `native:run` | Binary Electron tidak terunduh saat `native:install` | Jalankan `node install.js` di `vendor/nativephp/desktop/resources/electron/node_modules/electron` |
| Build gagal karena `.env` atau kunci | `APP_KEY` kosong | `php artisan key:generate`, lalu ulangi build |
| Windows SmartScreen memperingatkan | Installer belum ditandatangani | Pilih **More info**, lalu **Run anyway** (diterima untuk demo) |
| Obrolan tidak menjawab di aplikasi hasil build | Kunci Senopati sengaja tidak ikut bundel | Isi kunci lewat `/pengaturan`, atau jalankan Ollama lokal |
| Halaman tanpa gaya | `npm run build` belum dijalankan | Jalankan `npm run build`, lalu bangun ulang |

## 7. Alur Git dan rilis (GitHub Desktop)

1. **Current Branch** → **New Branch**, nama `feat/packaging`, berdasarkan `main`.
2. Salin perubahan dokumentasi dan konfigurasi, lalu periksa tab **Changes**. Pastikan tidak ada
   `.env`, `nativephp/electron/dist`, `body.json`, atau berkas kunci.
3. Isi **Summary** (contoh: `docs: panduan packaging dan konfigurasi jendela desktop`), lalu
   **Commit to feat/packaging**.
4. **Push origin**, lalu **Create Pull Request**; minta anggota lain meninjau, lalu merge ke `main`.
5. Setelah merge: **Fetch origin**, pindah ke `main`, bangun installer (bagian 4).
6. Di GitHub: **Releases** → **Draft a new release**, tag `v1.0.0`, lampirkan berkas `.exe`
   (namanya `AGIM-<versi>-setup.exe`, mis. `AGIM-1.0.0-setup.exe`; tautan di README mengarah ke halaman Releases), lalu
   **Publish release** (bukan draft dan bukan pre-release, supaya `/releases/latest/` menemukannya). Tautan rilis dikumpulkan di LMS bersama tautan repositori.

## 8. Risiko yang diketahui

- **Keamanan:** server PHP aplikasi (`127.0.0.1:8100`) dapat diakses dari browser di komputer yang
  sama; akses tetap membutuhkan login.
- **`APP_KEY` ikut terbundel** dari `.env` saat build. Gunakan `.env` khusus build dengan kunci
  baru, bukan kunci pengembangan.
- **Agen Python ikut installer lengkap** (`AGENT_DRIVER=http`), tetapi installer demo
  (`AGENT_DRIVER=fake`) memakai agen tiruan. `credentials.json` ikut terbundel di samping
  `agim-agent.exe`; gunakan OAuth khusus distribusi.
- **Login Gmail dibatasi *Test user*** selama aplikasi OAuth berstatus Testing (maksimal 100).
- **Kunci LLM tidak ikut bundel.** Isi lewat `/pengaturan` atau jalankan Ollama lokal.
- Installer belum ditandatangani (code signing).
