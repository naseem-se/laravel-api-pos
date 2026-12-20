<?php

namespace Database\Seeders;

use App\Exceptions\ApiException;
use App\Models\DiningTable;
use App\Models\InventoryItem;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Purchase;
use App\Models\Station;
use App\Models\User;
use App\Services\CustomerService;
use App\Services\ExpenseService;
use App\Services\GuestOrderService;
use App\Services\HeldOrderService;
use App\Services\InventoryService;
use App\Services\MenuService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PurchasingService;
use App\Services\ShiftService;
use App\Services\StaffService;
use App\Services\TableService;
use App\Support\BusinessTime;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A month of pretend trade, to try every screen. Never part of a normal installation:
 * php artisan db:seed --class=DemoSeeder --force
 * Everything goes through the app's own services, so stock, cash and reports agree.
 */
class DemoSeeder extends Seeder
{
    // For all demo staff: manager, cashier, cashier2, waiter, waiter2 and kitchen @demo.test
    private const PASSWORD = 'demo-12345';

    private const DAYS = 30;

    /** @var array<string, User> */
    private array $staff = [];

    /** @var array<string, InventoryItem> */
    private array $stock = [];

    /** @var array<string, MenuItem> */
    private array $menu = [];

    private array $suppliers = [];

    private array $stockTarget = [];

    /** @var array<int, DiningTable> */
    private array $tables = [];

    private int $key = 0;

    public function run(): void
    {
        if (! in_array(parse_url(config('app.url'), PHP_URL_HOST), ['localhost', '127.0.0.1'], true)) {
            throw new ApiException('Demo data is only for a test computer. APP_URL is not localhost.');
        }
        if (Order::exists() || MenuItem::exists() || InventoryItem::exists()) {
            throw new ApiException('This restaurant already has a menu, stock or orders. Demo data only goes into an empty one.');
        }

        mt_srand(7); // the same choices every time
        $now = now();
        try {
            DB::transaction(function () use ($now) {
                $this->at(BusinessTime::now()->subDays(self::DAYS + 1)->setTime(9, 0));
                $this->people();
                $this->stockItems();
                $this->dishes();
                $this->floor();
                for ($ago = self::DAYS; $ago >= 1; $ago--) {
                    $this->day($now->copy()->setTimezone(config('app.business_timezone'))->subDays($ago)->startOfDay(), $ago);
                }
                $this->at($now);
                $this->today($now);
            });
        } finally {
            Carbon::setTestNow();
        }
    }

    private function at(Carbon $time): void
    {
        Carbon::setTestNow($time->copy()->utc());
    }

    private function as(string $who): User
    {
        auth()->setUser($this->staff[$who]); // the audit log names this person

        return $this->staff[$who];
    }

    private function key(): string
    {
        return 'demo-data-key-'.++$this->key;
    }

    private function pick(array $from): mixed
    {
        return $from[mt_rand(0, count($from) - 1)];
    }

    private function people(): void
    {
        $this->staff['owner'] = User::role('owner', 'sanctum')->firstOrFail();
        $this->as('owner');
        foreach ([
            'manager' => ['Sana Malik', 'manager'], 'cashier' => ['Bilal Ahmed', 'cashier'], 'cashier2' => ['Hina Raza', 'cashier'],
            'waiter' => ['Usman Ali', 'waiter'], 'waiter2' => ['Kashif Iqbal', 'waiter'], 'kitchen' => ['Chef Rashid', 'kitchen'],
        ] as $login => [$name, $role]) {
            $this->staff[$login] = app(StaffService::class)->create(['name' => $name, 'email' => "$login@demo.test", 'password' => self::PASSWORD, 'role' => $role]);
        }
    }

