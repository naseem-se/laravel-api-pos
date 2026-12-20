# API

The screens use this API for everything. Every address starts with `/api/v1`, for example `https://pos.example.com/api/v1/orders`. `GET /api/health` answers 200 when PHP runs. `GET /up` also checks the database and the backups.

## Rules for every request

- Send and receive JSON: `Accept: application/json`. Field names are `snake_case`.
- `POST /auth/login` gives a key. Send it as `Authorization: Bearer <key>`. It works for 7 days, and stops at once when the person signs out or the account is switched off.
- Amounts are decimals in the restaurant's currency, with at most two places. The server works out every price, tax and total itself. A price sent by a client is ignored.
- Times are UTC in ISO format. Dates without a time (`from`, `to`, `expense_date`) are days in the restaurant's timezone.

## Answers

```json
{ "success": true, "data": { "id": 1 } }
{ "success": false, "message": "This order has already been paid." }
```

Long lists come in pages: add `page` and `per_page` (at most 100), and read the page numbers in `meta` or `pagination`.

| Code | Meaning |
|---|---|
| 200, 201 | Done |
| 400 | A rule of the restaurant says no. `message` can be shown to people |
| 401 | Not signed in, or the key has ended |
| 403 | This role may not do it |
| 404 | Does not exist |
| 409 | Somebody else was first, or the thing is in use. Read it again |
| 422 | A field is wrong. `errors` names each one |
| 429 | Too many requests. Limits per minute: 600 a person, 5 sign-in attempts per account, 10 guest orders per table |
| 503 | The site is closed for an update, or `/up` found a problem |

## Sending something twice

Money and orders must not count double when the connection fails halfway. These requests take an `idempotency_key`: a random text, new for every new action and **the same when you try again**. The second time, the server answers with the first result and changes nothing. Adding an expense does not have one yet.

## Who may do what

The names in the column "Who" below stand for these roles. They live in `backend/app/Support/Permissions.php`, and `RoleGridTest` tries every address as every role.

| Name | Roles |
|---|---|
| `take_orders` | owner, manager, cashier, waiter |
| `take_payments` | owner, manager, cashier |
| `discount_any_amount` | owner |
| `serve_orders` | owner, manager, cashier, waiter, kitchen |
| `progress_orders` | owner, manager, cashier, kitchen |
| `use_kitchen_display` | owner, manager, kitchen |
| `cancel_new_orders` | owner, manager, cashier |
| `cancel_started_orders` | owner, manager |
| `refund_orders` | owner, manager |
| `oversee_drawers` | owner, manager |
| `mark_sold_out` | owner, manager, cashier |
| `manage_customers` | owner, manager |
| `manage_menu` | owner, manager |
| `manage_tables` | owner, manager |
| `manage_stock` | owner, manager |
| `view_reports` | owner, manager |
| `manage_staff` | owner |
| `manage_settings` | owner |

## All addresses

`*` means required. This list was made from the code on 2026-12-20. To see the present one: `php artisan route:list --path=api`. The exact rule for each field is in `backend/app/Http/Requests`, or in the controller for small ones.

### Signing in

| Address | Who | What | Fields |
|---|---|---|---|
| `GET /auth/setup` | open | Says whether the first set-up is still open |  |
| `POST /auth/setup` | open | Makes the restaurant and the owner. Works once | `restaurant_name`*, `owner_name`*, `email`*, `password`* |
| `POST /auth/login` | open | Gives a key (`token`) and the user with `permissions` | `email`*, `password`* |
| `POST /auth/forgot-password` | open | Mails a reset link. Same answer for unknown addresses | `email`* |
| `POST /auth/reset-password/{token}` | open | New password, signs out everywhere | `password`* |
| `POST /auth/logout` | signed in | Ends this key |  |
| `GET /auth/me` | signed in | The signed-in user |  |
| `PUT /auth/change-password` | signed in | Signs out the other devices | `current_password`*, `new_password`* |

### Orders and payments

