# Menjalankan Laravel bersama agen Python

Panduan ini melengkapi bagian [Menjalankan aplikasi](../README.md#menjalankan-aplikasi) di README. Halaman `/batch` memakai agen tiruan selama `AGENT_DRIVER=fake` (bawaan).

## Langkah menjalankan

Untuk memakai agen sungguhan, jalankan tiga hal: server agen, server Laravel, dan worker queue beserta scheduler.

1. Buat satu token acak (minimal 32 karakter) dan isi **sama persis** di kedua `.env`:

   ```dotenv
   # .env (root, Laravel)
   AGENT_DRIVER=http
   AGENT_URL=http://127.0.0.1:8765
   AGENT_TOKEN=<token>

   # gmail-agent/.env
   AGENT_TOKEN=<token>
   AGENT_PORT=8765
   GMAIL_BACKEND=mock        # gmail = akun Gmail sungguhan
   LLM_BACKEND=mock          # campus = Senopati
   ```

   Atur `AGENT_DRIVER` di `.env`, bukan sebagai variabel terminal: `php artisan serve` tidak
   meneruskan variabel terminal ke servernya, sehingga web dan worker bisa memakai driver yang
   berbeda dan batch gagal dengan "Batch ini tidak lagi tersedia di agen".

2. Satu terminal menjalankan semuanya: server Laravel, worker queue, scheduler, Vite, dan server
   agen (hanya mendengar di `127.0.0.1`):

   ```powershell
   php artisan config:clear
   composer run dev
   ```

   - Server agen ikut dijalankan bila `AGENT_DRIVER=http` dan `gmail-agent/.venv` sudah dibuat.
     Untuk menjalankannya sendiri di terminal lain, set `AGENT_DEV_COMMAND=false`.
   - `vite.config.js` membatasi Vite ke `resources/js/app.js` dan mengabaikan folder besar
     (`gmail-agent`, `nativephp`, `vendor`). Tanpa itu, pemindai dependensi Vite menjelajahi seluruh
     proyek dan halaman bisa tertahan lebih dari semenit.
   - Bila halaman tanpa gaya dan mencari aset di port 5173 padahal Vite tidak berjalan, hapus
     `public/hot` (sisa Vite yang dihentikan paksa), atau jalankan `npm run build`.
   - Tanpa worker queue, batch berhenti di status "Antre".

3. Buka `/batch`. Spanduk "Mode demo" tidak tampil bila driver `http` aktif.

## Model AI untuk proses email

Pengaturannya di `gmail-agent/.env`, terpisah dari model Obrolan di `.env` root. Untuk mencoba
Senopati lebih dulu lalu Ollama lokal bila Senopati tidak tersedia:

```dotenv
LLM_BACKEND=campus
LLM_PROVIDERS=senopati,ollama
LLM_SENOPATI_URL=<alamat gateway>/v1
LLM_SENOPATI_KEY=<kunci>
LLM_SENOPATI_MODEL=<model>
LLM_OLLAMA_MODEL=<model yang sudah di-pull>
```

- `LLM_SENOPATI_*` boleh dikosongkan bila `LLM_BASE_URL`, `LLM_API_KEY`, dan `LLM_MODEL` sudah
  terisi. `LLM_API_STYLE` dan `LLM_TOOL_MODE` tetap wajib.
- Ollama tidak memakai kunci. Bawaan: `http://127.0.0.1:11434/v1`, batas tunggu 300 detik.
- Senopati yang tidak menjawab ditinggalkan setelah satu kali batas tunggu (`LLM_TIMEOUT_S`,
  bawaan 120 detik); sisa batch langsung memakai Ollama.
- Halaman batch menampilkan model yang dipakai dan memberi peringatan bila cadangan dipakai.
  Model kecil lebih sering salah, jadi periksa usulannya.
- Restart server agen setelah mengubah `.env`.

Agen yang di-restart menandai batch yang belum selesai sebagai gagal (kontrak bagian 6e); mulai
batch baru setelahnya.

## Proses email dari Obrolan

Di halaman Obrolan, tulis permintaan seperti "proses 5 email terbaru". Model memanggil tool
`start_email_batch`, lalu kartu review yang sama dengan halaman Proses email tampil di bawah
balasan.

- Satu-satunya tool model Obrolan adalah memulai batch (1 sampai 10 email, bawaan 5).
  Menyetujui, menjalankan, dan membatalkan hanya lewat tombol di kartu.
- Model tidak menerima subjek, isi, maupun hasil batch. Balasan "proses sudah dimulai" disusun
  aplikasi, bukan model. Setiap panggilan tool dicatat di `tool_execution_logs`, tanpa isi email.
- Aturan halaman Proses email tetap berlaku: satu batch aktif per pengguna dan batas laju yang
  sama.
- Di review, item dengan keyakinan rendah, tanpa nilai, atau sedang tampil paling atas dan
  ditandai "Perlu dicek". Keyakinan tetap hanya sorotan, bukan gerbang keamanan.
- Butuh model yang mendukung tool calling, misalnya `qwen3:14b` di Senopati. Pada pengujian tim,
  `qwen2.5:1.5b` di Ollama tidak memanggil tool; pakai halaman Proses email bila memakai model itu.
- `/api/chat-ai` tidak mendapat tool.
