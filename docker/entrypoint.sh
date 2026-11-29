#!/bin/sh
set -e

echo "[entrypoint] Menunggu koneksi database MySQL siap..."

until php -r '
    $host = getenv("DB_HOST") ?: "db";
    $port = getenv("DB_PORT") ?: "3306";
    $db   = getenv("DB_DATABASE") ?: "";
    $user = getenv("DB_USERNAME") ?: "";
    $pass = getenv("DB_PASSWORD") ?: "";
    try {
        new PDO("mysql:host={$host};port={$port};dbname={$db}", $user, $pass, [
            PDO::ATTR_TIMEOUT => 2,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        exit(0);
    } catch (Throwable $e) {
        exit(1);
    }
' 2>/dev/null; do
    echo "[entrypoint] Database belum siap menerima koneksi, mencoba lagi dalam 3 detik..."
    sleep 3
done

cd /var/www/html

echo "[entrypoint] Menjalankan migrasi database..."
php artisan migrate --force --no-interaction

# Buat symlink public/storage -> storage/app/public
php artisan storage:link --force >/dev/null 2>&1 || true

# Sinkronkan aset public (termasuk public/build Vite) ke shared volume Nginx
if [ -d /var/www/public-assets ]; then
    echo "[entrypoint] Menyinkronkan aset public ke volume Nginx..."
    find /var/www/public-assets -mindepth 1 -delete
    cp -a /var/www/html/public/. /var/www/public-assets/
fi

# Optimasi cache konfigurasi, route, view, dan event
php artisan optimize

# Pastikan permission folder writable aman
chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache
chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache

echo "[entrypoint] Selesai. Menjalankan: $*"

exec "$@"