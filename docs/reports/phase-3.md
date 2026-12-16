# Phase 3 report: core business operations

Status: tasks 3.1 to 3.16 complete. Live at https://eanda.shop with demo data.

## Exit criterion

The roadmap asks that a repair can go Received to Released (without payments yet), with history, photos and printable orders.

Met in code and tests. Not yet confirmed by a person in a browser (see "Not verified").

- `Phase3ReviewTest` runs every status pair against the transition map.
- The demo seeder builds 37 repair jobs in every status through the real workflow actions, not by writing rows directly.
- Photo upload, status history and the service order printouts have their own tests.

## Completed features

| Area                | What works                                                                                                                                                                                                               |
| ------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Numbering           | `DocumentNumberService` issues numbers per branch and per day (for example `MNL-RJ-260115-0007`) from a locked sequence row. A rolled-back save gives the number back. A parallel-intake test covers concurrent issuing. |
| Customers           | Create, edit, search, duplicate warning, profile with repair and warranty history.                                                                                                                                       |
| Catalog             | Products and categories, device brands and models, compatibilities, service categories, services, packages. Stock is not included (Phase 4a).                                                                            |
| Repair intake       | Quick-add customer, device, problem, condition, accessories, photos, encrypted passcode. Intake stores snapshots of customer, branch and business details.                                                               |
| Status workflow     | Transition map in code, `ChangeRepairStatus` action, status history (append-only by trigger), role limits, release rules.                                                                                                |
| Assignment          | Technician assignment, My Jobs board, job list filters and search.                                                                                                                                                       |
| Diagnosis and cost  | Diagnosis, procedure notes, customer approval of the estimate, labor and additional charges.                                                                                                                             |
| Passcode            | Hidden by default. Reveal needs permission, is throttled and audited. Cleared on release or cancel.                                                                                                                      |
| Warranty            | Issued on release. Lookup, claim jobs, void, extend.                                                                                                                                                                     |
| Printables          | Service order and claim stub at 58 mm, 80 mm and A4, with a Code 39 barcode.                                                                                                                                             |
| Notifications       | Assigned, status change and ready-for-pickup notifications. Bell with 60 s polling, preferences page, customer notifier hook (no-op until SMS or email is chosen).                                                       |
| Added after Phase 3 | Login screen shows the business name and logo from Settings (session 4).                                                                                                                                                 |

## Size of the change since Phase 2

155 files changed, about 14,500 lines added. 72 PHP files in `app/`, 16 migrations and factories, 25 new Vue files, 19 new test files. 116 routes in total.

## Tests and checks (run in session 4)

- Pest: 346 passed, 3,057 assertions, about 50 s (after the session 4 job-edit work).
- Larastan level 7: no errors. Pint: clean. `vue-tsc`: clean. Frontend lint and format: clean.
- Tests added in the 3.15 review: route isolation across branches and organizations, login, role matrix, all status pairs, disguised uploads, parallel intake.

## Production deployment (done in session 4, ahead of the Phase 7 plan)

- Ubuntu 26.04 on AWS EC2 (about 900 MB RAM, 2 GB swap), nginx, PHP 8.5 FPM, MySQL 8.4, queue worker (systemd), scheduler (cron).
- HTTPS with Let's Encrypt on `eanda.shop`, auto-renewing. Elastic IP attached.
- Migrations ran on MySQL 8.4 including the append-only triggers.
- Deploys use `scripts/deploy.sh`, which builds on the Mac and syncs assets.
- The server holds the demo shop. Every demo password was replaced with one generated password.

## Not verified

- No person has clicked through the Phase 3 screens in a browser. Tests and the live site responding are the only evidence so far.
- No printout has been printed on a real thermal printer or A4 printer.
- No backups exist yet. The server has the only copy of the data (task 7.6).

## Open items for the owner: resolved in session 4

1. **Edit job details after intake (`repairs.update`):** built. A new permission `repairs.update` (Manager and up, Cashier before diagnosis, Technician on their own open jobs) and an "Edit job details" card on the job page. It changes problem, condition, physical damage, accessories, IMEI, serial number, color, due date and priority. Money, status, technician and passcode keep their own screens. Each change is audited with old and new values. 11 new tests.
2. **Q13:** answered "no". Warranty lookup stays limited to the user's branches.
3. **`repair_statuses` table:** dropped (migration `2026_12_16_000100`). Status labels and colors stay in the `RepairStatus` enum.

## Known limits (planned work, not defects)

- Repair parts do not touch stock until Phase 4a (task 4a.10).
- Down payment, balance and the release-on-payment rule need Phase 4b (task 4b.5). Charges are recorded on the job but nothing is paid through the app yet.
- Excel and PDF export packages are not installed. Notes from an earlier session say `composer require` crashed on PHP 8.5.0 with Composer 2.9.2. This was not rechecked. Check it before Phase 5.

## Next

After the owner's answers on the open items: Phase 4a (inventory, suppliers, purchase orders) or Phase 4b (POS, payments, cash drawer). Backups should come before either, since real data will start to accumulate.
