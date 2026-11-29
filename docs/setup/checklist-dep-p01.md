# Checklist fasilitas acuan DEP-P01

Siapkan daftar nama dan lokasi fasilitas acuan bersama pengelola. Daftar yang dikonfirmasi menjadi data peralatan Odoo Maintenance yang ditautkan ke fasilitas di web (F-28).

**Data contoh, diganti daftar dari pengelola**

Nama di bawah diambil dari basis data web lokal (`DataContohSeeder`) dengan `Fasilitas::namaPeralatanErp()`, metode yang dipakai `php artisan erp:cocokkan-peralatan`. Pratinjau belum bisa mencocokkan peralatan karena Odoo tidak tersedia. Belum ada fasilitas contoh yang tertaut di web.

| No | Fasilitas (`nama_fasilitas`) | Lokasi | Nama peralatan di Odoo | Kategori | Hasil pratinjau | Dibuat di Odoo | Tertaut |
|---|---|---|---|---|---|---|---|
| 1 | AC | Kamar 01 | AC Kamar 01 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 2 | Kasur | Kamar 01 | Kasur Kamar 01 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 3 | AC | Kamar 02 | AC Kamar 02 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 4 | Kasur | Kamar 02 | Kasur Kamar 02 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 5 | AC | Kamar 03 | AC Kamar 03 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 6 | Kasur | Kamar 03 | Kasur Kamar 03 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 7 | AC | Kamar 04 | AC Kamar 04 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 8 | Kasur | Kamar 04 | Kasur Kamar 04 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 9 | AC | Kamar 05 | AC Kamar 05 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 10 | Kasur | Kamar 05 | Kasur Kamar 05 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 11 | AC | Kamar 06 | AC Kamar 06 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 12 | Kasur | Kamar 06 | Kasur Kamar 06 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 13 | AC | Kamar 07 | AC Kamar 07 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 14 | Kasur | Kamar 07 | Kasur Kamar 07 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 15 | AC | Kamar 08 | AC Kamar 08 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 16 | Kasur | Kamar 08 | Kasur Kamar 08 | Fasilitas Kamar | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 17 | Mesin cuci | Area Bersama | Mesin cuci Area Bersama | Fasilitas Area Bersama | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 18 | Dapur bersama | Area Bersama | Dapur bersama Area Bersama | Fasilitas Area Bersama | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |
| 19 | Pompa air | Area Bersama | Pompa air Area Bersama | Fasilitas Area Bersama | [BELUM DICEK DI INSTANCE] | ☐ | ☐ |

Dikonfirmasi pengelola: [nama], [tanggal]

### Bila daftar berubah

1. Setelah pengelola mengonfirmasi daftar, tambahkan fasilitas baru di web dan perbarui checklist. Bila format nama pada daftar acuan berbeda dari hasil perintah, berhenti dan laporkan; jangan ubah format di prompt ini.
2. Ikuti [panduan F-28](odoo.md#63-aset-dan-pemeliharaan-f-28): periksa Odoo lokal dan cadangkan basis data Odoo serta web. Buat peralatan di Odoo sesuai nama dan kategori pada checklist.
3. Jalankan `php artisan erp:cocokkan-peralatan`, isi **Hasil pratinjau**, lalu jalankan `php artisan erp:cocokkan-peralatan --simpan` setelah fasilitas baru semuanya `cocok`. Jalankan pratinjau lagi dan centang **Tertaut** setelah hasilnya `sudah tertaut` ke peralatan yang benar. Centang **Dibuat di Odoo** hanya setelah peralatan dipastikan ada.
