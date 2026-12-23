# Phase 6 report: quality assurance

Status: tasks 6.1 to 6.9 complete, and this report is 6.10. Deployed to https://eanda.shop on 2026-12-23. After the deploy: both migrations ran, the 9 lock rows exist, all 10 triggers are present, `cash:reconcile-check`, `inventory:reconcile` and `audit:verify` pass, the Content-Security-Policy header is sent, and 20 signed-in views in headless Chrome showed no script errors or policy violations. The empty-chart scale (ticks read ₱1) was fixed in the same deploy.

## Exit criterion

The roadmap asks for this Phase 6 result: "All suites green. Security checklist signed off."

- **All suites green.** 760 tests pass (736 at the end of Phase 5). The suite now runs in parallel (`vendor/bin/pest --parallel --processes=4`) in about 75 seconds instead of about 4 minutes. The 16 concurrency tests passed five runs in a row after the last change.
- **Security checklist.** `docs/operations/security-checklist.md` lists every item with its evidence. All application items are done. Four server and operations items stay open for Phase 7: an nginx rate limit on sign-in by IP, duplicate headers and the version banner from nginx, and copying backups off the server.

## What each task checked

| Task                          | How                                                                                                                                                                                                           | Result                                                                                                           |
| ----------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------- |
| 6.1 Functional sweep          | Every page (about 80 GET routes) opened as each of the six demo roles on the seeded shop, plus the full feature suite                                                                                         | No server errors. One real bug found in the browser pass (see below)                                             |
| 6.2 Integrity on seeded data  | New command `cash:reconcile-check`, plus `inventory:reconcile`, `audit:verify` and a check of every transaction and drawer after three months of trading                                                      | All agree                                                                                                        |
| 6.3 Role matrix               | `RoleMatrixTest` reads the matrix in `docs/03` and compares every cell with the code                                                                                                                          | Code and doc agree. The doc was missing 8 permissions added in Phases 3 and 4; they are now documented           |
| 6.4 Isolation                 | `IsolationTest` calls all 90 record routes with another organization's records and all 67 branch routes with another branch's records, as three roles, and checks 60+ list pages for foreign document numbers | All 404 or 403, nothing listed. Controls confirm the same records open for their own staff                       |
| 6.5 Concurrency               | All races run five times; two new races between different actions                                                                                                                                             | Two deadlocks found and fixed (see below)                                                                        |
| 6.6 Inventory accuracy        | Ledger replay, plus: every movement points at a real document, every stock row is worth what its ledger says, every sold line took out exactly its quantity at the recorded cost                              | All hold on seeded data                                                                                          |
| 6.7 Security                  | Checklist, `SecurityTest` (CSP nonces, hostile input on every list, escaping, protected fields), production header and path checks                                                                            | Checklist signed off for the application. CSP added                                                              |
| 6.8 Screens, dark mode, print | Headless Chrome over 15 pages at 360, 768 and 1280 px in light and dark, and the six printouts. It records script errors, CSP violations and sideways scrolling                                               | No errors, no CSP violations, no sideways scrolling. Phone layouts of the dashboard and report filters tightened |
| 6.9 Performance               | The demo shop multiplied 20 times (about 29,500 sales, 49,000 lines, 30,000 payments, 50,000 stock movements in three months), every heavy page timed                                                         | Every report under 0.3 s, lists under 0.1 s, dashboard 0.43 s (0.84 s for a 90-day range). Two index fixes       |

## Found and fixed

1. **Deadlocks between a drawer close and sales, and between a transfer release and sales.** The new races found them. The audit log, document numbering, stock counts and drawer opening each locked an organizations, branches or users row as a mutex. Nearly every insert takes a shared lock on those rows through its foreign keys, so a second kind of action could form a lock cycle with a sale. They now lock rows in a new `locks` table that nothing references (`App\Support\Mutex`). Lock rows are created with their organization, branch or user, and a migration made them for existing records.
2. **Every receipt said REPRINT, including the first print.** The mark's CSS overrode its `hidden` attribute. Print pages now keep hidden elements hidden. The receipt test now checks the rule as well as the attribute.
3. **Dashboard queries read every transaction the business had.** MySQL chose the unique transaction-number index over the date index. The sales queries now name the date index, and a new index serves the outstanding-balance sums. The default dashboard went from 0.68 s to 0.43 s at 20 times demo volume; the outstanding balances report from 0.13 s to 0.04 s.
4. **The seeded shop sometimes had no outstanding balances**, depending on the day the seeder ran. One customer now always leaves a balance on the last working day.
5. **Phone layout.** The dashboard cards are now two per row, and the report filters a two-column grid with full-width dates; dates in report tables no longer wrap.

## Added

- **Content-Security-Policy.** Scripts run only from the site or with a nonce that changes on every response; no plugins; no framing by other sites. The three inline scripts carry the nonce, and the two inline print buttons became listeners.
- **`php artisan cash:reconcile-check`.** Checks every transaction against its payments, refunds, returns and lines; every drawer against its cash ledger; every cash payment, refund and expense for its drawer line; every repair job against its bill; every purchase order against its supplier payments and receipts. It only reads, one query per check, so it is safe to run on production. `--organization=` checks one business.
- **Rate limit on report exports**: 20 a minute per user.
- **`docs/operations/security-checklist.md`.**

## Decisions made while testing (change any you disagree with)

1. **The isolation tests accept 403 as well as 404** on branch routes for a role that has no access at all. A 404 hides that the record exists; a 403 only says the role cannot use that screen. Records of another organization always answer 404.
2. **Roles are shared by every organization.** Spatie Teams is off, as decided in Phase 1, so the role editor (Super Admin only) is not part of the isolation test.
3. **Index hints in two queries.** Naming an index ties the code to the schema. Both names are constants in `App\Reports\Metrics`, next to a comment saying why.
4. **The CSP allows inline styles.** Components set style attributes, and inline styles cannot run code.

## Size of the change since Phase 5

2 migrations (the locks table with lock rows for existing records, and the balance index), 1 command, 1 support class, 5 new test files with 23 tests: `RoleMatrixTest` (3), `IsolationTest` (3), `CashReconcileTest` (11), `SecurityTest` (4), `CrossActionConcurrencyTest` (2). `DemoSeederTest` gained the page crawl and the integrity and inventory checks.

## Not verified

- **Real devices.** The screen checks ran in headless Chrome at three widths. Nobody has used the system on an actual phone, tablet, receipt printer or barcode scanner.
- **The CSP in the production browser mix.** Chrome showed no violations on 126 views. Safari and Firefox were not tried.
- **Production performance.** Timings come from this Mac. The production server is much smaller, and its database is nearly empty after the clean start.

## Known limits (planned work, not defects)

- **Password spraying.** Sign-in is throttled per username and IP, not per IP across usernames. Phase 7 adds an nginx rate limit.
- **nginx duplicates the security headers** (with a different HSTS value) and shows its version. Phase 7 cleans up the site config.
- **Backups are not copied off the server.** Phase 7 needs a destination from the owner.

## Questions for the owner

1. Where should backups be copied each night (for example an S3 bucket, Google Drive, or another server)?
2. Can you try the system on the phone, tablet, receipt printer and scanner the shop will use, using `docs/operations/hardware-check.md`?

## Next

Deploy Phase 6 when you say so. The deploy runs two migrations; the first also creates the lock rows for every existing record. Then Phase 7 (deployment hardening and the guides).
