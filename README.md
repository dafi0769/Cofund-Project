# CoFund API

Backend API untuk aplikasi crowdfunding CoFund. Proyek ini menggunakan Laravel 12, PHP 8.2+, MySQL, Laravel Sanctum, dan Postman untuk pengujian endpoint.

## Persiapan lokal (Windows/XAMPP)

1. Jalankan MySQL dari XAMPP dan buat database `cofund`.
2. Pasang dependency dan buat konfigurasi lokal:

   ```powershell
   composer install
   Copy-Item .env.example .env
   php artisan key:generate
   ```

3. Edit `.env` untuk mengisi konfigurasi database. Untuk pengujian email, isi `MAIL_MAILER=mailtrap`, `MAILTRAP_API_TOKEN`, dan `MAILTRAP_INBOX_ID` dari Mailtrap Sandbox. Jangan commit `.env` atau kredensial.
4. Jalankan migrasi:

   ```powershell
   php artisan migrate --seed
   ```

## Menjalankan aplikasi

Buka terminal terpisah dari folder proyek:

```powershell
php artisan serve
```

Untuk memproses email dan job antrean, jalankan juga:

```powershell
php artisan queue:work
```

Untuk menjalankan scheduler lokal:

```powershell
php artisan schedule:work
```

Base URL API lokal: `http://127.0.0.1:8000/api/v1`.

## Pengujian dengan Postman

Impor collection `.postman/CoFund-Day-1-7-Auto-Bearer.postman_collection.json` dan environment `.postman/CoFund-Day-1-7-Local.postman_environment.json` secara terpisah. Pilih environment CoFund Local - Day 1-7 API v1. Isi akun uji melalui variabel environment Postman sebelum menjalankan request. Email pengujian masuk ke Mailtrap Sandbox, bukan inbox Gmail.

## Catatan konfigurasi

- `.env.example` adalah template; konfigurasi lokal dan rahasia disimpan di `.env` yang diabaikan Git.
- `vendor`, database SQLite lokal, cache, dan log tidak perlu di-commit. Dependency dapat dipasang ulang dengan `composer install`.
- Seeder bawaan saat ini tidak menyiapkan akun admin atau data kategori. Siapkan data tersebut secara khusus untuk setiap database uji.