    private function stockItems(): void
    {
        foreach ([
            'meat' => ['Al-Madina Meat Shop', 'Haji Saleem', '0300 0000101'],
            'dry' => ['City Cash & Carry', 'Imran', '0300 0000102'],
            'fresh' => ['Subzi Mandi Traders', 'Akram', '0300 0000103'],
        ] as $id => [$name, $contact, $phone]) {
            $this->suppliers[$id] = app(PurchasingService::class)->createSupplier(['name' => $name, 'contact_name' => $contact, 'phone' => $phone]);
        }

        // name, category, unit, cost per unit, usual stock, alert below, supplier, buying unit, units in it
        foreach ([
            ['Chicken', 'Meat', 'kg', 650, 60, 15, 'meat'],
            ['Beef mince', 'Meat', 'kg', 1100, 35, 8, 'meat'],
            ['Mutton', 'Meat', 'kg', 2200, 20, 5, 'meat'],
            ['Basmati rice', 'Dry goods', 'kg', 320, 75, 20, 'dry', 'bag', 25],
            ['Flour', 'Dry goods', 'kg', 130, 80, 20, 'dry', 'bag', 20],
            ['Cooking oil', 'Dry goods', 'l', 520, 40, 10, 'dry'],
            ['Spices', 'Dry goods', 'kg', 1500, 8, 2, 'dry'],
            ['Sugar', 'Dry goods', 'kg', 150, 20, 5, 'dry'],
            ['Tea leaves', 'Dry goods', 'kg', 1800, 5, 1, 'dry'],
            ['Burger bun', 'Bakery', 'pc', 35, 200, 40, 'dry'],
            ['Cheese', 'Dairy', 'kg', 1400, 10, 3, 'fresh'],
            ['Milk', 'Dairy', 'l', 220, 40, 10, 'fresh'],
            ['Yogurt', 'Dairy', 'kg', 260, 25, 6, 'fresh'],
            ['Potatoes', 'Vegetables', 'kg', 90, 70, 20, 'fresh'],
            ['Tomatoes', 'Vegetables', 'kg', 120, 35, 8, 'fresh'],
            ['Onions', 'Vegetables', 'kg', 80, 40, 10, 'fresh'],
            ['Cola can', 'Drinks', 'pc', 80, 240, 48, 'dry', 'crate', 24],
            ['Water bottle', 'Drinks', 'pc', 40, 240, 48, 'dry', 'crate', 12],
        ] as $row) {
            [$name, $category, $unit, $cost, $usual, $low, $supplier] = $row;
            $this->stock[$name] = app(InventoryService::class)->create([
                'name' => $name, 'category' => $category, 'unit' => $unit, 'cost_per_unit' => $cost,
                'current_stock' => $usual, 'low_stock_threshold' => $low,
                'purchase_unit' => $row[7] ?? null, 'units_per_purchase_unit' => $row[8] ?? null,
            ], $this->staff['owner']->id);
            $this->stockTarget[$name] = [$usual, $supplier];
        }
    }

