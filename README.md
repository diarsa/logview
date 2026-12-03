# diarsa/logview

Log viewer Laravel yang ringan dan cepat. UI-nya tidak perlu build step (Blade + Tailwind CDN + Alpine.js). File log berukuran GB dibaca **mundur per chunk** (`fseek`), jadi isi file tidak pernah dimuat utuh ke RAM.

- Pagination memakai cursor byte offset, dari entri terbaru ke yang lebih lama
- Mendukung log `single`, `daily`, dan sub-folder di dalam `storage/logs`
- Parser memecah setiap entri menjadi timestamp, env, level, message, context JSON, exception, dan stack trace (frame vendor bisa di-collapse)
- Filter level (dengan jumlah per level), pencarian sisi server dengan batas byte/waktu (tidak timeout), dan rentang tanggal
- Dark/light mode, word-wrap vs scroll horizontal, copy raw, JSON pretty-print, live tail
- Download (streaming), kosongkan (truncate), dan hapus file
- Gate `viewLogview`, aman dari path traversal (`realpath()`), dan masking data sensitif

## Struktur

```
logview/
├── composer.json
├── config/logview.php
├── routes/web.php
├── resources/views/index.blade.php
├── src/
│   ├── LogviewServiceProvider.php
│   ├── Http/Controllers/LogviewController.php
│   ├── Http/Middleware/Authorize.php
│   ├── Services/LogStreamReader.php     # backward chunk reader + perakit entri multi-baris
│   ├── Services/LogParser.php           # header, context, exception, frame
│   ├── Services/LogFileRepository.php   # daftar file + resolve path yang aman
│   ├── Services/LogStatsService.php     # hitung level secara inkremental + cache
│   └── Support/{LogFile,Masker}.php
└── tests/
```

## Instalasi

```bash
composer require diarsa/logview
php artisan vendor:publish --tag=logview-config   # opsional
```

Buka `/logview`. Secara default hanya environment `local` yang diizinkan. Untuk production, definisikan Gate seperti di Horizon:

```php
// app/Providers/AppServiceProvider.php -> boot()
Gate::define('viewLogview', fn ($user) => in_array($user->email, ['admin@example.com']));
```

## Endpoint JSON

| Method | URI | Keterangan |
|---|---|---|
| GET | `/logview/api/files` | daftar file |
| GET | `/logview/api/entries?file=&cursor=&per_page=&levels[]=&q=&from=&to=` | entri, terbaru lebih dulu |
| GET | `/logview/api/stats?file=` | jumlah per level (inkremental) |
| GET | `/logview/download?file=` | download streaming |
| POST | `/logview/api/files/clear` | truncate |
| DELETE | `/logview/api/files` | hapus |

Respons `entries` mengembalikan `meta.next_cursor`. Kalau `meta.partial = true`, budget scan pencarian habis dan UI akan menampilkan tombol "Continue searching".

## Pengujian lokal (Composer `path` repository)

1. Taruh package di samping aplikasi Laravel:
   ```
   ~/codes/logview      <- package ini
   ~/codes/my-app          <- aplikasi Laravel
   ```
2. Di `my-app/composer.json` tambahkan:
   ```json
   "repositories": [
       { "type": "path", "url": "../logview", "options": { "symlink": true } }
   ]
   ```
3. Install versi dev (dengan symlink, perubahan di package langsung terlihat):
   ```bash
   cd ~/codes/my-app
   composer require diarsa/logview:@dev
   ```
4. Buat data log contoh, lalu buka `http://my-app.test/logview`:
   ```bash
   php artisan tinker --execute="Log::info('hello', ['password' => 'x']); Log::error(new Exception('boom'));"
   ```
5. Uji dengan file besar (sekitar 1 GB):
   ```bash
   php -r '$f=fopen("storage/logs/huge.log","w");$b="";for($i=0;$i<5000;$i++)$b.="[2025-01-01 10:00:00] local.ERROR: boom $i\n#0 /app/vendor/x.php(1): y()\n#1 {main}\n";for($j=0;$j<10000;$j++)fwrite($f,$b);'
   ```
6. Jalankan test package:
   ```bash
   cd ~/codes/logview && composer install && composer test
   ```

## Publikasi

```bash
git init && git add . && git commit -m "Initial release"
git remote add origin git@github.com:diarsa/logview.git
git push -u origin main && git tag v1.0.0 && git push --tags
```

Setelah itu, submit URL repository di https://packagist.org/packages/submit dan aktifkan webhook GitHub agar Packagist auto-update.

> Catatan: Tailwind Play CDN cocok untuk tool internal seperti ini. Kalau CSP aplikasi ketat, izinkan `cdn.tailwindcss.com` dan `cdn.jsdelivr.net`, atau publish view-nya (`--tag=logview-views`) dan ganti aset dengan versi self-hosted.

## Lisensi

MIT
