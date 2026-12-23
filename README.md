# SI-MELAYUR · DKP Jawa Timur

SI-MELAYUR adalah portal layanan Magang/KP/PKL dan WOPPS (wawancara, observasi, permintaan data, penelitian, dan sampling) Dinas Kelautan dan Perikanan Provinsi Jawa Timur. Peserta mengajukan layanan dan memantau statusnya. Admin memeriksa dokumen serta mengelola tindak lanjut. Asisten SI-MELAYUR menjawab pertanyaan dari dokumen resmi.

Repositori ini memuat website Laravel dan API yang dipakai aplikasi presensi Android. Kode Flutter dikelola terpisah. [Buka website SI-MELAYUR](https://ppid.dkp.jatimprov.go.id/si-melayur/).

**Baru menerima proyek ini?** Mulai dengan instalasi lokal di bawah. Sebelum memperbarui website DKP, baca [panduan pemeliharaan dan serah terima](docs/serah-terima.md), terutama catatan perbedaan antara GitHub dan hosting.

## Menjalankan website di laptop

Siapkan Git, PHP 8.3 dengan PDO SQLite, Composer 2 dan Node.js 22.12+ seri 22. Jalankan perintah berikut di PowerShell untuk **salinan lokal baru**.

```powershell
git clone https://github.com/Calcuiii/KP-DKP.git
cd KP-DKP
composer install
Copy-Item .env.example .env
New-Item -ItemType File database/database.sqlite
php artisan key:generate
php artisan migrate
npm ci
npm run build
php artisan serve
```

Buka alamat yang ditampilkan oleh Artisan, biasanya `http://127.0.0.1:8000`. Contoh konfigurasi menggunakan SQLite dan menulis email ke log. Gunakan data contoh untuk pengujian. Saat mengedit tampilan, jalankan `npm run dev` di terminal kedua untuk melihat perubahan.

## Di mana saya perlu mengubah kode?

| Kebutuhan | Titik awal |
| --- | --- |
| Beranda, warna tombol, urutan bagian | [Halaman beranda](resources/views/pages/landing.blade.php) dan [komponen beranda](resources/views/components/landing) |
| Portal peserta dan pemeriksaan dokumen | [Rute website](routes/web.php), [controller](app/Http/Controllers) dan [halaman admin](resources/views/pages/admin) |
| Data lokasi dan kuota | Untuk mengubah ketersediaan, gunakan menu admin **Kuota Lokasi Magang**. Untuk mengubah perilakunya, lihat [model lokasi](app/Models/InternshipLocation.php). |
| Asisten dan sumber jawaban | [Cara jawaban disusun](docs/architecture/chatbot-answer-generation.md) dan [panduan pengelola chatbot](docs/chatbot-free-plan-handover.md) |
| Pencocokan Buku Tamu | [Integrasi Google Sheets](docs/architecture/guestbook-google-sheets.md) |
| Login dan presensi Android | [Rute API](routes/api.php) dan [panduan API mobile](docs/mobile-attendance-laravel.md) |
| Memperbarui website yang sudah aktif | [Urutan rilis, verifikasi, dan pemulihan](docs/serah-terima.md) |

## Menguji perubahan

Dari salinan lokal, jalankan `composer test` untuk Laravel dan `npm run build` untuk memastikan aset tampilan dapat dibangun. Jika menu chatbot berubah, jalankan juga `npm run test:chat-menu`. Konfigurasi pengujian Laravel menggunakan SQLite dalam memori. [Lihat konfigurasi pengujian](phpunit.xml).