    private function dishes(): void
    {
        $service = app(MenuService::class);
        $stations = [];
        foreach (['Grill', 'Main kitchen', 'Tandoor', 'Drinks counter'] as $name) {
            $stations[$name] = Station::create(['name' => $name])->id;
        }
        $group = fn (string $name, array $options, bool $required, string $type = 'single', string $mode = 'additive') => [
            'name' => $name, 'selection_type' => $type, 'pricing_mode' => $mode, 'is_required' => $required,
            'options' => array_map(fn ($option, $price) => ['name' => $option, 'price_delta' => $price], array_keys($options), $options),
        ];
        $extras = $group('Extras', ['Extra cheese' => 80, 'Extra patty' => 220], false, 'multiple');
        $spice = $group('Spice', ['Mild' => 0, 'Medium' => 0, 'Extra spicy' => 0], true);

        // dish => price, stock used for one, choices, description
        $categories = [
            ['Nashta', 'Main kitchen', ['serve_from' => '07:00', 'serve_to' => '12:00'], [
                'Halwa Puri' => [350, ['Flour' => .15, 'Potatoes' => .1, 'Sugar' => .05, 'Cooking oil' => .05], [], 'Two puris, halwa and chana'],
                'Aloo Paratha' => [220, ['Flour' => .12, 'Potatoes' => .15, 'Cooking oil' => .03], [], 'With yogurt'],
            ]],
            ['Burgers', 'Grill', [], [
                'Zinger Burger' => [550, ['Chicken' => .18, 'Burger bun' => 1, 'Cooking oil' => .04], [$extras], 'Crispy chicken'],
                'Beef Burger' => [650, ['Beef mince' => .16, 'Burger bun' => 1, 'Tomatoes' => .03, 'Onions' => .03], [$extras], 'Grilled beef patty'],
                'Loaded Fries' => [420, ['Potatoes' => .3, 'Cheese' => .04, 'Cooking oil' => .05], [], 'Cheese and sauce'],
                'French Fries' => [250, ['Potatoes' => .25, 'Cooking oil' => .04], [$group('Size', ['Regular' => 250, 'Large' => 380], true, 'single', 'override')], ''],
            ]],
            ['BBQ', 'Grill', [], [
                'Chicken Tikka' => [480, ['Chicken' => .3, 'Yogurt' => .04, 'Spices' => .008], [$spice], 'Leg or breast piece'],
                'Seekh Kabab' => [620, ['Beef mince' => .25, 'Onions' => .04, 'Spices' => .008], [$spice], 'Four pieces'],
                'Malai Boti' => [720, ['Chicken' => .28, 'Yogurt' => .06, 'Cheese' => .02, 'Spices' => .004], [], 'Eight pieces'],
            ]],
            ['Karahi and rice', 'Main kitchen', [], [
                'Chicken Karahi' => [1400, ['Chicken' => .6, 'Tomatoes' => .25, 'Cooking oil' => .08, 'Spices' => .015], [$group('Size', ['Half' => 1400, 'Full' => 2600], true, 'single', 'override')], 'For two, or for four'],
                'Mutton Karahi' => [2400, ['Mutton' => .5, 'Tomatoes' => .25, 'Cooking oil' => .08, 'Spices' => .015], [], 'Half kilo'],
                'Chicken Biryani' => [450, ['Chicken' => .18, 'Basmati rice' => .18, 'Yogurt' => .04, 'Spices' => .008], [], 'With raita'],
                'Daal Mash' => [380, ['Onions' => .05, 'Tomatoes' => .05, 'Cooking oil' => .04, 'Spices' => .006], [], ''],
            ]],
            ['Breads', 'Tandoor', [], [
                'Roti' => [30, ['Flour' => .09], [], ''],
                'Naan' => [60, ['Flour' => .12, 'Milk' => .01], [], ''],
                'Garlic Naan' => [120, ['Flour' => .12, 'Milk' => .01], [], ''],
            ]],
            ['Drinks', 'Drinks counter', [], [
                'Doodh Patti' => [150, ['Milk' => .2, 'Tea leaves' => .006, 'Sugar' => .012], [], ''],
                'Cola' => [140, ['Cola can' => 1], [], ''],
                'Mineral Water' => [80, ['Water bottle' => 1], [], ''],
                'Sweet Lassi' => [250, ['Yogurt' => .15, 'Milk' => .05, 'Sugar' => .03], [], ''],
            ]],
            ['Desserts', 'Drinks counter', [], ['Kheer' => [280, ['Milk' => .2, 'Basmati rice' => .02, 'Sugar' => .04], [], 'Served cold']]],
            ['Deals', null, [], []],
        ];
        $optionStock = ['Extra cheese' => ['Cheese' => .03], 'Extra patty' => ['Chicken' => .15], 'Large' => ['Potatoes' => .12], 'Full' => ['Chicken' => .6, 'Tomatoes' => .25]];
        $recipe = fn (array $amounts) => array_map(
            fn ($name, $amount) => ['inventory_item_id' => $this->stock[$name]->id, 'quantity_per_item' => $amount],
            array_keys($amounts), $amounts,
        );

        foreach ($categories as $order => [$name, $station, $hours, $dishes]) {
            $category = $service->createCategory(['name' => $name, 'display_order' => $order, 'station_id' => $stations[$station] ?? null, ...$hours]);
            foreach ($dishes as $dish => [$price, $amounts, $groups, $description]) {
                $item = $service->createItem([
                    'menu_category_id' => $category->id, 'name' => $dish, 'price' => $price, 'description' => $description,
                    'modifier_groups' => $groups, 'preparation_time_minutes' => 15,
                ]);
                $options = $item->modifierGroups->flatMap->options
                    ->filter(fn ($option) => isset($optionStock[$option->name]))
                    ->map(fn ($option) => ['option_id' => $option->id, 'items' => $recipe($optionStock[$option->name])])
                    ->values()->all();
                app(InventoryService::class)->updateRecipe($item, $recipe($amounts), $options);
                $this->menu[$dish] = $item;
            }
        }

        foreach ([
            'Burger Deal' => [780, ['Zinger Burger' => 1, 'French Fries' => 1, 'Cola' => 1]],
            'Family BBQ Deal' => [2900, ['Chicken Tikka' => 2, 'Seekh Kabab' => 2, 'Naan' => 4, 'Cola' => 4]],
        ] as $name => [$price, $parts]) {
            $this->menu[$name] = $service->createItem([
                'menu_category_id' => $category->id, 'name' => $name, 'price' => $price,
                'combo_items' => array_map(fn ($dish, $quantity) => ['menu_item_id' => $this->menu[$dish]->id, 'quantity' => $quantity], array_keys($parts), $parts),
            ]);
        }
        foreach ($this->menu as $name => $item) {
            $this->menu[$name] = $item->fresh(['modifierGroups.options', 'comboItems.menuItem.modifierGroups.options']);
        }
    }

