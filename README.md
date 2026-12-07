# Pelatihan SPMI untuk Sekolah Pengimbasan (Express + PostgreSQL, siap Vercel)

Backend Node.js/Express dengan database **PostgreSQL** (disarankan **Neon**). Data peserta tersimpan di server
dan bisa dilanjutkan dari perangkat mana pun. Berjalan di Vercel (serverless) maupun di server biasa.

## Deploy ke Vercel

1. **Push ke GitHub** (`.env` sudah di `.gitignore`):
   ```bash
   git init && git add . && git commit -m "SPMI app"
   git remote add origin <url-repo> && git push -u origin main
   ```
2. **Import proyek**: [vercel.com/new](https://vercel.com/new) → pilih repo → *Import*. Express terdeteksi otomatis
   (lewat `index.js` di root); tidak perlu build command.
3. **Pasang database**: di proyek Vercel buka **Storage → Marketplace → Neon → Connect**. Variabel `DATABASE_URL`
   (atau `POSTGRES_URL`) ditambahkan otomatis. Tabel dibuat sendiri oleh aplikasi saat request pertama.
4. **Environment Variables** (*Settings → Environment Variables*):
   | Nama | Isi |
   |---|---|
   | `ADMIN_EMAIL` | email akun fasilitator |
   | `ADMIN_PASSWORD` | kata sandi admin, minimal 8 karakter |
   | `CRON_SECRET` | string acak: `node -e "console.log(require('crypto').randomBytes(24).toString('hex'))"` |
5. **Deploy** (otomatis setelah langkah 2, atau `vercel --prod`). Setelah menambah env var, lakukan *Redeploy*.
6. **Uji**: buka `https://<proyek>.vercel.app/` (daftar, isi LK, muat ulang) lalu `/admin.html` (login admin).

Tips: pilih region Neon dan region Function Vercel yang berdekatan (mis. Singapura) agar query cepat.
Gunakan connection string **pooled** dari Neon.

## Menjalankan lokal

```bash
npm install
cp .env.example .env        # isi DATABASE_URL, ADMIN_EMAIL, ADMIN_PASSWORD
npm start                   # http://localhost:3000
```
Butuh Node.js 20+ dan sebuah PostgreSQL (lokal atau cabang/dev database Neon).

Tes otomatis (10 tes) memakai database **khusus tes** dan *mengosongkan skemanya*:
```bash
TEST_DATABASE_URL=postgresql://user:pass@localhost:5432/spmi_test npm test
```
Nama database wajib mengandung "test" (pengaman).

## Struktur

```
index.js               entrypoint (Vercel & npm start)
vercel.json            jadwal cron pembersihan sesi
db/schema.sql          skema PostgreSQL (idempoten, dijalankan otomatis)
server/app.js          Express: keamanan, rate limit, seed admin, route cron
server/db.js           pool pg, helper query/tx, ensureSchema
server/auth.js         sesi token + middleware
server/schema.js       struktur LK, kunci kuis, jumlah sesi
server/rekap.js        pembuat teks rekap
server/routes/         auth.js · progress.js · admin.js
public/index.html      aplikasi peserta     public/admin.html   dasbor fasilitator
test/smoke.test.js     tes API
```

## Tabel
`users` · `sessions` (hash token SHA-256, 30 hari) · `agenda_progress` · `tim_tpms` · `lk_answers` · `quiz_attempts`
(skor dihitung server). Detail kolom ada di `db/schema.sql`.

## API
Semua endpoint selain `register`/`login` memakai `Authorization: Bearer <token>`.

| Endpoint | Fungsi |
|---|---|
| `POST /api/auth/register` · `login` · `logout` · `GET /api/auth/me` | akun & sesi |
| `GET /api/progress` | seluruh data peserta |
| `PUT /api/progress/agenda/:sesi` · `PUT /api/progress/tim` · `PUT /api/progress/lk` | simpan agenda, TPMS, LK (batch) |
| `POST /api/quiz` · `GET /api/rekap` · `DELETE /api/progress` | kuis, rekap teks, hapus isian |
| `GET /api/admin/peserta[/:id]` · `DELETE /api/admin/peserta/:id` | admin |
| `GET /api/admin/export/peserta.csv` · `lk.csv` | ekspor CSV |
| `GET /api/cron/purge-sessions` | dipanggil Vercel Cron (butuh `CRON_SECRET`) |

## Catatan
- **Rate limit** disimpan di memori per instance, jadi di serverless hanya pengaman dasar. Untuk perlindungan
  yang lebih kuat aktifkan aturan rate limit di Vercel Firewall pada path `/api/auth/*`.
- Cron harian berjalan hanya di deployment *production*.
- Jika materi (LK, kuis) di `public/index.html` diubah, sesuaikan juga `server/schema.js`.
- Belum ada "lupa kata sandi". Admin dapat menghapus akun peserta lalu peserta mendaftar ulang.
- Selalu gunakan HTTPS (otomatis di Vercel).
