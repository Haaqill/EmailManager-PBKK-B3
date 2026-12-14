# Panduan packaging desktop (NativePHP)

Dokumen ini menjelaskan cara menghasilkan installer desktop AGIM, pemeriksaan sebelum rilis, dan
pemecahan masalah. Hasil percobaan awal ada di [`native-build.md`](./native-build.md).

## 1. Prasyarat

| Kebutuhan | Keterangan |
|---|---|
| Sistem operasi | Windows 10/11 untuk installer `.exe`. Installer hanya dapat dibuat di OS targetnya. |
| PHP | 8.3 atau lebih baru, dengan `pdo_sqlite`, `mbstring`, `openssl`, `fileinfo`, `curl`, `zip` |
| Composer, Node.js, npm | Composer 2; Node.js versi LTS |
| Ruang disk | Sekitar 2 GB (dependensi, Electron, dan hasil build) |

## 2. Persiapan

Dari root repo:

```powershell
git pull
composer install
npm install
php artisan native:install --no-interaction
npm run build
```

Pastikan `.env` ada (salin dari `.env.example`, lalu `php artisan key:generate`).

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

Hasil: `nativephp/electron/dist/AGIM-<versi>-setup.exe` (nama mengikuti nama aplikasi). Folder
`dist` diabaikan Git; installer tidak di-commit, tetapi dilampirkan pada GitHub Release
(bagian 7).

Versi aplikasi diatur lewat `NATIVEPHP_APP_VERSION` di `.env` (bawaan `1.0.0`).

## 5. Daftar pemeriksaan sebelum rilis

| No | Pemeriksaan | Hasil yang diharapkan |
|---|---|---|
| 1 | `php artisan test` | Seluruh tes lolos (syarat tugas: minimal 5 tes) |
| 2 | Pasang installer di komputer yang **tidak memiliki PHP** | Terpasang dan terbuka tanpa instalasi lain |
| 3 | Registrasi, login, buka `/chat`, `/batch`, `/riwayat` | Halaman terbuka tanpa galat |
| 4 | Alur `/batch` hingga laporan | Pindai, review, setujui, jalankan, selesai; antarmuka tetap responsif |
| 5 | Tutup lalu buka aplikasi | Akun dan data tetap ada |
| 6 | Periksa isi bundel: tidak ada `gmail-agent/`, `.env` dev, atau kunci LLM | Sesuai `cleanup_exclude_files` dan `cleanup_env_keys` di `config/nativephp.php` |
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
6. Di GitHub: **Releases** → **Draft a new release**, tag `v1.0.0`, lampirkan berkas `.exe`, lalu
   **Publish release**. Tautan rilis dikumpulkan di LMS bersama tautan repositori.

## 8. Risiko yang diketahui

- **Keamanan:** server PHP aplikasi (`127.0.0.1:8100`) dapat diakses dari browser di komputer yang
  sama; akses tetap membutuhkan login.
- **`APP_KEY` ikut terbundel** dari `.env` saat build. Gunakan `.env` khusus build dengan kunci
  baru, bukan kunci pengembangan.
- **Agen Python tidak ikut installer.** Aplikasi memakai `AGENT_DRIVER=fake` (mode demo) kecuali
  agen dijalankan terpisah.
- Installer belum ditandatangani (code signing).
