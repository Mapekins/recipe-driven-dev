#!/bin/sh
set -e
cd /app

# Ensure .env exists with generated key and correct DB settings baked in at build/runtime
if [ ! -f .env ]; then
  cp .env.example .env
fi

# Wait for MySQL to be ready (use PHP PDO — the MariaDB client rejects MySQL 8.4's self-signed cert)
echo "Waiting for database..."
for i in $(seq 1 60); do
  if php -r 'try { new PDO("mysql:host=db;port=3306;dbname=".(getenv("DB_DATABASE")?:"laravel"), getenv("DB_USERNAME")?:"laravel", getenv("DB_PASSWORD")?:"laravel"); exit(0); } catch (Exception $e) { exit(1); }' 2>/dev/null; then
    echo "Database is ready"
    break
  fi
  echo "Database not ready yet ($i/60)"
  sleep 2
done

if [ ! -f vendor/autoload.php ]; then
  composer install --no-interaction --prefer-dist --optimize-autoloader
fi

if ! grep -q "^APP_KEY=base64:" .env; then
  php artisan key:generate --force
fi

php artisan migrate --force
php artisan db:seed --force
php artisan storage:link || true

exec php artisan serve --host=0.0.0.0 --port=8000
