# SHIKOST (雫) — Native PHP Edition

> **Aplikasi Kas Bersama Kost Publik (Multi-Kost), Ringan untuk Shared Hosting (`Native PHP 8.1+ & SQLite`), Terintegrasi 100% dengan `SHIZUKU ID`, serta Mengusung Estetika Resmi Ekosistem SHIZUKU**

[![Live Target](https://img.shields.io/badge/Production-shikost.sitezet.com-745bc7?style=flat-square&logo=googlechrome&logoColor=white)](https://shikost.sitezet.com)
[![SHIZUKU Hub](https://img.shields.io/badge/Identity_Hub-shizuku.sitezet.com-c837a5?style=flat-square&logo=sparkles&logoColor=white)](https://shizuku.sitezet.com)
[![SHIKAS Companion](https://img.shields.io/badge/Companion_App-shikas.sitezet.com-2276a8?style=flat-square&logo=wallet&logoColor=white)](https://shikas.sitezet.com)
[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-777BB4?style=flat-square&logo=php&logoColor=white)](https://www.php.net/)
[![SQLite WAL](https://img.shields.io/badge/SQLite-WAL_%2B_BEGIN_IMMEDIATE-003B57?style=flat-square&logo=sqlite&logoColor=white)](https://www.sqlite.org/)
[![Zero Dependencies](https://img.shields.io/badge/Dependencies-Zero-1f8f6b?style=flat-square)](#%EF%B8%8F-arsitektur--teknologi)
[![Shared Hosting Ready](https://img.shields.io/badge/Hosting-cPanel_%2F_Apache-f97316?style=flat-square&logo=apache&logoColor=white)](#%EF%B8%8F-infrastruktur--deployment-cpanel)

**SHIKOST (雫)** adalah evolusi penuh dari **KostKas** yang dibangun ulang agar masuk ke dalam ekosistem web **SHIZUKU (雫)**. Dirancang murni menggunakan **Native PHP 8.1+ & SQLite** tanpa Composer, tanpa Node.js runtime, dan tanpa MySQL/PostgreSQL—sangat ringan untuk *shared hosting* cPanel (`~10–25 MB RAM` per *request*, **`0 MB` saat idle**), terbuka untuk publik (**Multi-Kost**), terintegrasi penuh dengan **`SHIZUKU ID`**, serta mengusung visual *sharp 0px* **SHIZUKU / SHIKAS** lengkap dengan canvas hidup **Kost Liquid Vessel** dan gamifikasi fungsional yang membuat Host & penghuni betah mencatat dari HP.

🔗 **Target Production SHIKOST**: [https://shikost.sitezet.com](https://shikost.sitezet.com)  
🔗 **Pusat Identitas (SHIZUKU ID)**: [https://shizuku.sitezet.com](https://shizuku.sitezet.com)  
🔗 **Keuangan Pribadi (SHIKAS)**: [https://shikas.sitezet.com](https://shikas.sitezet.com)

---

## 🌟 Fitur & Modul Utama

1. **Autentikasi Publik 100% Terintegrasi `SHIZUKU ID`**
   - Mendukung **Continue with Google (OAuth 2.0 + PKCE)** melalui `shizuku.sitezet.com` maupun **Email & Password SHIZUKU ID** (masuk dan daftar akun baru).
   - **Verifikasi Server-Side Ketat**: Setiap token hasil login maupun callback `#shizuku_token=<jwt>` diverifikasi langsung oleh backend PHP SHIKOST ke `GET ${SHIZUKU_API_URL}/api/ecosystem/me` (`Authorization: Bearer <token>`) sebelum menerbitkan cookie sesi `HttpOnly` lokal (`shikost_session`, HS256 JWT) + *Same-Origin CSRF Guard*.
   - Mendukung *auto-detect* SSO lintas subdomain (`shizuku_eco_session` pada `.sitezet.com`) agar pengguna yang sudah masuk di **SHIZUKU** atau **SHIKAS** langsung terhubung mulus.

2. **Multi-Kost Publik (Create Kost, Join Kost & Kost Switcher)**
   - Satu akun `SHIZUKU ID` dapat membuat atau tergabung di lebih dari satu ruang kost sekaligus, lengkap dengan **Kost Switcher** responsif di header & drawer.
   - **Buat Kost Baru**: Mulai dari buku kas bersih cukup dengan mengisi Nama Kost, Rekening Kas (mis. *DANA Kas Kost* / *BCA*), **Saldo Awal Kas (`Opening Balance`)**, Tarif Iuran Bulanan default, dan **Join Policy** (`AUTO_JOIN` atau `APPROVAL_REQUIRED`).
   - **Invite Code & Link Undangan**: Pembuat kost otomatis menjadi **`HOST`** dan menerima kode unik (`SHK-XXXXXX`) plus tombol salin kode & link undangan (`/?join=SHK-XXXXXX`).
   - **Isolasi Multi-Tenant Ketat**: Seluruh data kas, iuran, belanja, reimbursement, kategori, anggaran, dan audit log terikat `kost_id` dan diverifikasi keanggotaan aktifnya pada setiap request API.

3. **Sistem Role Fleksibel per Ruang Kost (`HOST` / `CO_HOST` / `MEMBER`)**
   - **`HOST`** *(Pemilik Utama Kost)*: Kendali penuh — ganti role anggota (`CO_HOST` ↔ `MEMBER`) dengan **1 klik**, transfer kepemilikan Host, regenerasi/aktif/nonaktifkan Invite Code, ubah Join Policy, atur kost/tarif, serta nonaktifkan anggota (`left_at`) tanpa merusak histori.
   - **`CO_HOST`** *(Pengelola Operasional)*: Setara Host untuk operasional (kelola tarif iuran, approve/reject permintaan gabung, kelola kategori & anggaran, terbitkan tagihan, penyesuaian kas), **kecuali tidak dapat mengubah role, mengatur/menurunkan Host, atau mengubah Invite Code**.
   - **`MEMBER`** *(Mode Hybrid Transparan ala KostKas)*: Melihat seluruh saldo kas, status iuran, pengeluaran, reimbursement, laporan, & audit log secara transparan, serta bebas mencatat pembayaran iuran, belanja kost/talangan, dan pencairan reimbursement tanpa dapat mengubah pengaturan strategis kost.

4. **Akuntansi Kas Bersama Akurat (Porting 100% dari KostKas)**
   - **Iuran Bulanan**: Tagihan rutin per periode (`YYYY-MM`) yang terisolasi dari perubahan tarif masa depan, tagihan tambahan (*additional charges*), pembayaran penuh/cicilan parsial, proteksi *idempotency*, plus tombol **1-tap Bayar Sisa**.
   - **Pengeluaran & Talangan Anggota**: 5 kategori default (*Galon, Listrik, Wi-Fi, Alat Mandi, Lainnya*) + kategori kustom per kost; 2 metode pendanaan (**Kas Langsung** vs **Talangan Anggota**); fitur **Void/Pembatalan Auditable** wajib alasan dengan jurnal pembalik otomatis.
   - **Reimbursement Anti Double-Counting & Anti Over-Settlement**: Pencatatan talangan otomatis menerbitkan klaim reimbursement tanpa memotong kas; pencairan penuh/parsial dilindungi transaksi SQLite `BEGIN IMMEDIATE` untuk mencegah *race condition* & *over-settlement*, serta **tidak pernah menggandakan beban operasional**.
   - **Anggaran Bulanan**: Pagu per kategori tiap bulan dengan *liquid progress bar* status `AMAN`, `HAMPIR BATAS`, dan `OVER`.
   - **Laporan Keuangan, Rekonsiliasi & Export CSV**: Persamaan neraca periode (`Saldo Awal + Kas Masuk - Kas Keluar = Saldo Akhir`), kontinuitas *closing balance → opening balance* antar bulan, cek selisih saldo riil DANA/Bank, serta **Export CSV (UTF-8 BOM) dengan proteksi OWASP *Spreadsheet Formula Injection* (`=, +, -, @`)**.
   - **Audit Log**: Riwayat lengkap seluruh mutasi finansial, perubahan anggota, dan perubahan role dengan paginasi.

5. **Estetika SHIZUKU/SHIKAS, Kost Liquid Vessel & Gamifikasi Anti-Malas**
   - Mengusung palet resmi `#745bc7` Iris, `#2276a8` Rain, `#c837a5` Magenta, `#fdf9ff` Lavender Paper, latar *watercolor*, geometri tajam `0px` `.vn-frame` / `.vn-btn-band`, `.tuyu-raindrop-divider`, payung `shizuku-umbrella.png`, efek hujan (*toggleable*), dan **Privacy Mask (`Rp ••••••`)**.
   - **Tanpa animasi scroll-reveal yang menghambat**: Seluruh konten tampil instan.
   - **Kost Liquid Vessel (Canvas Hidup)**: Visualisasi tinggi air real-time untuk progres **Iuran Bulan Ini** maupun **Kesehatan Kas**, lengkap dengan gelombang sine-wave, riak permukaan, klik-untuk-percikan, dan **raindrop splash burst** setiap kali transaksi dicatat.
   - **Gamifikasi Fungsional**: Indikator progres kolektif (*"2/2 Penghuni Lunas — 100%"* → badge perayaan **`✦ 100% CLEAR`**), **On-Time Streak Badge** (`✦ 3 bln streak`) per anggota, *liquid fill bar* anggaran, serta **Visual Novel Toast** (`▶ Iuran tercatat!`).
   - **Mobile-First Ergonomics (`360px` & `390px`)**: Header 2 baris rapi tanpa teks terpotong, *sticky Quick Action Bar* di zona jempol (`+ Iuran`, `+ Belanja`, `Reimburse`), kartu ringkas pengganti tabel lebar, dan **0 horizontal overflow**.

---

## 🏗️ Arsitektur & Teknologi

```mermaid
flowchart LR
    U["Browser (Desktop / HP)"] -->|HTTPS| APP["shikost.sitezet.com<br/>(Native PHP 8.1+ & SQLite WAL)"]
    APP <-->|"Server-to-Server cURL<br/>/api/ecosystem/me, /login, /register"| HUB["shizuku.sitezet.com<br/>(SHIZUKU ID Hub)"]
    U -->|"Google OAuth Redirect<br/>#shizuku_token=<jwt>"| HUB
    APP --- DB[("SQLite (WAL + BEGIN IMMEDIATE)<br/>data/shikost.db (Multi-Kost)")]
```

| Komponen | Teknologi | Keterangan |
| :--- | :--- | :--- |
| **Backend & Routing** | [Native PHP 8.1+](https://www.php.net/) | *Single front-controller* (`index.php`), 0 dependensi eksternal |
| **Database** | [SQLite 3](https://www.sqlite.org/) (`PDO_SQLITE`) | Mode `WAL`, `foreign_keys = ON`, transaksi `BEGIN IMMEDIATE` |
| **Autentikasi & SSO** | `SHIZUKU ID` + Custom HS256 JWT | Verifikasi token server-side via `/api/ecosystem/me`, sesi `HttpOnly`, CSRF guard |
| **Frontend & Styling** | Standalone CSS (`public/css/shikost.css`) + Vanilla JS | Tanpa build step, canvas HTML5 **Kost Liquid Vessel** ringan |
| **Web Server** | Apache / LiteSpeed (`.htaccess`) | Rewrite aset `/public`, blokir `.env`/`src`/`data`/`.db`, passthrough `Authorization` |

---

## 🖥️ Infrastruktur & Deployment cPanel

### 1. Spesifikasi Hosting Target
- **Domain Publik**: `https://shikost.sitezet.com`
- **Server**: cPanel / Apache Shared Hosting dengan PHP 8.1 / 8.2 / 8.3 / 8.4 (`pdo_sqlite`, `curl`, `openssl`, `mbstring` aktif)
- **Memori**: `~10–25 MB` RAM saat memproses request, **`0 MB` saat idle**

### 2. Langkah Deploy di cPanel (`shikost.sitezet.com`)
1. Buat paket zip proyek (atau unggah isi repo tanpa `.git`, `.env`, `data/*.db*`, `deploy-bundles/`) ke Document Root subdomain (mis. `/home/user/shikost.sitezet.com/`).
2. Salin `.env.example` menjadi `.env` di root subdomain dan sesuaikan:
   ```env
   APP_ENV="production"
   PUBLIC_BASE_URL="https://shikost.sitezet.com"
   DATABASE_PATH="data/shikost.db"
   AUTH_SECRET="ganti_dengan_openssl_rand_hex_32"
   COOKIE_SECURE="true"
   SHIZUKU_API_URL="https://shizuku.sitezet.com"
   SHIZUKU_PUBLIC_URL="https://shizuku.sitezet.com"
   SHIKAS_PUBLIC_URL="https://shikas.sitezet.com"
   DEV_LOCAL_AUTH="false"
   ```
3. Pastikan folder `data/` memiliki izin tulis PHP (`chmod 775 data`). Database SQLite (`data/shikost.db`) dan seluruh skema 16 tabel akan dibuat otomatis saat akses pertama.
4. **Penting untuk Google OAuth di `shizuku.sitezet.com`**: Tambahkan `https://shikost.sitezet.com` ke variabel `ECOSYSTEM_ALLOWED_ORIGINS` pada `.env` milik `shizuku-php`:
   ```env
   ECOSYSTEM_ALLOWED_ORIGINS="https://shikas.sitezet.com,https://shikost.sitezet.com"
   ```
5. Verifikasi kesehatan server: buka `https://shikost.sitezet.com/api/health` → memastikan `{"status":"ok","app":"shikost-php",...}`.

---

## 🚀 Menjalankan di Lingkungan Lokal (Development)

### Prasyarat
- **PHP 8.1+** dengan ekstensi `pdo_sqlite`, `curl`, `openssl`, `mbstring` aktif.
- Tidak memerlukan Composer, Node.js, npm, maupun MySQL/PostgreSQL.

### 1. Siapkan `.env` Lokal
```bash
cp .env.example .env
```
Sesuaikan untuk pengembangan lokal (terhubung ke `shizuku-php` lokal di port `8088`):
```env
APP_ENV="development"
PUBLIC_BASE_URL=""
DATABASE_PATH="data/shikost.db"
AUTH_SECRET="dev-secret-minimal-32-karakter-acak-untuk-lokal"
COOKIE_SECURE="false"
SHIZUKU_API_URL="http://127.0.0.1:8088"
SHIZUKU_PUBLIC_URL="http://127.0.0.1:8088"
SHIKAS_PUBLIC_URL="https://shikas.sitezet.com"
DEV_LOCAL_AUTH="false"
```
> **Tip Offline**: Jika sedang menguji lokal tanpa menyalakan `shizuku-php`, ubah `DEV_LOCAL_AUTH="true"` (hanya berlaku saat `APP_ENV="development"`, otomatis mati dan mengembalikan `404` di production).

### 2. Jalankan Server Lokal
```bash
php -S 127.0.0.1:8089 index.php
```
Buka [http://127.0.0.1:8089](http://127.0.0.1:8089) di browser.

---

## 🧪 Verifikasi, Pengujian & Quality Gates

```bash
# 1. Validasi sintaks seluruh file PHP
find . -maxdepth 4 -name "*.php" -not -path "./.git/*" -print0 | xargs -0 -n1 php -l

# 2. Jalankan automated test suite (8 suite, 67 assertion pada SQLite sementara)
php tests/run_tests.php
```

### Cakupan Pengujian Terverifikasi:
- **SHIZUKU ID & JWT**: Verifikasi token server-side via `/api/ecosystem/me`, penolakan token invalid/tampered/kedaluwarsa.
- **Isolasi Multi-Kost (`kost_id`)**: Verifikasi anggota Kost A tidak dapat membaca atau memutasi data Kost B (`403 NOT_A_MEMBER`).
- **Join Policy & Role Matrix**: Alur `AUTO_JOIN` dan `APPROVAL_REQUIRED`, serta pembatasan hak akses `HOST` vs `CO_HOST` vs `MEMBER`.
- **Akuntansi Akurat**: Perubahan tarif periode baru tidak mengubah histori lama, pembayaran parsial & idempotency, anti *overpayment*, anti *double-counting* reimbursement, anti *over-settlement* dengan `BEGIN IMMEDIATE`, void auditable dengan jurnal pembalik, kontinuitas *closing → opening balance*, rekonsiliasi saldo, dan *OWASP CSV Formula Injection defense*.
- **CSRF Guard**: Penolakan mutasi lintas origin (`403 FORBIDDEN_ORIGIN`).
- **QA Browser End-to-End**: Teruji penuh bersama `shizuku-php` live pada `1440×900`, `390×844`, dan `360×740` dengan **0 console error**, **0 HTTP error**, dan **0 horizontal overflow** di seluruh 7 tab.

---

## 📦 Cadangan Database SQLite (Backup & Restore)

Karena SQLite menggunakan mode **WAL**, gunakan `VACUUM INTO` agar seluruh transaksi di file `-wal` tersalin utuh ke satu file backup yang bersih saat server aktif:

```bash
php -r '
$pdo = new PDO("sqlite:data/shikost.db");
$pdo->exec("VACUUM INTO \"backup-shikost-" . date("Ymd-His") . ".db\"");
'
```

---

## 📄 Ekosistem SHIZUKU (雫)

Proyek ini dikembangkan oleh **Farhan Satria Nugraha** sebagai bagian dari ekosistem web **SHIZUKU (雫)**:

- **SHIZUKU Hub & ID**: [https://shizuku.sitezet.com](https://shizuku.sitezet.com) · [`farhansatrian/shizuku-php`](https://github.com/farhansatrian/shizuku-php)
- **SHIKAS Cashflow**: [https://shikas.sitezet.com](https://shikas.sitezet.com) · [`farhansatrian/shikas`](https://github.com/farhansatrian/shikas)
- **SHIKOST Kas Kost**: [https://shikost.sitezet.com](https://shikost.sitezet.com) · [`farhansatrian/shikost-php`](https://github.com/farhansatrian/shikost-php)
- **Arsip KostKas (Next.js)**: [`farhansatrian/kostkas`](https://github.com/farhansatrian/kostkas)