    private function floor(): void
    {
        foreach (['Hall' => 8, 'Garden' => 4] as $area => $count) {
            for ($n = 1; $n <= $count; $n++) {
                $table = app(TableService::class)->create(['table_number' => $area[0].$n, 'capacity' => $this->pick([2, 4, 4, 6, 8]), 'area' => $area]);
                $this->tables[] = app(TableService::class)->update($table, ['pos_x' => ($n - 1) % 4 * 2, 'pos_y' => intdiv($n - 1, 4) * 2]);
            }
        }
        foreach ([
            ['Ayesha Khan', 'Allergic to peanuts'], ['Omar Farooq', null], ['Fatima Noor', 'Likes the garden'], ['Ali Hassan', null],
            ['Zainab Shah', null], ['Hamza Tariq', 'Always pays by card'], ['Maryam Javed', null], ['Saad Qureshi', null],
            ['Nida Aslam', null], ['Faisal Mehmood', 'Office orders on Fridays'],
        ] as $n => [$name, $notes]) {
            app(CustomerService::class)->forPhone($this->phone($n + 1), $name)->update(['notes' => $notes]);
        }
    }

    private function phone(int $customer): string
    {
        return sprintf('0300 0000%03d', $customer);
    }

    /** One line of an order, with a choice in every group that needs one. */
    private function line(string $dish, int $quantity = 1, string $notes = ''): array
    {
        $item = $this->menu[$dish];
        $choices = [];
        $choose = function ($groups, array $more = []) use (&$choices) {
            foreach ($groups as $group) {
                if ($group->is_required || mt_rand(1, 4) === 1) {
                    $choices[] = ['group_id' => $group->id, 'option_id' => $group->options[mt_rand(0, $group->options->count() - 1)]->id, ...$more];
                }
            }
        };
        $choose($item->modifierGroups);
        foreach ($item->comboItems as $part) {
            $choose($part->menuItem->modifierGroups, ['combo_item_id' => $part->id]);
        }

        return ['menu_item_id' => $item->id, 'quantity' => $quantity, 'notes' => $notes, 'selected_modifiers' => $choices];
    }

