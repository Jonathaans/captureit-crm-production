# Koreksi manual status dan kondisi asset

Buka **Inventory → Assets → Edit**, pilih **Status** dan **Condition**, isi
**Alasan perubahan status / kondisi**, lalu **Save Changes**. Form memakai
kontrol HTML biasa dan tidak bergantung pada JavaScript. Status tetap memakai
nilai lifecycle yang dikenali sistem; input bebas di luar daftar ditolak.

## Pilihan dan hubungan operasional

| Pilihan status | Kondisi | Dampak |
| --- | --- | --- |
| Available | Good / Fair | Asset masuk hitungan tersedia dan dapat dialokasikan lagi jika tidak ada alokasi aktif |
| Damaged | Damaged | Asset keluar dari hitungan tersedia dan tampil sebagai kerusakan pada Inventory Alerts |
| Missing | Good / Fair / Damaged | Asset tercatat hilang; kondisi fisik terakhir tetap dapat disimpan |
| Maintenance | Good / Fair / Damaged | Catatan maintenance aktif dibuat bila belum ada; catatan lama tidak dihapus |
| Retired | Damaged | Asset tidak tersedia; maintenance aktif, bila ada, ditutup sebagai retired |

**Allocated, Picked, Out, dan Return Pending** mengikuti alokasi Surat Jalan.
Asset yang masih memiliki alokasi aktif tidak dapat dibuat Available, Damaged,
Missing, Maintenance, atau Retired melalui koreksi manual. Kondisinya harus
mengikuti hasil return. Halaman menampilkan nomor/tautan Surat Jalan dan menonaktifkan
pilihan yang bertentangan. Metadata tetap dapat disimpan tanpa mengubah lifecycle.

Jika status asset tidak cocok dengan satu alokasi aktif yang ada, editor dapat
menyinkronkan status asset tepat ke status alokasi tersebut. Editor tidak
membuat atau mengubah alokasi maupun menerbitkan Surat Jalan. Alokasi aktif ganda
ditolak untuk ditinjau melalui dokumen terkait. Status operasional tanpa alokasi
aktif tidak dapat dibuat baru, tetapi status legacy yang terlanjur tidak terkait
boleh dikoreksi ke salah satu status manual dengan alasan yang jelas.

## Maintenance dan hak akses

- Hak **Edit Inventory Asset** tetap diperlukan untuk menyimpan asset.
- Memilih Maintenance baru memerlukan **Start Maintenance**. Nomor MNT, alasan,
  waktu mulai, dan pengguna tersimpan; pekerjaan tersebut dapat dilanjutkan
  melalui modul Maintenance biasa.
- Mengubah Maintenance aktif menjadi Available memerlukan **Complete Repair**.
  Job menjadi completed dengan kondisi Good/Fair yang dipilih. Teknisi, biaya,
  waktu mulai, serta catatan sebelumnya dipertahankan; alasan koreksi ditambahkan.
- Memilih Retired memerlukan **Retire Asset**. Job aktif ditutup sebagai retired
  dan menyimpan alasan, waktu, serta petugas.
- Maintenance aktif tidak boleh ditinggalkan sebagai Damaged atau Missing tanpa
  penutupan yang sah. Jika ada lebih dari satu job aktif, koreksi ditolak sampai
  hubungan diperiksa. Satu job aktif dengan status asset yang tidak cocok boleh
  disinkronkan ke Maintenance dahulu, tanpa membuat job kedua; penyelesaian atau
  retirement mengikuti aturan job tersebut sesudahnya.
- Administrator dengan seluruh izin langsung dapat memakai fitur ini. Nama role
  tidak memberikan bypass terhadap izin.

Reaktivasi asset Retired melalui koreksi manual tidak menulis ulang catatan
retirement terdahulu. History tetap menunjukkan apa yang terjadi saat itu.

## Movement, ketersediaan, dan riwayat

