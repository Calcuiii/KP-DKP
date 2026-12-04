# Paket pemasangan SI-MELAYUR — cPanel tanpa SSH

Contoh alamat publik aplikasi adalah **https://ppid.dkp.jatimprov.go.id/si-melayur**. Alamat login cPanel terpisah dari alamat publik aplikasi. Konfirmasi domain publik yang diarahkan ke cPanel tujuan. Paket memakai awalan `/si-melayur` dan PHP **8.5**.

## Isi paket

```text
si-melayur-app/                  sumber Laravel dan vendor produksi, di luar public_html
public_html/si-melayur/          index.php, .htaccess, gambar, dan build produksi
PANDUAN-INSTALASI.md
release-manifest.json            daftar file dan SHA-256
```

Tidak membawa `.env`, APP_KEY aktif, password, JSON Google, database development, akun peserta/admin uji, surat peserta, sertifikat, log, sesi, runtime PHP Windows, atau unggahan knowledge base lokal. Knowledge base kanonis dan delapan infografis resmi tersedia; katalog infografis/lokasi diinisialisasi oleh migrasi. AI eksternal, WhatsApp, dan API presensi dinonaktifkan secara default.

## Sebelum unggah

1. Pastikan folder privat pada **Home akun cPanel** boleh digunakan. Bila hanya diizinkan menaruh SEMUA berkas di `public_html`, hentikan dan koordinasikan susunan privat terlebih dahulu.
2. Periksa PHP 8.5, ekstensi, versi MySQL, kuota, HTTPS, izin tulis, SMTP, dan akses HTTPS keluar ke Google. Minta pengelola memastikan server web menjalankan PHP pada folder `public_html/si-melayur`; versi PHP di CLI saja belum cukup.
3. Siapkan database dan user database KHUSUS SI-MELAYUR. Database instalasi awal harus kosong. Jangan memakai database aplikasi dinas lain.
4. Pastikan Cron Jobs dapat menjalankan PHP CLI. Contoh lokasinya sering `/opt/cpanel/ea-php85/root/usr/bin/php`, tetapi **wajib diperiksa**, jangan diasumsikan tersedia. Bila Cron/CLI tidak tersedia, minta bantuan IT untuk menjalankan persiapan; jangan membuat installer publik.
5. Backup terlebih dahulu bila direktori target sudah ada. Paket ini untuk instalasi awal, bukan menimpa rilis produksi yang sudah berjalan.

## Penempatan

Upload ZIP dan ekstrak pada **Home akun cPanel**, bukan di dalam `public_html`. Susunan relatif kedua direktori harus dipertahankan. Folder publiknya menjadi `public_html/si-melayur`, sedangkan `si-melayur-app` berada di sebelah `public_html`. Tidak ada perubahan yang diperlukan pada folder aplikasi lain.

Sumber `si-melayur-app/deploy/initialize.php` hanya dapat dijalankan melalui CLI/Cron; file ini tidak boleh dipindahkan ke direktori publik. Front controller publik sudah mengarah ke direktori privat tersebut.

## Konfigurasi privat

1. Salin `si-melayur-app/.env.cpanel.example` menjadi `.env` di direktori yang sama.
2. Isi nama database, user, password database, serta SMTP/email resmi dinas. Sesuaikan `APP_URL` dan `ASSET_URL` dengan domain publik yang dikonfirmasi, tetap memakai HTTPS dan akhiran `/si-melayur`. `APP_ENV=production`, `APP_DEBUG=false`, cookie, dan public path sudah dicontohkan. Jangan menyalin `.env` development.
3. APP_KEY boleh kosong hanya pada instalasi awal: persiapan CLI akan membuatnya sekali. **Jangan mengosongkan atau mengganti APP_KEY pada instalasi yang sudah berisi data.**
4. Isi konfigurasi Google Sheets yang benar dan tempatkan JSON yang dikelola dinas pada `storage/app/private/google/si-melayur-sheets-reader.json`. Berikan akses Viewer pada spreadsheet kepada Service Account tersebut. Paket tidak mengandung kunci pengembang.
5. Salin `deploy/admin.example.json` menjadi `storage/app/private/deployment/admin.json`. Isi nama, email, dan password BARU untuk superadmin produksi. Password minimal 12 karakter, mengandung huruf besar/kecil dan angka. File contoh sengaja kosong; tidak ada akun/password bawaan. Jangan kirim password melalui chat atau menyimpannya di GitHub.
6. Terapkan permission privat untuk `.env`, JSON Google dan `admin.json` (misalnya 0600 jika sesuai pemilik proses hosting). Berikan izin tulis hanya pada `storage`, `bootstrap/cache`, dan direktori unggahan infografis yang dibutuhkan. Jangan memakai 0777.