    private function basket(): array
    {
        $main = $this->pick([
            'Zinger Burger', 'Zinger Burger', 'Beef Burger', 'Chicken Tikka', 'Seekh Kabab', 'Malai Boti', 'Chicken Karahi', 'Chicken Karahi',
            'Mutton Karahi', 'Chicken Biryani', 'Chicken Biryani', 'Chicken Biryani', 'Daal Mash', 'Burger Deal', 'Burger Deal', 'Family BBQ Deal',
        ]);
        $isBig = str_contains($main, 'Karahi') || $main === 'Family BBQ Deal';
        $lines = [$this->line($main, $isBig ? 1 : mt_rand(1, 3), $this->pick(['', '', '', '', 'No onions', 'Less oil']))];
        if (! str_contains($main, 'Deal')) {
            $lines[] = str_contains($main, 'Burger')
                ? $this->line($this->pick(['French Fries', 'Loaded Fries']))
                : $this->line($this->pick(['Roti', 'Naan', 'Garlic Naan']), mt_rand(2, 5));
            $lines[] = $this->line($this->pick(['Cola', 'Cola', 'Mineral Water', 'Sweet Lassi', 'Doodh Patti']), mt_rand(1, 4));
        }
        if (mt_rand(1, 6) === 1) {
            $lines[] = $this->line('Kheer', mt_rand(1, 2));
        }

        return $lines;
    }

    private function order(?string $type = null, ?array $items = null, ?DiningTable $table = null): Order
    {
        $type ??= $table ? 'dine-in' : $this->pick(['dine-in', 'dine-in', 'dine-in', 'takeaway', 'takeaway', 'delivery']);
        $isDelivery = $type === 'delivery';
        $who = $this->as($this->pick($type === 'dine-in' ? ['waiter', 'waiter2'] : ['cashier', 'cashier', 'cashier2']));

        $order = app(OrderService::class)->create([
            'idempotency_key' => $this->key(),
            'order_type' => $type,
            'items' => $items ?? $this->basket(),
            'table_id' => $type === 'dine-in' ? ($table ?? $this->pick($this->tables))->id : null,
            'customer_phone' => $isDelivery || mt_rand(1, 3) === 1 ? $this->phone(mt_rand(1, 10)) : null,
            'delivery_address' => $isDelivery ? 'House '.mt_rand(1, 90).', Street '.mt_rand(1, 20).', Block '.$this->pick(['A', 'B', 'C']) : null,
            'delivery_fee' => $isDelivery ? $this->pick([100, 150, 200]) : null,
        ], $who);

        return $isDelivery
            ? app(OrderService::class)->setDelivery($order, [...$order->only(['delivery_address', 'delivery_fee']), 'rider_name' => $this->pick(['Waqas', 'Waqas', 'Junaid'])])
            : $order;
    }

    private function move(Order $order, string ...$steps): void
    {
        foreach ($steps as $status) {
            $this->at(now()->addMinutes(['preparing' => 2, 'ready' => 9, 'served' => 2][$status] ?? 1));
            app(OrderService::class)->transitionStatus($order, $status, $this->as(['served' => 'waiter', 'cancelled' => 'manager'][$status] ?? 'kitchen'));
        }
    }

    private function pay(Order $order, array $data = []): void
    {
        $method = $data['method'] ?? $this->pick(['cash', 'cash', 'cash', 'card', 'online']);
        $due = $order->fresh('payments')->balanceDue() - ($data['discount_amount'] ?? 0);

        app(PaymentService::class)->pay($order, [
            'idempotency_key' => $this->key(),
            'method' => $method,
            'tendered' => $method === 'cash' && ! isset($data['amount']) ? ceil($due / 500) * 500 : null,
            ...$data,
        ], $this->as('cashier'));
    }

