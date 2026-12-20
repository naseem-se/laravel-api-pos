# Database architecture

This document first lists the database as it is (2026-12-20, update 000020), then the reasons behind it.

## The tables

MySQL or MariaDB, 50 tables. Every relation below is a foreign key. Amounts are decimals, never floats. Times are UTC.

| Part | Tables | Good to know |
|---|---|---|
| Restaurant | `restaurants` (one row, settings as JSON), `branches`, `users`, `roles`, `model_has_roles` | What a role may do is code, not data: `Permissions.php`. `permissions`, `role_has_permissions` and `model_has_permissions` stay empty |
| Floor | `tables` | `joined_to_id` points at the table whose bill it shares. `qr_token` is the guest code |
| Menu | `menu_categories`, `menu_items`, `menu_item_modifier_groups`, `menu_item_modifier_options`, `combo_items`, `stations` | A combo is a menu item with `combo_items` |
| Orders | `orders`, `order_items`, `order_item_modifiers`, `order_combos`, `order_status_histories`, `held_orders`, `guest_orders`, `counters` | Names, prices and costs are copied to the order, so later changes never touch old orders. `counters` holds the last order number |
| Money | `payments`, `shifts`, `cash_movements` | A shift is one cash drawer from open to close |
| Guests | `customers` | Deleting one empties the name on their orders |
| Stock | `inventory_items`, `inventory_transactions`, `menu_item_inventory` (recipes), `modifier_option_inventory` (recipes of options) | `current_stock` is always the sum of the transactions |
| Buying | `suppliers`, `purchases`, `purchase_items`, `purchase_deliveries`, `purchase_delivery_items`, `purchase_payments` | What is owed = what arrived - what went back - what was paid |
| Expenses | `expenses`, `expense_schedules` | Voided, never deleted |
| Record | `audit_logs` | Who changed what: prices, costs, discounts, cancels, refunds, staff, settings, passwords (without the password) |
| Framework | `personal_access_tokens`, `password_reset_tokens`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `sessions`, `migrations` | Nothing of the restaurant |
| Not used | `printers` | Left from an old version |

## Rules the database relies on

1. **An order is a sale when `closed_at` is filled.** That happens once: served and fully paid. Every report uses it.
2. **Rows in `payments` and `cash_movements` are never changed or deleted.** The models refuse it. A refund is a new row with a negative amount.
3. `orders.total_amount` = `subtotal_amount` + `tax_amount` - `discount_amount` + `delivery_fee`.
4. **Lock first, then check.** Every change of money or stock runs in one transaction that locks its row before reading the status.
5. `idempotency_key` is unique, so a request sent twice counts once.
6. A closed shift cannot be changed. `expected_cash` is saved at that moment.
7. The code names some indexes, so do not rename or drop them without searching the code: `orders_closed_at_status_index`, `orders_created_at_index`, `orders_customer_name_index`, `orders_status_index`, `stock_item_date_idx`.

Never change data by hand in the database. Totals are stored in several places that the app keeps equal. Use the app: a refund, a stock count, a void.

Columns that old data may lack: `order_items.cost` (before food cost), `payments.shift_id` (before shifts), `orders.payment_method` (kept, no longer used).

## Why it was built this way

The sections below are the plan this was built from, with what was done.

## New tables

