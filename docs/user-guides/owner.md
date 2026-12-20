# Owner

You can do everything. Read the [manager guide](manager.md) for the daily work. This guide is about setting up and what only you can do.

## First set-up

Do this in this order. It takes about an hour with a small menu.

1. Make your account. Open the address of the app. It asks for the restaurant's name, your name, email and password. Press **Finish setup**. This is possible only once.
2. Settings. Open **Settings** at the bottom of the menu.
   - **Restaurant details**: address and phone, as they must appear on the receipt. Press **Save details**.
   - **Tax and discounts**: the **Tax rate (%)** and the largest discount your staff may give. Ask your accountant what "charge tax on" must be. Press **Save**.
   - **Thermal receipt printing**: the width of your paper. Press **Save print settings**. Then install [RestaurantOS for Windows](#restaurantos-for-windows) at the till.
3. Menu. Open **Menu**, press **Add category**, then **New item**. See [Menu](manager.md#menu).
4. Tables. Open **Tables** and press **New table** for each one. Skip this if you sell takeaway only.
5. Staff. Open **Staff** and press **New staff account**. See below.
6. Try it. Open a drawer, place an order, let the kitchen finish it, take the payment and print the receipt. Then refund it and close the drawer. This test stays in the reports.
7. Backups. Ask the person who installed the app to set up [the nightly backup](../deployment/backups.md) **before** the first real day.

Stock, recipes and suppliers can wait until the selling goes well.

## Staff

Give everyone their own account. Every discount, refund and drawer shows who did it, and that is worth nothing when people share one.

| Role | Can do |
|---|---|
| **Manager** | Everything except staff, settings and discounts above your limit |
| **Cashier** | Orders, payments, own cash drawer. Cancels only before the kitchen starts |
| **Waiter** | Orders, serving, printing the bill |
| **Kitchen staff** | The kitchen screen |

- New person: **New staff account**. Give them the temporary password yourself and ask them to change it.
- Forgot a password: press the pencil on their card, type a **New password (optional)** and press **Save changes**. They are signed out everywhere and use the new one.
- Somebody leaves: switch **Active** off. They are signed out at once. Their orders and drawers stay in the reports.

## Only you can

- give a discount above the limit in **Settings**
- change the tax, the currency, the receipt and the locations
- switch on **Let guests order with their phone** and **Clean tables after guests leave**

**Currency** changes only the sign. It does not convert prices.

## When the home page shows a problem

**Settings**, **System** shows checks of the server, the backups and the app. A red line is a **Problem**: send its text to the person who looks after the server. Press **Check again** afterwards.

## Every month

1. **Reports**: look at **Profit and loss** and **Tax** of last month and keep a copy for your accountant.
2. **Settings**, **System**: the last backup is from last night, and the last test passed.
3. **Staff**: everybody on the list still works here.

More than one restaurant site? Each one is a location in **Settings**, **Manage locations**. Most restaurants need only the one that is there.

## RestaurantOS for Windows

For the computer with the receipt printer. Once for each, with Chrome or Edge on it:

1. Connect the receipt printer, switch it on and install the driver that came with it.
2. Open **Settings** and press **Download for Windows** under **Thermal receipt printing**. Open the file **RestaurantOS Setup**. If Windows warns about it, choose **More info**, then **Run anyway**.
3. RestaurantOS opens, and has its own icon on the desktop and in the Start menu. Sign in once; it remembers you. Use that icon every day.

It is the same app as in the browser, with the same data on the same server. It needs the internet connection just as much. It looks for the receipt printer each time it opens and makes it the default printer of Windows. Receipts, bills and kitchen tickets then come out at once.

- One downloaded file does for all computers. Updates of the app need no new file. A new address does.
- Print reports and table codes from a normal browser window. From RestaurantOS for Windows they go to the receipt printer too.
- With no receipt printer found, it says so and opens with the usual print window.
- To remove it, use **Installed apps** in the Windows settings.
