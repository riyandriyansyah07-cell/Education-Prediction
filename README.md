# Cegah Sebelum Terlambat

Sistem peringatan dini akademik berbasis AI untuk mahasiswa **FTII UHAMKA** (`https://peringatandini.online`). Capstone Project Kelompok 11.

Stack: **Laravel 13**, **PHP 8.4+**, **Tailwind CSS 4 (Vite)**, **MySQL / PostgreSQL** (SQLite untuk pengujian), serta layanan model Python (**FastAPI, scikit-learn, XGBoost, SHAP**) di folder `ml-service`.

## Fitur Utama

- **4 Peran Terisolasi (`EnsureRole`)**:
  - **Mahasiswa**: impor KHS (PDF resmi UHAMKA, XLSX, CSV), pemantauan skor risiko 0–10, kalkulator **Target UAS** tertinggi yang bisa diraih, riwayat semester + grafik IPS, pelacak **20 SKS MK Pengayaan** (termasuk deteksi otomatis singkatan nama KHS), **4 Syarat Wajib SKPI** beserta unggah bukti sertifikat privat (maks. 2 MB), catatan bimbingan DPA, serta pengingat risiko.
  - **Chatbot (Mahasiswa dan DPA)**: tombol **Tanya AI**. Mahasiswa bertanya tentang data akademiknya sendiri; DPA bertanya tentang mahasiswa bimbingannya (prioritas, risiko naik, kehadiran, SKPI, atau satu mahasiswa lewat nama, NIM, maupun halaman yang dibuka). Jawaban disusun Gemini/DeepSeek dengan cadangan berbasis aturan (`ChatRuleAnswer`, `DpaRuleAnswer`) saat AI tidak tersedia. NIM, nama, dan nama mata kuliah terdaftar disamarkan (`ChatMasker`) sebelum dikirim. Isi catatan bimbingan dan chat mahasiswa tidak pernah dibaca chatbot DPA. AI eksternal hanya dipakai bila mahasiswa mengizinkannya; untuk DPA, bila semua mahasiswa yang dibaca mengizinkannya. Riwayat hanya bisa dibuka dan dihapus pemiliknya; batas 12 pertanyaan per menit dan 150 per hari.
  - **DPA (Dosen Pembimbing Akademik)**: otomatis melihat mahasiswa yang ditetapkan sebagai bimbingannya (mahasiswa DPA lain: 403), detail faktor risiko & target UAS, pencatatan + riwayat bimbingan, serta verifikasi bukti SKPI.
  - **Admin Sekretariat**: dasbor ringkasan fakultas (filter Prodi, Angkatan, DPA, Risiko + ekspor CSV), kelola akun & peran, antrean **Tiket Pengajuan Akun (E-Ticket)** dengan tautan atur sandi 24 jam, **Verifikasi SKPI**, unggah data historis anonim, pelatihan/aktivasi model ML, serta audit **Catatan akses**.
  - **Validator AI**: audit kesesuaian penjelasan AI Gemini terhadap perhitungan matematis + panduan koreksi dan ekspor laporan akurasi CSV.
  - **Panduan singkat**: 3–4 langkah per peran di halaman pertama, bisa ditutup dan dibuka lagi dari bagian bawah halaman.
- **Bobot Resmi FTII UHAMKA**:
  - **Komponen Mata Kuliah (KHS)**: UAS **40%** · UTS **30%** · Tugas **20%** · Keaktifan/Kehadiran **10%** (ambang huruf: A ≥ 80, B ≥ 68, C ≥ 56, D ≥ 45; hadir < 75% pada kelas reguler memicu peringatan minimal 3,0).
  - **Skor Risiko Mahasiswa (0–10)**: **75%** Nilai & Absensi Semester Berjalan + **25%** Riwayat Semester Lalu (50:50 di awal semester), ditambah indikator aditif TA Sem 7+ (`+0–1,0`) serta Progres 20 SKS Pengayaan & 4 Syarat SKPI Sem 5+ (`+0–2,0`).
- **Notifikasi Luar Website**:
  - **Pop-up Browser / OS** (Desktop & Android via Service Worker `/sw.js` dan polling `/notifikasi/cek`) untuk antrean E-Ticket, bukti SKPI, dan pengingat risiko.
  - **Email Instan ke Admin** (`AdminNewTicketMail`) setiap kali E-Ticket baru masuk, tetap diterima meski browser ditutup.