| Address | Who | What | Fields |
|---|---|---|---|
| `GET /orders` | signed in | `status` takes several, with commas. `sort` is `oldest` or `kitchen` | `status`, `order_type`, `table_id`, `branch_id`, `per_page`, `search`, `customer_id`, `sort` |
| `GET /orders/{order}` | signed in | With dishes, payments and history |  |
| `POST /orders` | `take_orders` | Takes the ingredients off the stock | `idempotency_key`, `held_order_id`, `order_type`*, `table_id`, `branch_id`, `customer_name`, `customer_phone`, `delivery_address`, `delivery_fee`, `notes`, `items`* (each: `menu_item_id`*, `quantity`*, `notes`, `selected_modifiers`) |
| `GET /held-orders` | `take_orders` | The newest 100 |  |
| `POST /held-orders` | `take_orders` | A cart put aside. The kitchen does not see it | `idempotency_key`*, `table_id`, `branch_id`, `customer_name`, `customer_phone`, `delivery_address`, `delivery_fee`, `notes`, `items`* (each: `menu_item_id`*, `quantity`*, `notes`, `selected_modifiers`) |
| `PUT /held-orders/{id}` | `take_orders` |  | `idempotency_key`*, `table_id`, `branch_id`, `customer_name`, `customer_phone`, `delivery_address`, `delivery_fee`, `notes`, `items`* (each: `menu_item_id`*, `quantity`*, `notes`, `selected_modifiers`) |
| `DELETE /held-orders/{id}` | `take_orders` |  |  |
| `PATCH /orders/{order}/table` | `take_orders` |  | `table_id`* |
| `POST /orders/{order}/split` | `take_orders` | Served and not paid | `items`* (each: `id`*, `quantity`*), `idempotency_key`* |
| `POST /orders/{order}/merge` | `take_orders` | Served, not paid, same table | `order_ids`* |
| `PUT /orders/{order}/items` | `take_orders` | New and not paid. Replaces all dishes | `items`* (each: `menu_item_id`*, `quantity`*, `notes`, `selected_modifiers`) |
| `PATCH /orders/{order}/customer` | `take_orders` |  | `customer_name`, `customer_phone` |
| `PATCH /orders/{order}/delivery` | `take_orders` |  | `delivery_address`*, `delivery_fee`*, `rider_name` |
| `PATCH /orders/{order}/priority` | `take_orders` |  | `is_priority`* |
| `POST /orders/{order}/payments` | `take_payments` | Without `amount` the whole rest. Cash needs an open drawer | `idempotency_key`*, `method`*, `amount`, `tendered`, `discount_amount`, `discount_reason` |
| `POST /orders/{order}/refunds` | `refund_orders` | While the order is open only the full amount | `idempotency_key`*, `method`*, `amount`*, `reason`* |
| `PATCH /orders/{order}/cancel` | `cancel_new_orders` | New orders. Puts the ingredients back |  |
| `PATCH /orders/{order}/items/status` | `progress_orders` | Progress of single dishes | `item_ids`*, `status`* |
| `PATCH /orders/{order}/recall` | `progress_orders` | Back to the kitchen | `item_ids` |
| `PATCH /orders/{order}/status` | `serve_orders` | Preparing and ready need `progress_orders`, cancelling `cancel_new_orders` or `cancel_started_orders` | `status`* |

### Guests with a phone

| Address | Who | What | Fields |
|---|---|---|---|
| `GET /guest/{token}` | open | Menu behind a table code |  |
| `GET /guest/{token}/orders` | open | What happened to the orders this phone sent | `keys`* |
| `POST /guest/{token}/orders` | open | Waits for staff. At most 10 a minute | `idempotency_key`*, `customer_name`, `notes`, `items`* (each: `menu_item_id`*, `quantity`*, `selected_modifiers`) |
| `GET /guest-orders` | `take_orders` | Those waiting for an answer |  |
| `POST /guest-orders/{guestOrder}/accept` | `take_orders` | Becomes an order |  |
| `POST /guest-orders/{guestOrder}/decline` | `take_orders` |  | `reason` |

### Cash drawers

| Address | Who | What | Fields |
|---|---|---|---|
| `GET /shifts` | `take_payments` | Cashiers see their own | `open`, `per_page` |
| `GET /shifts/current` | `take_payments` | The drawer your cash goes into, or null |  |
| `GET /shifts/{shift}` | `take_payments` |  |  |
| `POST /shifts` | `take_payments` | Opens a drawer | `opening_cash`* |
| `POST /shifts/{shift}/movements` | `take_payments` | Cash in, out or to the safe | `type`*, `amount`*, `reason`*, `idempotency_key`* |
| `POST /shifts/{shift}/close` | `take_payments` | Final. A difference needs a note | `counted_cash`*, `notes` |

