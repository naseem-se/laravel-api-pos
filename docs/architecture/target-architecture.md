# Target architecture

## Decision summary

| Question | Choice | Why | Rejected |
|---|---|---|---|
| Overall shape | Keep the Laravel modular monolith and React app | Already well layered; one thing to install and back up | Microservices, rewrite |
| Database | Keep MySQL/MariaDB | Enough for ten years of one restaurant's data | PostgreSQL |
| Single restaurant | Remove tenancy fully, in two releases | Leaves no hidden filter that can fail (the cause of C2) | Keeping `restaurant_id` everywhere with a fixed value |
| Locations | Keep the table, create one default, hide the screen while only one exists | Protects existing data and removes the setup blocker | Dropping `branch_id` from all history |
| Live updates | Poll the open orders every 4 seconds | Works without internet and adds no service | Pusher (cloud), removed in 1.8; Reverb (one more process), possible later if 4 s is too slow |
| Queue and cache | Database driver, as now | No Redis needed | Redis |
| Printing | Browser printing as default | It is what works today | Two parallel printer systems; decide on the unused one in P1 |
| Payments | Separate `payments` table | Needed for split, partial, refund and reconciliation | More columns on `orders` |
| Permissions | Spatie permissions, already installed | No new dependency | Custom system |

## Modules

Existing folders and service pattern stay.

| Module | Services | Owns |
|---|---|---|
| Sales | Order, Payment (new) | orders, items, payments |
| Floor | Table | tables |
| Kitchen | Order status, stations | stations |
| Menu | Menu | categories, items, options, combos, serving times, bulk changes |
| Stock | Inventory, Purchasing | stock, movements, recipes, suppliers, purchases |
| Money | Expense, Shift (new) | expenses, shifts, cash movements |
| Reports | Reports, Dashboard | read only |
| Admin | Auth, Staff, Settings, Audit (new) | users, settings, audit log |

Rules: controllers validate and delegate; only the owning service writes its tables; every money or stock change runs in one transaction that **locks the row first, then checks its status**.

## Order and payment flow

Kitchen progress and payment become independent, so both pay-first counters and pay-later tables work.

- Kitchen status: `pending -> preparing -> ready -> served -> completed`, or `cancelled`.
- Payment status: `unpaid`, `part_paid`, `paid`, `refunded`, worked out from the `payments` rows.
- An order closes when it is served **and** fully paid. The table is then freed.
- A paid order is never edited or cancelled. It is refunded, in full or part, by someone with permission and with a reason.
- Cancelling before preparation returns stock. Cancelling after it records the ingredients as wastage.
- Stock is deducted when the order is placed, as now. The brief suggests deducting at completion, but deducting at placement is what prevents selling the same last portion twice.

## Roles

The list lives in `app/Support/Permissions.php`. Routes and services check it, and the signed-in user's answer carries it to the screens. `RoleGridTest` holds its own copy of this table and tries every protected address as every role.

| Action | Owner | Manager | Cashier | Waiter | Kitchen |
|---|:-:|:-:|:-:|:-:|:-:|
| Take, hold and edit orders, move, join and reserve tables, split and merge bills, print the bill | yes | yes | yes | yes | no |
| Take payment | yes | yes | yes | no | no |
| Discount | any | up to limit | up to limit | no | no |
| Cancel before preparing | yes | yes | yes | no | no |
| Cancel after preparing, refund | yes | yes | no | no | no |
| Mark preparing and ready | yes | yes | yes | no | yes |
| Mark served | yes | yes | yes | yes | yes |
| Kitchen display | yes | yes | no | no | yes |
| Own cash drawer | yes | yes | yes | no | no |
| See and close every drawer | yes | yes | no | no | no |
| Mark an item sold out | yes | yes | yes | no | no |
| Menu and tables | yes | yes | no | no | no |
| Stock, purchases, expenses | yes | yes | no | no | no |
| Reports and sales figures | yes | yes | own drawer | no | no |
| Staff, settings, locations, printers, audit log | yes | no | no | no | no |

Two rows differ from the first plan. Cashiers keep "preparing" and "ready", because they use them today and a counter without a kitchen screen needs them. "Served" is open to all, because a waiter hands over the food.

## Installation

One server runs the app, MySQL and the scheduler, either on a PC in the restaurant or hosted. The scheduler handles nightly backup. Repeating expenses are entered when expenses or reports are opened, so they do not depend on it. The frontend is served by Laravel from the same address, which removes cross-origin setup and the separate Vercel deployment. Built in task 4.5: see `../deployment/installation.md`.
