# Zaventra Courier POS operating guide

## Sign in and use the counter

1. Use a staff account assigned to an active branch. The local demo accounts and setup are in [README](README.md).
2. Open **Courier POS**. Select the origin, destination, category and service. Enter the sender, receiver, parcel description and measured weight. The quote comes from the server. The estimate uses calendar days. Check the configured checklist before submitting.
3. Record cash, card or bank transfer after receiving the money. Use a reference when the method requires one. A zero or partial payment leaves an outstanding balance. A charge and its initial payment are committed together. After submission, open the invoice, waybill, receipt or label from the resulting booking.
4. Use **Counter sales** to find the sale by AWB, invoice or sender. On the sale page, record further payments against the same balance. Administrators and authorized branch finance staff can reverse individual payments with a reason. Reversals add a separate entry and recalculate the balance.

## Scan and transfer parcels

1. In **Parcel inventory**, choose **Dispatch transfer** and the destination. Put the cursor in the barcode field and scan the Code 128 label or type the AWB, then press Enter. Configure the USB scanner as a keyboard with an Enter suffix.
2. Sign in at the destination and use **Receive** on the same barcode. Each branch records its own movement. The report shows opening custody, inbound and outbound changes, closing custody, and parcels currently on hand. Damage and loss exceptions require an authorized supervisor and a note.
3. If a delivery PIN is needed, an authorized manager can open the shipment and issue a private delivery-code slip. Hand it privately to the authorized sender. Issuing a new code replaces the old one; the recipient provides the code to the assigned delivery agent. The code is not printed on public labels or exposed through tracking.

## Accounts and reporting

- All monetary amounts use **USDT only**. Existing numeric amounts are not converted or recalculated when currency metadata is normalized.
- **Purchases & accounts** supports suppliers, purchase records, partial supplier payments and paid operating expenses. Use one supplier bill record per reference. Do not enter a supplier payment again as an operating expense.
- At daily close, enter float and counted cash for the branch. Expected cash is float plus net receipts less cash paid out. Confirm the variance before closing; later postings for that branch must use a subsequent open day. The close captures recorded tenders and the responsible employee.
- **Courier reports** provides daily, monthly and custom periods. CSV and print use the chosen branch and dates. All financial totals are in USDT. Operating P&L uses posted revenue and expenses, excluding tax and payment transfers. Stock history before the opening import remains in the legacy shipment timeline.
- Administrators use **Counter settings** to configure allowed services, countries, branch-city destinations, rates, documents, taxes, payment method rules and print templates. Currency is fixed to USDT and is not editable. They use **Branch staff** to assign branches and access roles. Approved methods and rules should be supplied before client acceptance.

## Back up and restore

Back up the database, private logo storage under `storage/app/private`, and the application encryption key and environment configuration. Encrypt backup copies and restrict access. Keep the current source commit and lockfiles with each release. Retain the same application key when restoring so encrypted data and issued codes remain usable.

For local SQLite, run the application in maintenance or stop its development server before taking a plain file copy. For an online snapshot, use SQLite's backup API, which includes committed changes while the application is active. Restore backups into a new file and test using a separate `DB_DATABASE` path.

For MySQL, take a consistent dump with the client tools. Replace the placeholders with your own backup identity, server and database. Supply the password at the prompt. The restore target should be a separate empty database provisioned for verification.

```powershell
mysqldump --single-transaction --no-tablespaces --set-gtid-purged=OFF --host=127.0.0.1 --port=3306 --user=BACKUP_USER --password --result-file=zaventra-backup.sql ZAVENTRA_DATABASE
mysql --host=127.0.0.1 --port=3306 --user=RESTORE_USER --password ZAVENTRA_RESTORE
```

At the MySQL prompt, run `source zaventra-backup.sql`. Then point a private application instance at the restored schema. Verify `php artisan migrate:status`, sample shipment and invoice counts, net receipts and branch custody before considering the backup usable.

## Release preparation

The current build is for fictional local data. Commercial release requires the upstream license and copyright notice, security review, confirmed hardware compatibility, and the client's acceptance. Verify the official logo usage and business rules with the client. Configure the application URL, timezone, actual branch routes, currency precision, tax and invoice numbering, roles, refund authority, supplier approval and cash close policy.

For an approved release environment, provision a least-privilege MySQL database, set `APP_ENV=production` and `APP_DEBUG=false`, configure private storage and HTTPS, and restrict the web document root to `public`. Install locked PHP dependencies, build the locked assets, back up existing data, and run migrations in a private staging environment first. Use `php artisan pos:backfill-ledger` after upgrading older counter invoices. Use environment-specific secrets and never run the fictional demo seeders against a client database. Run the full tests and confirm restore, printer alignment, scanner suffix, shipping documents and permissions before authorizing a live pilot.

Original third-party attribution remains in [README](README.md). Visual reference for the local counter and print templates [Zaventra Holdings](https://www.zaventraholdings.com/).