## Menjalankan Lokal

```bash
composer install
cp .env.example .env
php artisan key:generate
```

Isi koneksi database dan `PSEUDONYM_SALT` (string acak 32+ karakter) di `.env` **sebelum** migrasi. Jangan mengubah `PSEUDONYM_SALT` setelah data nyata masuk karena mengubahnya memutus kecocokan `student_ref` (HMAC-SHA256 dari NIM).

```bash
php artisan migrate --seed
npm install
npm run build        # atau npm run dev saat mengembangkan
php artisan serve
```

## Peta Modul Utama

| Proses / Modul | Halaman | Kode Utama |
|---|---|---|
| Autentikasi, E-Ticket & Hak Akses | Masuk, Ajukan E-Ticket, Akun dan peran | `AuthController`, `AccountTicketController`, `EnsureRole`, `Admin\AccountController` |
| Impor & Validasi KHS | Impor data | `ImportService`, `SheetValidator`, `SheetReader` |
| Skor Risiko, Target UAS & AI | Ringkasan risiko, Metodologi | `RiskService`, `RiskModel`, `LlmAdvisor`, `ml-service/risk_ml.py` |
| Chatbot Mahasiswa & DPA | Tombol Tanya AI | `ChatController`, `AcademicChatbot`, `DpaChatbot`, `ChatMasker`, `LlmAdvisor::chat` |
| 20 SKS Pengayaan & 4 Syarat SKPI | Pengayaan & SKPI, Verifikasi SKPI | `EnrichmentCatalog`, `Student\EnrichmentController`, `SkpiDocumentController` |
| Pendampingan DPA & Privasi | Mahasiswa bimbingan, Riwayat bimbingan, Privasi & izin | `Dpa\GuidanceController`, `Student\PrivacyController` |
| Notifikasi & Audit Akses | Sidebar Notifikasi, Catatan akses, Audit AI | `NotificationPollController`, `AccessLogController`, `Validator\AuditController` |
| Data Historis & Model ML | Data historis, Model prediksi | `Admin\HistoricalDataController`, `ModelService`, `ThresholdTrainer` |

## Pengujian

```bash
php artisan test                    # Unit & Feature tests Laravel
cd ml-service && python -m pytest   # Pengujian layanan ML Python
composer audit && npm audit         # Celah keamanan pada dependensi
```

GitHub Actions (`.github/workflows/ci.yml`) menjalankan keempatnya pada setiap push ke `main` dan pull request: tes Laravel, build aset, tes layanan ML, dan audit dependensi.

## Catatan Keamanan & Privasi

- **Akses DPA.** DPA otomatis bisa membuka data mahasiswa yang ditetapkan Admin sebagai bimbingannya. Setiap pembukaan tercatat di **Catatan akses** milik mahasiswa.
- **AI eksternal (opt-in, bawaan mati).** Diatur mahasiswa di menu **Privasi & izin** dan bisa dicabut kapan saja. Tanpa izin, tidak ada data yang dikirim ke Gemini/DeepSeek; skor dan jawaban chatbot memakai rumus di server. Dengan izin, yang dikirim adalah angka akademik dan teks pertanyaan yang sudah disamarkan. Data ini tetap data pribadi yang disamarkan (pseudonim), bukan data anonim.
- **Catatan akses.** Setiap pembukaan daftar, detail, rekap admin, ekspor, verifikasi SKPI, audit validator, dan asisten bimbingan dicatat satu baris per mahasiswa. Mahasiswa melihatnya di **Catatan akses**.

- Hak akses diverifikasi di server pada setiap permintaan (`EnsureRole` dan pemeriksaan kepemilikan DPA/mahasiswa).
- Tabel akademik dan hasil risiko memakai `student_ref` (HMAC-SHA256 dari NIM). Layanan ML dan LLM tidak menerima nama, NIM, maupun `student_ref`.
- Berkas impor KHS dibaca dari memori/temp lalu langsung dihapus (tidak disimpan di server); bukti sertifikat SKPI disimpan di disk `local` privat dengan kontrol akses pemilik, DPA pembimbing, dan Admin.
- Login dibatasi 5 percobaan per menit, sesi kedaluwarsa 30 menit, dan persetujuan E-Ticket mengirim tautan pengaturan kata sandi sekali pakai (berlaku 24 jam) tanpa password plaintext.