### Menu and kitchen stations

| Address | Who | What | Fields |
|---|---|---|---|
| `GET /menu-categories` | signed in |  |  |
| `POST /menu-categories` | `manage_menu` |  | `name`*, `description`, `display_order`, `station_id`, `serve_days`, `serve_from`, `serve_to` |
| `PUT /menu-categories/{menu_category}` | `manage_menu` |  | `name`, `description`, `display_order`, `station_id`, `serve_days`, `serve_from`, `serve_to`, `is_active` |
| `DELETE /menu-categories/{menu_category}` | `manage_menu` | Refused while it has dishes |  |
| `GET /stations` | signed in | Kitchen stations |  |
| `POST /stations` | `manage_menu` |  | `name`* |
| `PUT/PATCH /stations/{station}` | `manage_menu` |  | `name`* |
| `DELETE /stations/{station}` | `manage_menu` | Its dishes then show on every screen |  |
| `GET /menu-items` | signed in | With choices, combo dishes and `is_served_now` | `category_id`, `is_available` |
| `POST /menu-items` | `manage_menu` |  | `menu_category_id`*, `name`*, `description`, `price`*, `image_url`, `station_id`, `preparation_time_minutes`, `serve_days`, `serve_from`, `serve_to`, `combo_items` (each: `id`, `menu_item_id`*, `quantity`*), `modifier_groups` (each: `id`, `name`, `selection_type`, `pricing_mode`, `is_required`, `options`) |
| `POST /menu-items/bulk-prices` | `manage_menu` | Without `confirmation` only shows the new prices. Send back the confirmation it gives to save them | `item_ids`*, `type`*, `value`*, `round_to`, `confirmation` |
| `PATCH /menu-items/bulk-availability` | `manage_menu` |  | `item_ids`*, `is_available`* |
| `PUT /menu-items/{menu_item}` | `manage_menu` | Keep the `id` of groups and options, or their stock use is lost | `menu_category_id`, `name`, `description`, `price`, `image_url`, `station_id`, `preparation_time_minutes`, `serve_days`, `serve_from`, `serve_to`, `combo_items` (each: `id`, `menu_item_id`*, `quantity`*), `modifier_groups` (each: `id`, `name`, `selection_type`, `pricing_mode`, `is_required`, `options`), `is_available` |
| `DELETE /menu-items/{menu_item}` | `manage_menu` | Old orders keep the name and price |  |
| `PATCH /menu-items/{menu_item}/availability` | `mark_sold_out` | Sold out, or back | `is_available`* |
| `POST /uploads/image` | `manage_menu` | Menu photo, at most 5 MB. Gives its address | `image`* |

### Tables and locations

| Address | Who | What | Fields |
|---|---|---|---|
| `GET /branches` | signed in | Locations |  |
| `POST /branches` | `manage_settings` |  | `name`*, `address`, `phone` |
| `PUT /branches/{branch}` | `manage_settings` |  | `name`, `address`, `phone` |
| `DELETE /branches/{branch}` | `manage_settings` | Refused while it has tables or staff |  |
| `GET /tables` | signed in | With status, room and place on the plan. The code only for managers | `status`, `branch_id` |
| `PATCH /tables/{table}/status` | `take_orders` |  | `status`*, `reserved_for` |
| `PATCH /tables/{table}/join` | `take_orders` | `table_id` null separates it | `table_id`* |
| `POST /tables` | `manage_tables` |  | `table_number`*, `capacity`, `branch_id`, `area` |
| `PUT /tables/{table}` | `manage_tables` | Also its place on the floor plan | `table_number`, `capacity`, `branch_id`, `area`, `pos_x`, `pos_y` |
| `POST /tables/{table}/new-code` | `manage_tables` | The printed code stops working |  |
| `DELETE /tables/{table}` | `manage_tables` | Refused with an open order |  |

### Customers

