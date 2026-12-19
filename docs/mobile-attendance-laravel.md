# Presensi mobile di Laravel

Flutter mengirim Google ID token ke POST /api/mobile/login/google. Konfigurasi OAuth Android menggunakan application ID dan sidik jari sertifikat penandatangan APK. Setelan OAuth Web harus memakai client ID yang sama di Flutter dan ATTENDANCE_GOOGLE_WEB_CLIENT_ID. Laravel memverifikasi tanda tangan token dengan kunci publik Google, mencocokkan email Gmail atau Google Workspace dengan data SI-MELAYUR, dan menerbitkan token sesi aplikasi.

Peserta harus sudah diterima, belum tercatat selesai, dan berada dalam periode resmi. Jika attendance_active belum ditetapkan (NULL), akses mengikuti ketiga ketentuan tersebut. Nilai false memblokir akses peserta. Admin memakai email Google yang terdaftar pada akun admin aktif di tabel users. Setiap permintaan data peserta memeriksa ulang status dan periode. Sesi berlaku 12 jam dan dibatalkan melalui POST /api/mobile/logout.

GET /api/mobile/attendance menyediakan riwayat peserta atau catatan hari ini bagi admin. POST /api/mobile/attendance memeriksa urutan masuk dan pulang, aturan area, akurasi, umur sampel lokasi, dan penanda mock location dari Android. Waktu pencatatan berasal dari server dengan tanggal Asia/Jakarta. Percobaan ulang pada tahap dan tanggal yang sama mengembalikan catatan yang sudah disimpan.

## Uji lokal

1. Pasang dependensi dengan composer install di checkout KP-DKP. Gunakan .env dan database lokal yang terpisah dari data resmi.
2. Jalankan php artisan migrate. Migrasi baru membuat mobile_attendances dan mobile_attendance_sessions.
3. Isi ATTENDANCE_GOOGLE_WEB_CLIENT_ID dan tetapkan koordinat, radius, serta ambang akurasi kantor di variabel ATTENDANCE_OFFICE_* sebelum mengaktifkan ATTENDANCE_OFFICE_ACTIVE. Gunakan koordinat dan radius yang disepakati DKP.
4. Jalankan php artisan serve --host=127.0.0.1 --port=8000. Emulator Android mengakses http://10.0.2.2:8000/api/mobile.
5. Jalankan php artisan test --filter=MobileAttendanceApiTest.

## Pemasangan di cPanel

Gunakan rilis pembaruan KP-DKP dan pertahankan konfigurasi privat, APP_KEY, database peserta, serta berkas milik situs. Minta pengelola cPanel meninjau lalu menjalankan migrasi tambahan dan config:cache memakai CLI yang tersedia. Atur APK ke https://ppid.dkp.jatimprov.go.id/si-melayur/api/mobile setelah rute terpasang dan diuji. Gunakan HTTPS saat uji login dan presensi dengan akun peserta yang diizinkan.

Alur ini memakai token Google untuk login dan sesi Laravel untuk akses. Kontrak POST /api/participants/verify tetap tersedia bagi integrasi lama.

## Monitoring PJ/admin

PJ/admin juga dapat masuk dengan email dan kata sandi melalui POST /api/mobile/login/admin. Akun dibuat atau kata sandinya diganti dengan php artisan simelayur:admin-password {email}; kata sandi dibaca dari prompt tersembunyi atau SIMELAYUR_ADMIN_PASSWORD dan disimpan ter-hash.

Endpoint berikut hanya menerima token sesi akun admin/superadmin aktif:

- GET /api/mobile/admin/attendance?date=YYYY-MM-DD: peserta magang yang aktif pada tanggal itu, jam masuk/keluar, status, dan jumlah per status. Tanpa date berarti hari ini (Asia/Jakarta). Catatan yang sudah tersimpan selalu ikut tampil walau status peserta berubah.
- GET /api/mobile/admin/attendance/{id}?date=YYYY-MM-DD: detail satu pendaftaran magang beserta koordinat, akurasi, dan jarak lokasi presensi.
- POST /api/mobile/admin/attendance/export?date=YYYY-MM-DD menghasilkan tautan unduhan Excel (.xlsx) bertanda tangan selama 5 menit. Server memerlukan ekstensi PHP ZIP. Rekap mencakup semua peserta pada tanggal pilihan meskipun pencarian atau filter layar aktif. Jam mengikuti WIB. Izin dan sakit dibedakan tanpa menyertakan alasan atau bukti pribadi.

## Pengaturan jam presensi

Jalankan migrasi `2026_12_18_000000_create_mobile_attendance_schedules_table.php` saat memasang fitur pertama kali. Admin aktif dapat membaca jadwal dengan `GET /api/mobile/admin/schedule` dan menyimpan perubahan dengan `PUT /api/mobile/admin/schedule`. Gunakan nilai `revision` yang baru dibaca dan empat jam berformat `HH:mm` dalam WIB.

| Kolom | Nilai awal | Fungsi |
| --- | --- | --- |
| `checkInOpens` | 05:00 | Menit pertama presensi masuk |
| `checkInDeadline` | 07:30 | Menit terakhir masuk tepat waktu, mengikuti `ATTENDANCE_CHECK_IN_DEADLINE` sebelum ada revisi |
| `checkOutOpens` | 15:30 | Menutup presensi masuk dan membuka presensi pulang |
| `checkOutCloses` | 18:00 | Menit terakhir presensi pulang |

Keempat jam harus berurutan pada hari yang sama. Jika server mengembalikan `409 SCHEDULE_CHANGED`, baca ulang jadwal sebelum mengedit. Perubahan berlaku untuk transaksi berikutnya. Server menyimpan batas tepat waktu saat peserta masuk agar perubahan jadwal tidak mengubah status terdahulu. Catatan sebelum fitur ini memakai batas lama dari konfigurasi server.

Untuk memeriksa hasil, jalankan `php artisan test --filter=Mobile` pada lingkungan uji terpisah. Pastikan rekap membedakan peserta yang sudah masuk tetapi belum pulang, peserta yang belum masuk, izin, dan sakit.
