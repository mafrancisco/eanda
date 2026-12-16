# Backups and restore

## What runs

| What                  | Detail                                                                                                    |
| --------------------- | --------------------------------------------------------------------------------------------------------- |
| Script                | `scripts/server/eanda-backup.sh`, installed on the server as `/usr/local/sbin/eanda-backup`               |
| Schedule              | `/etc/cron.d/eanda-backup`, every day at 19:00 UTC (03:00 in Manila, when the shop is closed)             |
| Saved                 | The MySQL database (with routines and triggers) and `storage/app` (logos, photos)                         |
| Where                 | `/home/ubuntu/backups` on the server. Folder mode 700, files mode 600                                     |
| Kept                  | Every nightly backup for 14 days, Sunday backups for 8 weeks, hand-made `eanda-pre-*` dumps for 30 days   |
| Result of the last run | `/home/ubuntu/backups/last-backup.status`. It starts with `OK`, `WARN-DISK-nn%` or `FAILED`              |
| Log                   | `/home/ubuntu/backups/backup.log`, rotated weekly                                                         |

A dump is only accepted if it is a valid archive and ends with mysqldump's "Dump completed" line.
A failed run writes `FAILED` to the status file and leaves no half-written file behind.

## Check it (do this after every deploy, and weekly)

```
ssh <server> cat /home/ubuntu/backups/last-backup.status
```

The date in that line should be within the last 24 hours. `WARN-DISK` means the disk is 85% full.
There is no email or alert yet, so nobody is told if a backup fails. Look at the status.

## What this does not cover

These backups sit on the same server and disk as the live data. They protect against mistakes,
a bad deploy or a corrupted table. They do not protect against losing the server or its disk.
**An off-server copy is still needed.** Options, best first:

1. A private S3 bucket with its own limited IAM user, copied nightly with the AWS CLI.
2. A nightly `rsync` pull to another machine.

Also keep the application key (`APP_KEY` in the server's `.env`) in a password manager. The device
passcodes in the database are encrypted with it and cannot be read without it. It is deliberately
not part of the automated backup.

## Run a backup by hand

```
BACKUP_DIR=/home/ubuntu/backups /usr/local/sbin/eanda-backup
```

Before a deploy that changes the database, make a named dump instead, so it is kept for 30 days:

```
mysqldump ... | gzip > ~/backups/eanda-pre-<what>-$(date +%Y%m%d-%H%M%S).sql.gz
```

## Restore drill (proves a backup works)

```
sudo /usr/local/sbin/eanda-restore-test            # newest backup
sudo /usr/local/sbin/eanda-restore-test <file>     # a specific one
```

It loads the backup into a scratch database `eanda_restore_test`, compares table, trigger and row
counts with the live database, prints `RESTORE TEST PASSED` or fails, and drops the scratch database.
It never touches live data. Run it after changing the backup script and at least once a month.

## Restore for real

Only after deciding the live data is wrong. This replaces everything in the database.

1. Put the app in maintenance mode: `sudo -u www-data php artisan down`
2. Take a fresh dump of the current state, in case the restore is the wrong move.
3. Pick the backup: `ls -lt ~/backups/eanda-db-*.sql.gz`
4. Restore it:
   ```
   zcat ~/backups/eanda-db-<stamp>.sql.gz | sudo mysql eanda
   ```
   The dump drops and recreates each table, so nothing needs clearing first.
5. Restore the uploaded files if they were lost:
   `tar -xzf ~/backups/eanda-files-<stamp>.tar.gz -C /var/www/eanda/storage/app`
   then `sudo chown -R ubuntu:www-data /var/www/eanda/storage/app`
6. Rebuild caches and bring the site back:
   `sudo -u www-data php artisan optimize:clear && sudo -u www-data php artisan config:cache && sudo -u www-data php artisan up`
7. Check the stock ledger: `sudo -u www-data php artisan inventory:reconcile`
   and the audit chain: `sudo -u www-data php artisan audit:verify`

Anything entered after the backup was taken is gone. Tell the shop what time the data goes back to.
