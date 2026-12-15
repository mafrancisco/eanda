# Technical Decisions and Open Questions

## Decisions (proposed, pending review)

| ID  | Decision                                                   | Alternatives considered        | Reason                                                                             |
| --- | ---------------------------------------------------------- | ------------------------------ | ---------------------------------------------------------------------------------- |
| D1  | Laravel 13, Inertia 3, Spatie Permission 8                 | Laravel 12                     | Current stable. Required packages declare support.                                 |
| D2  | Single database, `organization_id` column tenancy          | Database per tenant            | Simpler operations. Adequate for SaaS growth to many small tenants.                |
| D3  | Roles organization-wide, branch access via pivot           | Spatie Teams per branch        | Matches the brief. Per-branch roles are listed as Q2.                              |
| D4  | Append-only ledgers enforced by service and MySQL triggers | Application-only enforcement   | Rule 15 asks for immutability. DB-level protection survives app bugs.              |
| D5  | Moving average costing                                     | FIFO                           | Enough for accurate profit on parts. FIFO needs cost layers. Could be added later. |
| D6  | Repair job owns one transaction                            | Separate repair billing tables | One payment trail, one receipt path, simpler reporting.                            |
| D7  | Decimal money with bcmath                                  | Integer centavos               | Matches MySQL DECIMAL and Laravel casts. Value object prevents floats.             |
| D8  | Chart.js                                                   | ApexCharts                     | Smaller, easier theming.                                                           |
| D9  | HTML print templates                                       | Printer drivers/ESC-POS        | No client software. ESC-POS can be added later.                                    |
| D10 | Enums stored as VARCHAR                                    | MySQL ENUM                     | Adding values needs no migration.                                                  |
| D11 | Database queue/session/cache first                         | Redis                          | No extra infrastructure.                                                           |
| D12 | TypeScript in Vue                                          | Plain JS                       | Safer refactors across Inertia props.                                              |

## Open questions (answer or accept my default)

| ID  | Question                                                                                                                              | My default if unanswered                                                          |
| --- | ------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------- |
| Q1  | Is "Super Administrator" a platform-level account above organizations (SaaS operator), or the top admin inside this business?         | Inside this business (A3). Platform-level console deferred.                       |
| Q2  | Can one user hold different roles in different branches (e.g. Cashier at A, Manager at B)?                                            | No. One role set across assigned branches (A1).                                   |
| Q3  | Tax: is the shop VAT-registered (12%)? Are prices tax-inclusive or exclusive?                                                         | Tax rate configurable, default 0%, prices inclusive.                              |
| Q4  | Receipt hardware: 58 mm or 80 mm thermal printers, or A4 only? Barcode scanner model?                                                 | Support 58, 80 and A4 by CSS. Scanner as keyboard input.                          |
| Q5  | Should walk-in (no customer) sales allow partial payment?                                                                             | No. Partial payment requires a customer.                                          |
| Q6  | Should the shop stock serial/IMEI-tracked items (whole phones for sale)?                                                              | No. Quantity-based only.                                                          |
| Q7  | Can a repair be billed before parts arrive, and do you want customer approval to be recorded as a typed note, or a signature capture? | Typed note with timestamp. Signature is a later add-on.                           |
| Q8  | Inventory transfer approval: approved by the source branch manager, the destination manager, or an owner?                             | Source branch manager or owner.                                                   |
| Q9  | Where will this be hosted (shared hosting, VPS, cloud)? Is Redis available?                                                           | Linux VPS, MySQL 8, no Redis.                                                     |
| Q10 | Retention policy for device passcodes and customer data under the Philippine Data Privacy Act?                                        | Passcode cleared on release or cancellation. Other data kept until owner decides. |
| Q11 | Any existing data to import (customers, products, stock)?                                                                             | None. Start fresh with seeders.                                                   |
| Q12 | Which Node version should I use? Installed is Node 25 (non-LTS).                                                                      | Switch to Node 22 or 24 LTS through nvm if available.                             |

| Q13 | Should warranty lookup find warranties issued at other branches? | Assumed no. Lookup follows the user's branch access like every other record. Owner and Super Admin see all branches. Change if customers should be served across branches. |