    private function day(Carbon $day, int $ago): void
    {
        $this->at($day->copy()->setTime(10, 0));
        if ($ago % 6 === 0) {
            $this->restock($ago);
        }
        $expense = [
            24 => ['Utilities', 'Electricity bill', 'Power company', 38500, 'bank_transfer'],
            20 => ['Repairs', 'Fridge repair', 'Cool Point', 6500, 'cash'],
            17 => ['Marketing', 'Menu flyers', 'Print House', 4200, 'cash'],
            11 => ['Utilities', 'Gas bill', 'Gas company', 14200, 'bank_transfer'],
            6 => ['Other', 'Takeaway boxes', 'Packages Store', 7800, 'cash'],
        ][$ago] ?? null;
        if ($expense) {
            $this->expense(...$expense);
        }

        $this->at($day->copy()->setTime(12, 0));
        $shift = app(ShiftService::class)->open(5000, $this->as('cashier'));

        $count = mt_rand(10, 14) + ($day->isFriday() || $day->isWeekend() ? 6 : 0);
        for ($n = 0; $n < $count; $n++) {
            $this->at($day->copy()->setTime(12, 10)->addMinutes(intdiv(600 * $n, $count) + mt_rand(0, 12)));
            $this->pastOrder();
        }

        $this->at($day->copy()->setTime(23, 15));
        foreach ([['out', 300, 'Ice and lemons'], ['drop', 3000, 'To the safe']] as [$type, $amount, $reason]) {
            app(ShiftService::class)->move($shift, ['type' => $type, 'amount' => $amount, 'reason' => $reason, 'idempotency_key' => $this->key()], $this->as('cashier'));
        }
        $this->at($day->copy()->setTime(23, 30));
        $difference = $ago % 9 === 0 ? -50 : 0;
        app(ShiftService::class)->close($shift, round($shift->fresh()->cashInDrawer() + $difference, 2), $difference ? 'Wrong change given' : null, $this->as('cashier'));

        $inventory = app(InventoryService::class);
        $manager = $this->as('manager');
        if ($ago % 5 === 0) {
            $inventory->adjust($this->stock['Tomatoes'], ['direction' => 'waste', 'quantity' => 1.5, 'reason' => 'spoiled'], $manager->id);
        }
        if ($ago === 15) {
            $inventory->count(array_map(function ($name) {
                $stock = (float) $this->stock[$name]->fresh()->current_stock;

                return ['inventory_item_id' => $this->stock[$name]->id, 'expected' => $stock, 'counted' => max(0, round($stock - .4, 4))];
            }, ['Chicken', 'Beef mince', 'Flour']), 'Mid-month count', $manager->id);
        }
    }

    /** Most are served and paid; a few are cancelled, discounted, split over two payments or refunded. */
    private function pastOrder(): void
    {
        $order = $this->order();
        $chance = mt_rand(1, 100);
        if ($chance <= 5) {
            // Cancelled while cooking counts as waste, before that the stock comes back.
            $this->move($order, ...($chance <= 2 ? ['preparing', 'cancelled'] : ['cancelled']));

            return;
        }

        $this->move($order, 'preparing', 'ready', 'served');
        $this->at(now()->addMinutes(8));
        if ($chance <= 15) {
            $this->pay($order, ['discount_amount' => floor($order->subtotal_amount * .1), 'discount_reason' => $this->pick(['Regular guest', 'Waited too long', 'Friend of the house'])]);
        } elseif ($chance <= 25) {
            $this->pay($order, ['method' => 'cash', 'amount' => floor($order->total_amount / 2)]);
            $this->pay($order, ['method' => 'card']);
        } else {
            $this->pay($order);
        }
        if ($chance >= 98) {
            $this->at(now()->addMinutes(3));
            app(PaymentService::class)->refund($order, [
                'idempotency_key' => $this->key(), 'method' => 'cash', 'amount' => min(200, (float) $order->total_amount), 'reason' => 'Cold food',
            ], $this->as('manager'));
        }
    }