Setiap perubahan status/kondisi menyimpan movement **Manual Asset Edit**
(`asset_adjustment`) dengan Asset Code, status sebelum/sesudah, kondisi
sebelum/sesudah dalam catatan, alasan, waktu, dan `performed_by` pengguna login.
Mengirim `performed_by` atau kepemilikan item/gudang dari browser tidak dapat
mengganti nilai yang ditetapkan server.

Sepuluh perubahan manual terakhir tampil pada halaman Edit Asset, dengan tautan
ke seluruh movement bila pengguna memiliki izinnya. Filter movement/reference
**Manual Asset Edit** juga tersedia. Catatan ditampilkan sebagai teks yang aman.
Penyelesaian/retirement maintenance tetap mencatat movement maintenance normal
selain catatan koreksi manual. Menyimpan lagi tanpa perubahan lifecycle tidak
menambah movement koreksi.

Dashboard, hitungan Available, daftar Assets, dan pilihan alokasi membaca status
asset terbaru. Inventory Alerts mengambil alasan koreksi kerusakan terbaru;
jika kemudian ada kerusakan pada return baru, alasan return baru menjadi rujukan.
Riwayat kondisi return pada Surat Jalan lama tidak ditulis ulang ketika kondisi
asset saat ini dikoreksi.

Asset serialized tidak menambah atau mengurangi `quantity_on_hand` consumable.
Item, gudang, lokasi, reservasi, pemakaian consumable, dan movement lama tetap
mengikuti hubungan yang tersimpan. Pemindahan gudang menggunakan workflow yang
sesuai, bukan form koreksi lifecycle ini.

Stock Opname tetap memakai snapshot. Finalize tidak melakukan auto-correction
jika status **atau kondisi** asset sudah berbeda dari snapshot, dan mencatat
perlunya rekonsiliasi. Dengan demikian form opname lama tidak menimpa kondisi
manual yang baru disimpan.

## Konsistensi penyimpanan

Form membawa fingerprint metadata, alokasi aktif, maintenance, dan versi movement.
Perubahan setelah form dibuka membuat penyimpanan ditolak dan pengguna diminta
memeriksa halaman terbaru, termasuk jika lifecycle sempat berubah lalu kembali
ke nilai awal pada detik yang sama. Klien lama yang hanya mengirim metadata
masih didukung; perubahan lifecycle wajib membawa fingerprint dan alasan.

Asset dikunci selama transaksi. Metadata, status/kondisi, job maintenance, dan
movement disimpan bersama. Jika validasi atau penulisan audit gagal, seluruh
perubahan dibatalkan. Writer maintenance memakai urutan kunci asset lalu job,
sama dengan koreksi manual.

## Deploy dan pengujian

Tidak ada migration, dependency, atau build frontend baru. Setelah merge,
update kode, jalankan `php artisan optimize:clear` sebagai pengguna aplikasi,
dan reload PHP-FPM. Untuk VPS yang digunakan:

```bash
cd /var/www/captureit-crm &&
git pull --ff-only origin main &&
runuser -u www-data -- php artisan optimize:clear &&
systemctl reload php8.3-fpm
```

Regression utama ada pada `tests/Unit/InventoryAssetEditTest.php`: form native,
movement/aktor, dashboard, kondisi saja, validasi pasangan status-kondisi,
relasi alokasi aktif/ganda, alur issue-return-reuse, history return, maintenance,
izin, stale form, rollback audit, alerts, serta konflik snapshot Stock Opname.
Pengujian database memakai SQLite in-memory; uji interaktif VPS dan konkurensi
MySQL live belum dilakukan.

Verifikasi perubahan ini: seluruh 636 unit test / 5.762 assertion lulus pada
PHP 8.3.31, dengan application key khusus pengujian dan batas memori 2 GB untuk
test PDF yang sudah ada. Pint, `php artisan view:cache`, dan `git diff --check`
lulus. Validator skills tetap gagal pada baseline karena `.github/skills` tidak
tersedia dalam repository.