| Address | Who | What | Fields |
|---|---|---|---|
| `GET /customers/lookup` | `take_orders` | Up to 5 matches while typing | `search`* |
| `GET /customers` | `manage_customers` |  | `search`, `sort` |
| `POST /customers` | `manage_customers` |  | `name`*, `phone`*, `notes` |
| `GET /customers/{customer}` | `manage_customers` |  |  |
| `PUT /customers/{customer}` | `manage_customers` |  | `name`*, `phone`*, `notes` |
| `DELETE /customers/{customer}` | `manage_customers` | Orders stay, without the name |  |

### Stock and recipes

| Address | Who | What | Fields |
|---|---|---|---|
| `GET /inventory/summary` | `manage_stock` |  |  |
| `GET /inventory/expiring` | `manage_stock` |  |  |
| `POST /inventory/counts` | `manage_stock` | Refused when stock moved since `expected` was read | `items`* (each: `inventory_item_id`*, `expected`*, `counted`*), `notes` |
| `GET /inventory/items` | `manage_stock` | All, or in pages with `per_page` | `search`, `low_stock`, `is_active`, `per_page` |
| `POST /inventory/items` | `manage_stock` |  | `name`*, `sku`, `category`, `unit`*, `purchase_unit`, `units_per_purchase_unit`, `current_stock`, `low_stock_threshold`*, `cost_per_unit`* |
| `PUT /inventory/items/{inventoryItem}` | `manage_stock` | A new cost needs `cost_reason` | `name`, `sku`, `category`, `unit`, `purchase_unit`, `units_per_purchase_unit`, `low_stock_threshold`, `cost_per_unit`, `cost_reason`, `is_active` |
| `DELETE /inventory/items/{inventoryItem}` | `manage_stock` | Archives it |  |
| `POST /inventory/items/{inventoryItem}/adjustments` | `manage_stock` |  | `direction`*, `quantity`*, `unit`, `reason`, `expires_on`, `unit_cost`, `notes`*, `branch_id` |
| `GET /inventory/items/{inventoryItem}/transactions` | `manage_stock` | The last 200 movements |  |
| `GET /inventory/food-costs` | `manage_stock` |  |  |
| `GET /inventory/items/{inventoryItem}/prices` | `manage_stock` | Prices paid |  |
| `GET /inventory/menu-items/{menuItem}/recipe` | `manage_stock` |  |  |
| `PUT /inventory/menu-items/{menuItem}/recipe` | `manage_stock` | Replaces the recipe | `items`* (each: `inventory_item_id`*, `quantity_per_item`*, `unit`), `options` (each: `option_id`*, `items`*) |

### Suppliers and purchases

| Address | Who | What | Fields |
|---|---|---|---|
| `GET /suppliers` | `manage_stock` | With what is owed |  |
| `POST /suppliers` | `manage_stock` |  | `name`*, `contact_name`, `phone`, `email`, `address`, `tax_number`, `notes` |
| `PUT /suppliers/{supplier}` | `manage_stock` |  | `name`, `contact_name`, `phone`, `email`, `address`, `tax_number`, `notes`, `is_active` |
| `GET /suppliers/{supplier}/statement` | `manage_stock` |  | `from`*, `to`* |
| `GET /purchases/summary` | `manage_stock` |  |  |
| `GET /purchases` | `manage_stock` |  | `status`, `supplier_id`, `from`, `to`, `per_page` |
| `POST /purchases` | `manage_stock` | A draft. Stock does not change | `supplier_id`, `branch_id`, `supplier_invoice_number`, `purchase_date`*, `tax_amount`, `discount_amount`, `notes`, `items`* (each: `inventory_item_id`*, `quantity`*, `unit_cost`*, `unit`, `expires_on`) |
| `GET /purchases/{purchase}` | `manage_stock` |  |  |
| `PUT /purchases/{purchase}` | `manage_stock` | Drafts only | `supplier_id`, `branch_id`, `supplier_invoice_number`, `purchase_date`, `tax_amount`, `discount_amount`, `notes`, `items` (each: `inventory_item_id`, `quantity`, `unit_cost`, `unit`, `expires_on`) |
| `POST /purchases/{purchase}/receive` | `manage_stock` | Without `items` everything that is still to come | `items` (each: `purchase_item_id`*, `quantity`*, `expires_on`), `happened_on`, `reference`, `notes`, `idempotency_key` |
| `POST /purchases/{purchase}/close` | `manage_stock` | The rest is not coming |  |
| `POST /purchases/{purchase}/returns` | `manage_stock` |  | `items`* (each: `purchase_item_id`*, `quantity`*, `expires_on`), `happened_on`, `reference`, `notes`*, `idempotency_key` |
| `POST /purchases/{purchase}/cancel` | `manage_stock` | Drafts only |  |
| `POST /purchases/{purchase}/payments` | `manage_stock` | `is_refund` for money back | `amount`*, `method`*, `is_refund`, `reference`, `paid_at`*, `notes`, `idempotency_key` |
| `DELETE /purchases/{purchase}` | `manage_stock` | Unpaid drafts only |  |

