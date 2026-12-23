# Pemeliharaan dan serah terima SI-MELAYUR

## Sebelum pembaruan pertama

Website DKP pernah diperbarui per fitur melalui cPanel. Pada saat panduan ini disusun, commit kode terakhir di `main` adalah `b621afe` (jadwal presensi WIB dan rekap Excel). Kuota publik sudah diuji di hosting, sedangkan perubahan beranda, progres pengajuan ulang dan pemeriksaan surat manual masih ditemukan di salinan kerja lokal. Folder kerja juga berisi paket pemasangan sementara.

**Langkah pertama pengelola baru adalah mencocokkan versi.** Bandingkan perubahan lokal dan file yang benar-benar aktif di cPanel dengan `main`. Tinjau dan masukkan perubahan aplikasi beserta tes yang sesuai lewat pull request. Mengunggah seluruh isi `main` sebelum langkah ini berisiko mengembalikan fitur yang sudah dipakai dinas ke versi sebelumnya.

## Alur kerja dari permintaan sampai rilis

1. **Tentukan hasil bersama petugas DKP.** Catat halaman, peran pengguna, dan contoh hasil yang diharapkan. Untuk perubahan isi seperti sisa kuota, periksa dahulu apakah petugas dapat menyelesaikannya dari menu admin.
2. **Kerjakan di laptop.** Dari salinan kerja yang bersih dan sudah diselaraskan, buat branch per perubahan. Gunakan database lokal dan akun contoh. Lihat [cara menjalankan website](../README.md). Untuk perubahan API, catat versi APK atau branch Flutter yang menggunakannya.
3. **Uji sebagai pengguna yang terdampak.** Jalankan tes dan build dari README. Contohnya, untuk perubahan kuota, buka beranda sebagai tamu lalu coba pencarian, filter, dan halaman berikutnya. Untuk pengajuan kedua, cek progres dengan akun contoh yang pengajuan pertamanya sudah selesai. Untuk pemeriksaan surat, pastikan admin bisa membuka surat terbaru dan keputusan diterapkan ke pengajuan yang tepat.
4. **Tinjau di GitHub.** Cantumkan tujuan, daftar fitur terdampak, hasil tes, kebutuhan migrasi, dan cara memulihkan versi lama di pull request. Gunakan tangkapan layar dengan data contoh. Setelah disetujui, catat commit yang akan dipasang.
5. **Siapkan rilis dari commit tersebut.** Bandingkan file target dengan versi hosting. Jika ada suntingan khusus hosting, gabungkan dan uji dahulu. Siapkan daftar file yang akan diganti serta file baru. Jika memakai Vite, sertakan aset hasil build beserta manifest yang sesuai.
6. **Pasang, uji, dan catat hasilnya** mengikuti urutan cPanel di bawah. Simpan commit, tanggal, daftar file, migrasi yang dijalankan, lokasi cadangan privat, dan hasil uji dalam catatan rilis tim.

## Memperbarui cPanel yang sudah berjalan

| Komponen | Lokasi pada pemasangan DKP |
| --- | --- |
| Aplikasi Laravel, Artisan, konfigurasi dan penyimpanan privat | `/home/dkpppid/si-melayur-app` |
| Halaman masuk aplikasi web dan aset publik | `/home/dkpppid/public_html/si-melayur` |
| PHP CLI yang pernah berhasil dipakai | `/opt/cpanel/ea-php83/root/usr/bin/php` |

1. Pastikan akun cPanel mengelola domain produksi. Periksa tujuan di `public_html/si-melayur/index.php` serta versi PHP web dan CLI pada hosting saat itu. [Panduan paket cPanel lama](../deployment/cpanel/README.md) menjelaskan **instalasi pertama** dengan contoh PHP 8.5. Hosting aktif pernah menggunakan PHP 8.3.
2. Simpan salinan file aktif yang akan diganti di direktori privat di luar `public_html`. Untuk rilis yang mengubah skema atau isi database, buat ekspor database SI-MELAYUR dan pastikan salinannya dapat dibaca. Pertahankan `.env`, `APP_KEY`, dokumen peserta, kredensial integrasi, dan unggahan. Simpan rahasia serta cadangan melalui penyimpanan internal DKP.
3. Ekstrak paket di folder persiapan privat. Pasang hanya file yang terdaftar dalam rilis. Untuk build tampilan, salin aset baru lebih dahulu, lalu aktifkan manifest pasangannya. Pertahankan aset lama selama masa pemulihan.
4. Bila rilis memerlukan migrasi, periksa `php artisan migrate:status` dari folder Laravel dan jalankan hanya migrasi yang sudah ditinjau untuk rilis itu. Gunakan PHP CLI hosting yang sesuai. Untuk perubahan konfigurasi, bangun kembali cache konfigurasi. Untuk perubahan rute, periksa `php artisan route:list` dan perbarui cache rute bila dipakai. Perubahan warna atau teks saja tidak memerlukan migrasi.
5. Jika Terminal tidak tersedia, gunakan **Cron Jobs** untuk perintah CLI yang sudah ditinjau. Gunakan jalur absolut, simpan hasil di folder privat, dan beri pengaman agar pekerjaan hanya berjalan sekali. Setelah membaca hasilnya, hapus entri Cron sementara.
6. Buka URL produksi dan uji fitur yang berubah. Untuk kuota, periksa lokasi dan status tanpa login. Jika alur peserta berubah, uji dengan akun khusus uji dan periksa pengajuan yang tepat. Untuk API admin, respons 401 tanpa sesi hanya membuktikan autentikasi diminta. Uji fungsi sebenarnya dengan akun admin yang sah.

**Jika rilis bermasalah**, hentikan pemasangan lanjutan. Pulihkan file yang diganti beserta pasangan manifest dan aset dari cadangan rilis yang sama. Bangun kembali cache yang terdampak lalu ulangi uji. Bila ada migrasi atau data peserta baru sejak rilis, tinjau pemulihan database bersama IT DKP agar transaksi baru tetap tersimpan.

## Yang diserahkan kepada DKP

- **Penanggung jawab layanan** memegang daftar aturan layanan, sumber dokumen resmi chatbot, serta cara petugas memperbarui lokasi dan kuota.
- **Pengelola IT** menerima akses repositori, hosting, database dan integrasi melalui kanal privat dinas, berikut lokasi cadangan dan cara pemulihannya. Catat siapa yang mengelola email pengirim, Google Sheets Buku Tamu dan Google OAuth aplikasi presensi.
- **Pengembang berikutnya** menerima versi terakhir yang sudah diuji, catatan perbedaan hosting, hasil pengujian, dan pekerjaan terbuka. Untuk setiap rilis, tulis nama penguji dan alur yang benar-benar dicoba. Saat panduan ini disusun, progres pengajuan ulang sudah diuji lokal dan masih perlu diuji dengan akun contoh di hosting.
