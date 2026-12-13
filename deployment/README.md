# Installation and upgrade (staging first)

Install the directory as `interface/modules/custom_modules/oe-module-faxsms` under OpenEMR 8.5. Use native Module Manager registration/SQL installation with the module disabled. Keep workers stopped and all queue writers quiesced during migration; back up database, source and cron configuration first. Review existing schema and historic direction classification before upgrading. Do not rerun historical classification SQL blindly on a direction-aware queue. Do not run legacy upstream duplicate cleanup. This migration does not delete records; duplicates or unknown directions require manual reconciliation.

From the installed module directory, as root:

```sh
sudo php deployment/migrate.php --check
sudo php deployment/migrate.php --prepare
sudo php deployment/migrate.php --migrate
sudo php deployment/migrate.php --check
```

The migration assumes native module tables already exist, uses default-site sqlconf.php, requires MariaDB and may take table locks. It is not transactional across DDL statements. Check the final index and failure table before enabling the module. Do not enable old workers or source with ambiguous Job ID lookups. Audit all other integrations that query the queue, including OCR and Interop.

## Workers

One OpenEMR installation per state directory; default site/shared etherFAX account only for inbound. Configure native encrypted credentials through the UI. Use the exact module directory as working directory. Replace the example hostname and path below. Create `/var/lib/openemr-fax-status` owned by www-data with mode 0700 (verify it is not a symlink and not shared with another installation).

```sh
sudo install -d -o www-data -g www-data -m 0700 /var/lib/openemr-fax-status
sudo -u www-data env OPENEMR_FAX_HOST=emr.example.org php enterprise_inbound_worker.php --dry-run
sudo -u www-data env OPENEMR_FAX_HOST=emr.example.org php enterprise_inbound_worker.php --apply
sudo -u www-data env OPENEMR_FAX_HOST=emr.example.org php enterprise_status_worker.php
```

After verifying actual PDF retrieval, acknowledgements, delivery status, GUI and failure history, install the following lines in a root-owned 0644 cron.d file (adjust the path):

```cron
OPENEMR_FAX_HOST=emr.example.org
* * * * * www-data cd /var/www/openemr/interface/modules/custom_modules/oe-module-faxsms && /usr/bin/timeout 55s /usr/bin/php -d xdebug.mode=off enterprise_inbound_worker.php --apply >> /var/lib/openemr-fax-status/inbound.log 2>&1
* * * * * www-data cd /var/www/openemr/interface/modules/custom_modules/oe-module-faxsms && /usr/bin/timeout 50s /usr/bin/php -d xdebug.mode=off enterprise_status_worker.php >> /var/lib/openemr-fax-status/worker.log 2>&1
```

Configure restricted log rotation. Do not publish logs. Workers use the local credential store, not environment variables containing vendor credentials.

## Patient Report

The patch in `patches/openemr-core` is based on the recorded commit. From the OpenEMR root run `git apply --check` on the patch before applying. Review the entire diff and apply only to matching source; do not overwrite unrelated core changes. Verify secure staging and cancel/send behavior using synthetic PDFs.

## Rollback

Stop both workers and disable the module. Restore reviewed source backups. Do not reinstate the legacy unique index or old ambiguous readers while inbound/outbound pairs exist. Preserve new fax records and failure history; reconcile with provider receipts before any database restore to prevent loss or duplication. No production data should be copied into this repository.
