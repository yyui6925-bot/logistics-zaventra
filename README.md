# Zaventra Holdings Courier POS

Laravel application for parcel booking, shipping quotes, labels, hub operations, and courier billing. The [user and operating guide](USER_GUIDE.md) covers checkout, custody, accounts, reports, backups and release requirements. See [development progress](DEVELOPMENT_PROGRESS.md) for verification and checkpoints, and the [private VPS deployment runbook](DEPLOYMENT.md) for production preparation and recovery.

## Run the local demo on Windows

Install PHP 8.5 with PDO SQLite and GD, Composer, and Node.js 22.12 or newer. Run these commands from this application directory in PowerShell.

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
New-Item -ItemType File database/database.sqlite
php artisan migrate
$env:DEMO_PASSWORD = [guid]::NewGuid().ToString('N')
php artisan db:seed --class=LocalDemoSeeder
npm.cmd ci
npm.cmd run build
php artisan serve --host=127.0.0.1 --port=8002
```

Create the environment and database files once per checkout. Open [local login](http://127.0.0.1:8002/login) and sign in as `admin@zaventra.test` using the password you set in the same PowerShell session. The demo also includes `north@zaventra.test`, `south@zaventra.test`, `rider@zaventra.test`, and `finance@zaventra.test`. Use Northport `10001` and Southwick `10002` for a sample shipment. Run `php artisan test` from a second terminal. For the opt-in MySQL concurrency test, configure a disposable `zaventra_verify` schema, set `DB_CONNECTION=mysql` and `RUN_COUNTER_CONCURRENCY=1`, then run the suite. The concurrency test recreates that specific schema.

The demo seeder requires a local or testing environment and a password of at least 16 characters. Use the demo seeder on an empty local database. Install and production configuration require separately provisioned accounts and current credentials.

For an existing local checkout, run `php artisan migrate` and then `php artisan pos:backfill-ledger`. See the guide for backup and restore steps.

## License and credits

The supplied README and Composer metadata declare MIT. The upstream license file and copyright notice are missing from the supplied copy. Commercial reuse and distribution remain pending verification of the original notice.

- **Development** [Attrix Technologies](https://www.attrixtech.com)
- **Marketing** [Infusionn Pvt. Ltd.](https://www.infusionn.in)

