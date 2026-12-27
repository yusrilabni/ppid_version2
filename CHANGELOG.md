# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Ditambahkan
- **Migrasi Normalisasi `unit_id` dan Nama Entitas Induk (`database/migrations/2026_12_28_063500_fix_informasi_pemkabs_unit_id_to_remote_id.php`)**: Memetakan nilai lama `informasi_pemkabs.unit_id` yang menyimpan `organizations.id` lokal ke `organizations.remote_id` agar relasi `organization()` kembali terhubung, serta menyeragamkan nama entitas `remote_id = '7307'` menjadi `Pemerintah Kabupaten Sinjai`.

### Diperbaiki
- **Penyimpanan `unit_id` Sinkronisasi SAQ (`app/Http/Controllers/Api/SaqController.php`)**: Menggunakan `organizations.remote_id` (`$targetUnitId`) saat membuat baris `InformasiPemkab` pada dua alur sinkronisasi SAQ sehingga dokumen baru terhubung ke OPD terkait.
- **Filter Pengecualian Entitas Induk (`app/Http/Controllers/FrontendController.php`, `app/Http/Controllers/Api/ProfilController.php`)**: Memperluas pengecualian kartu OPD induk agar mengenali `remote_id = '7307'` dan nama `Pemerintah Kabupaten Sinjai` di samping `PEMERINTAH DAERAH`.

### Added
- Konfigurasi layanan Supabase (`services.supabase.url` dan `services.supabase.service_role_key`) pada `config/services.php`.
- Observer `app/Observers/InformasiPemkabObserver.php` dan registrasinya di `app/Providers/AppServiceProvider.php` untuk sinkronisasi otomatis metadata dokumen publik `InformasiPemkab` ke tabel Supabase `ppid_documents` saat disimpan atau dihapus.
- Perintah Artisan `ppid:sync-supabase` (`app/Console/Commands/SyncPpidDocumentsToSupabase.php`) untuk sinkronisasi massal dokumen publik lama ke Supabase.

### Changed
- Penambahan aturan ignore direktori unggahan dan runtime storage Laravel (`storage/app/public/*`, `storage/logs/*`, `storage/framework/{cache,sessions,views}/*`) pada `.gitignore`.

### Fixed
- Penutupan kebocoran data pribadi pada endpoint publik `GET /api/v1/informasi-pemkab` dan `/api/v1/informasi-pemkab/{slug}` di `InformasiPemkabController`: membatasi relasi `user` hanya ke kolom `id` dan `name` serta menyembunyikan `ip_address` dari respons JSON bagi non-superadmin.
- Pengetatan filter status `scheduled` (`published_at <= now()`) pada `InformasiPemkabObserver` dan perintah `ppid:sync-supabase` agar dokumen terjadwal masa depan tidak tersinkronisasi lebih awal ke Supabase, serta penambahan `error_log` ke `.gitignore`.