    /** Fills what is below two thirds of the usual stock, with one purchase per supplier. */
    private function restock(int $ago): void
    {
        $manager = $this->as('manager');
        $purchasing = app(PurchasingService::class);
        $today = BusinessTime::now()->toDateString();
        foreach (array_keys($this->suppliers) as $supplier) {
            $lines = [];
            foreach ($this->stockTarget as $name => [$usual, $from]) {
                $item = $this->stock[$name]->fresh();
                if ($from !== $supplier || $item->current_stock >= $usual * .67) {
                    continue;
                }
                $perUnit = (float) ($item->units_per_purchase_unit ?: 1);
                $lines[] = [
                    'inventory_item_id' => $item->id,
                    'unit' => $item->purchase_unit ?: $item->unit,
                    'quantity' => ceil(($usual * 1.1 - $item->current_stock) / $perUnit),
                    'unit_cost' => round($item->cost_per_unit * $perUnit * mt_rand(98, 105) / 100, 2),
                    'expires_on' => in_array($name, ['Milk', 'Yogurt', 'Chicken']) ? BusinessTime::now()->addDays(8)->toDateString() : null,
                ];
            }
            if ($lines) {
                $purchase = $this->purchase($supplier, $lines);
                $purchasing->receive($purchase, $manager, ['happened_on' => $today, 'reference' => 'DN-'.mt_rand(1000, 9999), 'idempotency_key' => $this->key()]);
                $purchasing->addPayment($purchase->fresh(), [
                    'amount' => round($purchase->total_amount / ($ago <= 6 ? 2 : 1), 2), // the newest are still partly owed
                    'method' => $this->pick(['cash', 'bank_transfer']), 'paid_at' => $today, 'idempotency_key' => $this->key(),
                ], $manager);
            }
        }
    }

    private function purchase(string $supplier, array $lines): Purchase
    {
        app(PurchasingService::class)->createPurchase([
            'supplier_id' => $this->suppliers[$supplier]->id, 'purchase_date' => BusinessTime::now()->toDateString(),
            'supplier_invoice_number' => 'INV-'.mt_rand(1000, 9999), 'items' => $lines,
        ], $this->as('manager'));

        return Purchase::latest('id')->firstOrFail();
    }

    private function expense(string $category, string $description, ?string $vendor, float $amount, string $method): void
    {
        app(ExpenseService::class)->create([
            'category' => $category, 'description' => $description, 'vendor' => $vendor, 'amount' => $amount,
            'payment_method' => $method, 'expense_date' => BusinessTime::now()->toDateString(),
        ], $this->as('manager'));
    }

    /** Something in every state, so each screen has work waiting. */
    private function today(Carbon $now): void
    {
        $orders = app(OrderService::class);
        // The last four hours, but never before midnight.
        $minutes = min(240, (int) BusinessTime::startOfDay()->diffInMinutes($now));
        $earlier = fn (float $share) => $this->at($now->copy()->subMinutes((int) ($minutes * $share)));

        $earlier(1);
        app(ShiftService::class)->open(5000, $this->as('cashier'));
        foreach (['takeaway', 'delivery', 'dine-in', 'takeaway', 'dine-in', 'takeaway'] as $n => $type) {
            $earlier(.95 - $n / 10);
            $order = $this->order($type);
            foreach (['preparing', 'ready', 'served'] as $status) {
                $orders->transitionStatus($order, $status, $this->as('manager'));
            }
            $this->pay($order);
        }

        [$first, $second, $third, $fourth, $fifth, $sixth, , $eighth, $garden1, $garden2] = $this->tables;
        $earlier(.12);
        $served = $this->order(items: [$this->line('Chicken Karahi'), $this->line('Naan', 4), $this->line('Cola', 2)], table: $first);
        $ready = $this->order(items: [$this->line('Beef Burger', 2), $this->line('French Fries')], table: $second);
        foreach (['preparing', 'ready'] as $status) {
            $orders->transitionStatus($ready, $status, $this->as('kitchen'));
            $orders->transitionStatus($served, $status, $this->as('kitchen'));
        }
        $orders->transitionStatus($served, 'served', $this->as('waiter'));

        $earlier(.05);
        $cooking = $this->order(items: [$this->line('Seekh Kabab', 2), $this->line('Garlic Naan', 3), $this->line('Sweet Lassi', 2)], table: $third);
        $orders->progressItems($cooking, [$cooking->items->first()->id], 'preparing');
        $this->order(items: [$this->line('Family BBQ Deal')], table: $third); // a second order, to put both on one bill
        $this->order('delivery');

        $earlier(.02);
        $orders->setPriority($this->order(items: [$this->line('Zinger Burger', 3, 'No mayo')], table: $fourth), true);
        $this->order('takeaway');

        $this->at($now);
        app(TableService::class)->updateStatus($fifth, 'reserved', 'Ayesha Khan, 9 pm');
        app(TableService::class)->join($eighth, $sixth->id);
        app(HeldOrderService::class)->hold([
            'idempotency_key' => $this->key(), 'customer_name' => 'Omar Farooq', 'customer_phone' => $this->phone(2),
            'items' => [$this->line('Chicken Biryani', 2), $this->line('Cola', 2)],
        ], $this->as('cashier'));
        foreach ([[$garden1, 'Maryam', 'No nuts please', ['Chicken Biryani', 'Cola']], [$garden2, null, null, ['Zinger Burger']]] as [$table, $name, $notes, $dishes]) {
            app(GuestOrderService::class)->send($table->qr_token, [
                'idempotency_key' => $this->key(), 'customer_name' => $name, 'notes' => $notes, 'items' => array_map(fn ($dish) => $this->line($dish), $dishes),
            ]);
        }
        $this->moneyAndStockToday();
    }

