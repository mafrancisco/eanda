# Security checklist (Phase 6, task 6.7)

Reviewed 2026-12-23 against OWASP ASVS 4.0 level 1, with the level 2 items that matter for a shop handling money and customer data. "Test" names the automated check that guards the item. "Open" items are planned for Phase 7 or need the owner.

## Authentication and sessions (ASVS V2, V3)

| Item                                                                                                              | Status | Evidence                                                                                                |
| ----------------------------------------------------------------------------------------------------------------- | ------ | ------------------------------------------------------------------------------------------------------- |
| Passwords hashed with bcrypt                                                                                      | Done   | Laravel default, `BCRYPT_ROUNDS` 12 in production                                                       |
| Production passwords: at least 12 characters with mixed case, numbers and symbols, checked against breached lists | Done   | `AppServiceProvider` `Password::defaults()`                                                             |
| Sign-in throttled per username and IP (5 a minute), lockouts written to login history                             | Done   | Fortify pipeline. Test: `AuthenticationTest` "throttles after five failed attempts"                     |
| Sign-in throttled per IP across many usernames (password spraying)                                                | Open   | Add an nginx `limit_req` zone for `POST /login` (Phase 7, 7.4)                                          |
| Two-factor authentication available to every user                                                                 | Done   | Fortify, throttled 5 a minute                                                                           |
| Session cookie `secure`, `httponly`, `samesite=lax`                                                               | Done   | Checked on https://eanda.shop response headers                                                          |
| Sessions stored server-side, 2 hours idle lifetime                                                                | Done   | `SESSION_DRIVER=database`, `SESSION_LIFETIME=120`                                                       |
| A deactivated user is signed out on the next request                                                              | Done   | `EnsureUserIsActive`. Test: `AuthenticationTest` "signs out a user who is deactivated during a session" |
| First sign-in forces a password change for created accounts                                                       | Done   | `EnsurePasswordIsChanged`. Test: `ForcedPasswordChangeTest`                                             |
| Password changes and resets throttled                                                                             | Done   | `throttle:6,1` and `throttle:10,1` on the routes                                                        |

## Access control (ASVS V4)

| Item                                                                                                    | Status | Evidence                                                                   |
| ------------------------------------------------------------------------------------------------------- | ------ | -------------------------------------------------------------------------- |
| Every route except sign-in, password reset, the health check and the favicon requires login             | Done   | Test: `Phase3ReviewTest` "requires login on every route"                   |
| Records of another organization answer 404 on every route that takes a record (90 routes)               | Done   | Test: `IsolationTest`                                                      |
| Records of a branch the user cannot access answer 404 or 403 on every branch route (67 routes, 3 roles) | Done   | Test: `IsolationTest`                                                      |
| Lists never show another branch's or organization's documents                                           | Done   | Test: `IsolationTest` "never lists"                                        |
| Role defaults match the documented matrix, read from `docs/03`                                          | Done   | Test: `RoleMatrixTest`                                                     |
| Reports and dashboards follow the matrix; technicians see only their own jobs                           | Done   | Test: `ReportsTest`                                                        |
| Approvals need a second person's password where the rules say so (void, refund, discount over limit)    | Done   | `Reauthenticator`, 5 wrong tries lock for a minute. Test: `VoidRefundTest` |
| Fields a user must not set (organization, active flag, role, customer code) are ignored                 | Done   | Test: `SecurityTest`                                                       |
| Device passcodes encrypted, revealed only by permission, throttled, every reveal audited                | Done   | Test: `RepairPasscodeTest`                                                 |

## Input, output and injection (ASVS V5)

| Item                                                                                     | Status | Evidence                                                                                                            |
| ---------------------------------------------------------------------------------------- | ------ | ------------------------------------------------------------------------------------------------------------------- |
| All input validated by form requests or `validate()`                                     | Done   | Code review; report filters validated in `ReportFilters`                                                            |
| SQL built by the query builder with bindings; raw SQL only from literal strings          | Done   | Larastan literal-string rule, level 7                                                                               |
| Hostile input on every list and filter never causes a server error                       | Done   | Test: `SecurityTest` probes 60+ list pages with 8 payloads                                                          |
| Stored text escaped on screens and printouts                                             | Done   | Vue escaping, Blade `{{ }}`. Test: `SecurityTest`. Only server-made barcode SVG and the 2FA QR code are printed raw |
| Uploads: images only, re-encoded, size and dimension limits, stored outside the web root | Done   | Test: `Phase3ReviewTest` "rejects files that only pretend to be images"                                             |
| Exported files served only to the user who asked for them, deleted after 7 days          | Done   | Test: `ReportsTest`                                                                                                 |

## Browser protections (ASVS V14.4)

| Item                                                                                                                    | Status                | Evidence                                                                                |
| ----------------------------------------------------------------------------------------------------------------------- | --------------------- | --------------------------------------------------------------------------------------- |
| Content-Security-Policy: scripts only from the site or with a per-response nonce, no plugins, no framing by other sites | Done (new in Phase 6) | `SecurityHeaders`. Test: `SecurityTest`. Browser sweep of 126 views found no violations |
| HSTS, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`                              | Done                  | `SecurityHeaders`                                                                       |
| CSRF protection on every state-changing request                                                                         | Done                  | Laravel `PreventRequestForgery`; Inertia sends the XSRF token                           |
| nginx sends the security headers a second time, with a different HSTS value                                             | Open                  | Remove them from the nginx site config, keep the app's (Phase 7, 7.4)                   |
| nginx shows its version in the `Server` header                                                                          | Open                  | `server_tokens off` (Phase 7, 7.4)                                                      |

## Data, errors and operations (ASVS V7, V8, V9, V10)

| Item                                                         | Status                | Evidence                                            |
| ------------------------------------------------------------ | --------------------- | --------------------------------------------------- |
| HTTPS only; HTTP redirects to HTTPS                          | Done                  | Let's Encrypt; checked with curl                    |
| Debug off in production; errors show no stack traces         | Done                  | Checked a 404 on production                         |
| `.env`, `.git` and logs not reachable from the web           | Done                  | 403 and 404 on production                           |
| Secrets only in the server's `.env`, never in the repository | Done                  | `memory.local.md` is ignored by git                 |
| Audit trail append-only (database triggers) and hash-chained | Done                  | `audit:verify`. Test: `AuditTrailTest`              |
| Money and stock can be proven consistent at any time         | Done                  | `inventory:reconcile`, `cash:reconcile-check` (new) |
| Dependencies free of known advisories                        | Done                  | `composer audit` clean on 2026-12-22                |
| Report exports rate-limited (20 a minute per user)           | Done (new in Phase 6) | Route middleware                                    |
| Nightly database backups                                     | Done                  | `docs/operations/backups.md`                        |
| Backups copied off the server                                | Open                  | Needs a destination from the owner (Phase 7, 7.6)   |

## Sign-off

Every item marked Done is in place and, where a test is named, guarded by the suite. The open items are server configuration (nginx) and off-server backups, scheduled for Phase 7.