### Expenses

| Address | Who | What | Fields |
|---|---|---|---|
| `GET /expenses/summary` | `manage_stock` |  |  |
| `GET /expenses/schedules` | `manage_stock` | Repeating expenses |  |
| `POST /expenses/schedules` | `manage_stock` |  | `branch_id`, `category`*, `description`*, `vendor`, `amount`*, `payment_method`*, `notes`, `frequency`*, `starts_on`* |
| `PUT /expenses/schedules/{expenseSchedule}` | `manage_stock` | From the next date on | `branch_id`, `category`*, `description`*, `vendor`, `amount`*, `payment_method`*, `notes`, `frequency`*, `starts_on`* |
| `PATCH /expenses/schedules/{expenseSchedule}` | `manage_stock` | Pause and resume | `is_active`* |
| `GET /expenses/{expense}/history` | `manage_stock` |  |  |
| `GET /expenses/{expense}/receipt` | `manage_stock` | The file itself |  |
| `POST /expenses/{expense}/receipt` | `manage_stock` | File upload | `receipt`* |
| `GET /expenses` | `manage_stock` |  | `search`, `category`, `branch_id`, `from`, `to`, `include_voided`, `per_page` |
| `POST /expenses` | `manage_stock` |  | `branch_id`, `category`*, `description`*, `vendor`, `amount`*, `payment_method`*, `reference`, `expense_date`*, `notes` |
| `PUT /expenses/{expense}` | `manage_stock` | Amount, date and method need a `reason` | `branch_id`, `category`, `description`, `vendor`, `amount`, `payment_method`, `reference`, `expense_date`, `reason`, `notes` |
| `DELETE /expenses/{expense}` | `manage_stock` | Voids it. Nothing is deleted | `reason`* |

### Reports and home page

| Address | Who | What | Fields |
|---|---|---|---|
| `GET /reports/summary` | `view_reports` | Sales, profit, payments and best dishes | `from`, `to` (at most a year), or `days` |
| `GET /reports/today` | `view_reports` | Figures of the home page |  |
| `GET /reports/tax` | `view_reports` |  | `from`, `to` (at most a year), or `days` |
| `GET /reports/cashiers` | `view_reports` | Staff, riders and closed drawers | `from`, `to` (at most a year), or `days` |
| `GET /reports/stock` | `view_reports` | Stock in and out, and waste | `from`, `to` (at most a year), or `days` |
| `GET /reports/export` | `view_reports` | One row per order | `from`, `to` (at most a year), or `days` |
| `GET /dashboard/stats` | signed in | Counts for the home page |  |

### Staff, settings and system

| Address | Who | What | Fields |
|---|---|---|---|
| `GET /staff` | `manage_staff` |  |  |
| `POST /staff` | `manage_staff` |  | `name`*, `email`*, `password`*, `role`*, `branch_id` |
| `PUT /staff/{staff}` | `manage_staff` | A new password signs the person out everywhere | `name`, `email`, `password`, `role`, `branch_id` |
| `PATCH /staff/{staff}/status` | `manage_staff` | Off signs the person out at once | `is_active`* |
| `DELETE /staff/{staff}` | `manage_staff` | Refused when there are orders or drawers |  |
| `GET /restaurants/me` | signed in | Name, receipt and settings |  |
| `PUT /restaurants/me` | `manage_settings` |  | `name`, `address`, `contact_phone`, `contact_email`, `logo_url`, `tax_rate_percent`, `tax_after_discount`, `tables_need_cleaning`, `guest_ordering`, `cashier_discount_limit_percent`, `currency`, `receipt_paper_width` |
| `GET /system/health` | `manage_settings` | The checks under Settings, System |  |