Pembuat ZIP menetapkan metadata Unix 0644 untuk file paket; periksa juga hasil ekstraksi di hosting. Script instalasi memakai umask 0077 untuk cache konfigurasi dan file privat yang dibuatnya. Jangan mengubah izin direktori induk `public_html` atau file aplikasi dinas lain saat menyesuaikan izin SI-MELAYUR.

## Persiapan melalui Cron

Setelah semua konfigurasi benar, buat **Cron sementara** dengan command berikut, memakai path PHP dan Home yang sudah diverifikasi:

```text
/PATH/PHP85 /HOME/AKUN/si-melayur-app/deploy/initialize.php >> /HOME/AKUN/si-melayur-app/storage/logs/installation.log 2>&1
```

Script memvalidasi konfigurasi dan kredensial, menolak database yang sudah berisi tabel pada percobaan pertama, membuat APP_KEY hanya bila kosong, menjalankan migrasi tanpa reset, membuat superadmin, lalu menyiapkan cache. Password tidak masuk ke argument command. `admin.json` dan file password sementara dihapus setelah berhasil. Penanda privat mencegah pengulangan instalasi yang telah selesai; tidak mengganti key/password pada pemanggilan ulang.

Cache konfigurasi dan view diaktifkan. **Cache rute sengaja tidak diaktifkan**: uji HTTP pada rilis framework ini menunjukkan halaman awal subfolder gagal ketika rute dikompilasi. Jangan menjalankan `route:cache` atau `optimize` pada paket ini; gunakan perintah persiapan di atas. Rute tetap bekerja tanpa cache tersebut.

Periksa `storage/logs/installation.log` menggunakan File Manager, lalu **hapus Cron sementara** setelah berhasil. Bila gagal, jangan mengganti database atau menghapus penanda untuk memaksa proses; tinjau tahap kegagalan bersama pengelola. Script tidak ditujukan sebagai mekanisme upgrade rilis lama.

Untuk admin tambahan gunakan manajemen admin setelah login. Perintah CLI `admin:provision` tetap tersedia; opsi `--password-file` hanya menerima file di direktori privat `storage/app/private/deployment` dan tidak mereset akun tanpa opsi eksplisit.

## Pemeriksaan sebelum dibuka untuk umum

Jalankan lewat CLI/Cron sementara:

```text
/PATH/PHP85 /HOME/AKUN/si-melayur-app/artisan deployment:check
```

Semua pemeriksaan harus OK. Pastikan file privat tidak dapat dibuka lewat URL, build tampil tanpa Vite development, email sampai ke inbox, Buku Tamu dapat diperiksa, dan akses lintas akun ditolak. Uji pendaftaran/verifikasi/reset, kedua layanan, unggahan/revisi, surat balasan/pratinjau, tahap magang, sertifikat, serta konfirmasi WOPPS. Jangan membuka akses publik hanya berdasarkan keberhasilan migrasi.

Cron operasional sesudah instalasi, bila tersedia:

```text
* * * * * /PATH/PHP85 /HOME/AKUN/si-melayur-app/artisan schedule:run >> /HOME/AKUN/si-melayur-app/storage/logs/scheduler.log 2>&1
```

Template memakai queue `sync`, sehingga pengiriman notifikasi tidak bergantung pada worker permanen. Uji batas waktu SMTP pada hosting. Batasi rotasi/retensi log dan siapkan backup database serta dokumen privat.

Untuk pembaruan selanjutnya, pertahankan `.env`, APP_KEY, database, unggahan dan dokumen privat. Jangan mengekstrak paket instalasi awal secara membabi buta di atas situs aktif. Siapkan langkah backup/rollback dan migrasi yang ditinjau khusus untuk rilis pembaruan.
