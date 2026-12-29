#!/bin/sh
set -e
cd /app

# Ensure .env exists with generated key and correct DB settings baked in at build/runtime
if [ ! -f .env ]; then
  cp .env.example .env
fi

# Wait for MySQL to be ready (use PHP PDO — the MariaDB client rejects MySQL 8.4's self-signed cert)
# A bare connect can succeed against MySQL's temporary init server, which then
# stops and restarts; require a real query so we only proceed on the final server.
echo "Waiting for database..."
for i in $(seq 1 90); do
  if php -r 'try { $p = new PDO("mysql:host=db;port=3306;dbname=".(getenv("DB_DATABASE")?:"laravel"), getenv("DB_USERNAME")?:"laravel", getenv("DB_PASSWORD")?:"laravel"); $p->query("SELECT 1"); exit(0); } catch (Exception $e) { exit(1); }' 2>/dev/null; then
    echo "Database is ready"
    break
  fi
  echo "Database not ready yet ($i/90)"
  sleep 2
done

if [ ! -f vendor/autoload.php ]; then
  composer install --no-interaction --prefer-dist --optimize-autoloader
fi

if ! grep -q "^APP_KEY=base64:" .env; then
  php artisan key:generate --force
fi

# Migrate + seed, retrying until the seeded admin actually exists. On a cold
# start the DB connection can briefly land on MySQL's temporary init server,
# which would silently lose the seed; verify instead of trusting exit codes.
for attempt in 1 2 3 4 5; do
  php artisan migrate --force
  php artisan db:seed --force
  if php artisan tinker --execute="echo App\Models\User::where('email', 'admin@example.lv')->exists() ? 'yes' : 'no';" 2>/dev/null | grep -q '^yes'; then
    echo "Database migrated and seeded"
    break
  fi
  echo "Seed not visible yet (attempt $attempt/5), retrying..."
  sleep 3
done
php artisan storage:link || true

exec php artisan serve --host=0.0.0.0 --port=8000