| Table | Main columns | Purpose |
|---|---|---|
| `payments` | order_id, shift_id, user_id, method, amount (negative for a refund), tendered, refunded_sales, refunded_tax, reason, idempotency_key (unique per order), created_at | **Built.** Every movement of money on an order. Rows are never changed |
| `shifts` | user_id, opened_at, opening_cash, closed_at, closed_by_user_id, expected_cash, counted_cash, difference, notes | **Built.** Cashier sessions. Locked when closed |
| `held_orders` | user_id, branch_id, table_id, customer_name, customer_phone, notes, items (JSON), idempotency_key (unique per restaurant) | **Built.** Carts put aside before ordering. Removed when the order is placed |
| `cash_movements` | shift_id, user_id, type (`in`/`out`/`drop`), amount (negative when cash leaves), reason, idempotency_key (unique per shift) | **Built.** Cash not from sales. Rows are never changed |
| `audit_logs` | user_id, action, subject_type, subject_id, before, after, ip, created_at | Discounts, cancels, refunds, prices, costs, staff, settings |
| `combo_items`, `order_combos` | dish and quantity in a combo; the combo as sold, linked from `order_items` | **Built** (000015). The dishes are ordinary order lines that share the combo price |
| `stations` | name | **Built.** Kitchen stations, also linked from `menu_categories` and `menu_items` |
| `customers` | name, phone, phone_key (unique per restaurant), notes | **Built** (000016). `orders.customer_id` is optional and is emptied when the customer is deleted |
| `orders`, `held_orders` for delivery | order_type `delivery`, delivery_address, delivery_fee, rider_name (orders only) | **Built** (000017). `total_amount` = subtotal + tax - discount + delivery_fee. `subtotal_amount` is dishes only |

## Changed tables

| Table | Change |
|---|---|
| `orders` | Add `idempotency_key` (unique), `discount_reason`, `discounted_by_user_id`, `closed_at`, `is_priority`, `split_from_order_id`, `merged_into_order_id`. Drop `payment_method` after its data moves to `payments` |
| `guest_orders` | **Built** (000018). table_id, status (waiting, accepted, declined), customer_name, notes, items, lines, total_amount, idempotency_key (unique), order_id, handled_by_user_id, handled_at, decline_reason. Becomes an order only when staff accept it |
| `tables` | **Built** (000014). Add `reserved_for`, `area`, `pos_x`, `pos_y`, `joined_to_id`; status `cleaning` |
| `menu_items`, `menu_categories` | **Built** (000015). Add `serve_days`, `serve_from`, `serve_to`; empty means always |
| `order_item_modifiers` | Add `group_id`, `option_id`, nullable, so orders can be edited (H8) |
| `order_items` | Add `unit_cost` at time of sale, for true profit; `station_id`, `started_at` and `ready_at` (**built**; the dish's progress follows from the two times) |
| `inventory_transactions` | Use type `wastage` |
| All tables | **Built** (000020). `restaurant_id` and the `plans` table dropped |

Order-related foreign keys change from cascade to restrict, so financial records cannot be deleted through a parent.

## Indexes

| Table | Index | Used by |
|---|---|---|
| `orders` | (status, created_at) | Kitchen, open orders |
| `orders` | (table_id, status) | Table view, freeing a table (000014) |
| `payments` | (created_at, type), (shift_id) | Reports, shift close |
| `order_items` | (menu_item_id, order_id) | Product sales |
| `inventory_transactions` | (inventory_item_id, created_at) | Stock history |
| `inventory_transactions` | (created_at, type, inventory_item_id, reason, quantity_change, unit_cost) | Stock, waste and profit reports, read from the index alone (000013) |
| `audit_logs` | (subject_type, subject_id), (created_at) | Investigation |

## One definition of every figure

All reports and the dashboard use these, from one service. This fixes H6.

| Figure | Definition |
|---|---|
| Business day | Local timezone, with a configurable start hour (default 00:00) |
| Gross sales | Line totals before discount and tax, for orders closed in the period |
| Discounts | Discounts on those orders |
| Net sales | Gross sales - discounts - refunded sales (excluding tax) |
| Tax | Tax on those orders - tax refunded |
| Cost of goods | Ingredient cost saved at the time of sale |
| Gross profit | Net sales - cost of goods |
| Wastage | Stock recorded as wasted, and ingredients of orders cancelled after cooking started, at the cost of that moment. Stock-count and cash-drawer differences are shown but not taken off |
| Net profit | Gross profit - expenses - wastage |
| Cash collected | Payments - refunds by **payment date**. May differ from net sales, and the report says why |
| Average order | Net sales / closed orders |

Supplier purchases are not an expense in profit. They become cost when the ingredients are sold, which avoids counting them twice.