    private function moneyAndStockToday(): void
    {
        $manager = $this->as('manager');
        $purchasing = app(PurchasingService::class);
        $today = BusinessTime::now()->toDateString();
        $line = fn (string $name, float $quantity, float $cost, ?string $expires = null) => [
            'inventory_item_id' => $this->stock[$name]->id, 'quantity' => $quantity, 'unit_cost' => $cost, 'expires_on' => $expires,
        ];

        // Part of this one arrived and some went back. The next is still a draft.
        $soon = BusinessTime::now()->addDays(3)->toDateString();
        $part = $this->purchase('fresh', [$line('Milk', 20, 225, $soon), $line('Potatoes', 40, 95)]);
        [$milk, $potatoes] = $part->items()->orderBy('id')->get()->all();
        $purchasing->receive($part, $manager, [
            'items' => [['purchase_item_id' => $milk->id, 'quantity' => 20, 'expires_on' => $soon], ['purchase_item_id' => $potatoes->id, 'quantity' => 15]],
            'happened_on' => $today, 'idempotency_key' => $this->key(),
        ]);
        $purchasing->returnGoods($part->fresh(), $manager, [
            'items' => [['purchase_item_id' => $potatoes->id, 'quantity' => 3]], 'notes' => 'Rotten', 'happened_on' => $today, 'idempotency_key' => $this->key(),
        ]);
        $this->purchase('meat', [$line('Mutton', 15, 2250), $line('Chicken', 30, 660)]);

        // Two items below their alert.
        foreach (['Cheese' => 1.5, 'Cola can' => 30] as $name => $left) {
            $more = round($this->stock[$name]->fresh()->current_stock - $left, 4);
            if ($more > 0) {
                app(InventoryService::class)->adjust($this->stock[$name], ['direction' => 'remove', 'quantity' => $more, 'notes' => 'Taken for a catering order'], $manager->id);
            }
        }

        $expenses = app(ExpenseService::class);
        $expenses->createSchedule([
            'category' => 'Rent', 'description' => 'Shop rent', 'vendor' => 'Landlord', 'amount' => 90000, 'payment_method' => 'bank_transfer',
            'frequency' => 'monthly', 'starts_on' => BusinessTime::now()->startOfMonth()->toDateString(),
        ], $manager);
        $this->expense('Other', 'Takeaway boxes, entered twice', null, 7800, 'cash');
        $expenses->void($expenses->list(['search' => 'entered twice'])->first(), $manager, 'Entered twice');
    }
}
