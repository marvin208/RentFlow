# RentFlow setup guide

## 1. Install prerequisites

On Windows, install XAMPP, PHP 8.2 or newer, Composer, and a supported Node.js LTS release. Enable the PHP extensions used by Laravel and the application, including `intl`, `pdo_mysql`, `openssl`, `mbstring`, `fileinfo`, `curl`, `xml`, `ctype`, `bcmath`, and `zip`. Check the CLI PHP configuration with:

```powershell
php --ini
php -m | findstr /I intl
composer --version
node --version
npm --version
```

The PHP CLI and Apache should use the intended XAMPP `php.ini`.

## 2. Start MySQL and prepare the database

Start MySQL/MariaDB from the XAMPP Control Panel. Create the database `rentflow_db` with `utf8mb4` collation in phpMyAdmin or the MySQL client. If a database export is available, import it before running migrations. Do not use `migrate:fresh`, rollback, reset, or `db:wipe` on an existing database.

For a SQL export, the XAMPP client can be used from PowerShell through `cmd.exe`:

```powershell
& $env:ComSpec /c '"C:\xampp\mysql\bin\mysql.exe" -u root -p rentflow_db < "C:\path\to\authorized-rentflow-export.sql"'
```

Enter the local MySQL password when prompted. If the project database is not being imported, `php artisan migrate` creates the schema in the empty database; it does not create default login accounts.

## 3. Configure the Laravel API

From `backend`, copy the example environment file only if `.env` does not already exist. Keep existing keys and credentials; do not overwrite a working `.env`.

```powershell
Set-Location C:\xampp\htdocs\RentFlow\backend
if (-not (Test-Path .env)) { Copy-Item .env.example .env }
composer install
# On a new installation only; do not replace an existing APP_KEY.
php artisan key:generate
```

Edit `backend/.env` locally: set `APP_URL=http://127.0.0.1:8000`, `FRONTEND_URL=http://127.0.0.1:5173`, `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, `DB_PORT=3306`, `DB_DATABASE=rentflow_db`, and the local MySQL username/password. Configure mail with `MAIL_MAILER=log` for development. Do not place credentials in source files or commit `.env`.

After importing an existing database, apply only pending migrations:

```powershell
php artisan migrate
```

`DatabaseSeeder` registers the permission catalog; it does not create default administrator, landlord, or tenant accounts. Obtain an authorized administrator account through the system owner.

## 4. Install and start the frontend

```powershell
Set-Location C:\xampp\htdocs\RentFlow\frontend
npm install
npm run dev
```

In another terminal:

```powershell
Set-Location C:\xampp\htdocs\RentFlow\backend
php artisan serve --host=127.0.0.1 --port=8000
```

Open `http://127.0.0.1:5173`. All roles use `/login`; `/admin/login` redirects to that unified login. The Vite proxy expects the Laravel API on port 8000.

## 5. Scheduler and tests

The inactivity job is scheduled at 00:05 Asia/Manila. Configure Laravel's scheduler to invoke `php artisan schedule:run` every minute in the deployment environment. For a controlled manual run, use `php artisan rentflow:landlords:update-inactivity`. Automatic deactivation is disabled by default; do not enable it for tests involving real accounts.

Run backend tests from `backend` and frontend checks from `frontend`:

```powershell
Set-Location C:\xampp\htdocs\RentFlow\backend
php artisan test

Set-Location C:\xampp\htdocs\RentFlow\frontend
npm run lint
npm run build
```

The backend test suite uses SQLite in-memory as configured in `phpunit.xml`; it does not target `rentflow_db`.

## Troubleshooting

- **`Could not open input file: artisan`** — change to `C:\xampp\htdocs\RentFlow\backend` before running Artisan commands.
- **MySQL is not running / connection refused** — start MySQL in XAMPP, confirm its port in the Control Panel, and match `DB_HOST`/`DB_PORT` in `.env` (prefer `127.0.0.1` for TCP).
- **Port already in use** — identify the process listening on the port or choose another free API port. If Laravel moves from 8000, update the `/api` and `/sanctum` proxy targets in `frontend/vite.config.js` to match.
- **`intl` extension missing** — enable `extension=intl` in the CLI PHP `php.ini` shown by `php --ini`, restart terminals/Apache as applicable, and confirm `php -m` lists `intl`.
- **Backup client not found** — set `MYSQLDUMP_PATH` and `MYSQL_PATH` in the local `.env` to the installed `mysqldump.exe` and `mysql.exe` paths, then refresh Laravel configuration with `php artisan config:clear`.
- **Backup login/socket errors (for example MySQL 1045 or Windows socket error 10106)** — verify MySQL is running, database credentials and port are correct, use TCP with `DB_HOST=127.0.0.1`, and confirm the configured client paths. Do not test a restore against `rentflow_db`; use a separate disposable database only when explicitly authorized.
