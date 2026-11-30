# Orboni for JoomShopping

Crypto payments for JoomShopping through [Orboni](https://orboni.com): buyers pay with USDT, USDC, BTC, ETH and other coins on Orboni's payment page, and the money goes straight to your own wallets. Orboni never holds it.

- Joomla 5 or 6 with JoomShopping 5; PHP 8.1 or later, MySQL or MariaDB.
- Prices in USD, EUR, GBP and 34 other currencies; Orboni turns them into coins at the rate of the day.
- The order is marked paid by a signed webhook, when the buyer comes back to your store, or by the cron address, whichever comes first.

## Install

1. Download `pkg_orboni_joomshopping.zip` from the [latest release](https://github.com/orboni/joomshopping-payment/releases/latest).
2. In Joomla, go to **System → Install → Extensions** and upload it. It adds the payment method, unpublished, and switches on the small plugin that goes with it.
3. Open **Components → JoomShopping → Options → Payments → Crypto (USDT, USDC, BTC, ETH and more)**.
4. On its **Config** tab, paste your **Secret key** from the Orboni dashboard (Developers → API keys): `sk_test_…` to try it, `sk_live_…` for real payments. Tick **Published** and save.
5. In the Orboni dashboard, under **Developers → Webhooks**, add an endpoint with the **Webhook address** the settings show and the `checkout.session.*` events, and paste its signing secret (`whsec_…`) into **Webhook signing secret**. Save.
6. Recommended: add the **Cron address** the settings show under **System → Scheduled Tasks → New → GET Request**, every 15 minutes. It reads back payments in case a webhook was lost — an unpaid order until three days after its payment page closed, a paid one for two days — and cancels orders left unpaid.

Then place an order with it, and on its payment page, signed in to the Orboni dashboard, press **Simulate payment**: the order turns **Paid**. Swap in your live key and the live endpoint's secret when you are ready.

## How an order moves

- **Confirm order** makes the order as for any online payment — **Pending** and not placed yet (no order email, no stock taken) — and the buyer goes to Orboni's payment page.
- Paid in full and final on the chain: **Paid**. JoomShopping places the order: it sends its order emails, takes the stock and empties the cart.
- On the chain but not final yet, part paid, or held for your review in the Orboni dashboard: placed as **Pending**, with a line in the order's history.
- The buyer leaves the payment page by its back link or the browser's Back: the page is closed at Orboni, the order **Cancelled**, and the buyer is back at Confirm order with the cart. If any payment page of the order has money on it, or Orboni could not be asked, the order is kept and the buyer told.
- The page ran out unpaid: a line in the history, and the order is **Cancelled** after the hours set (24 by default; 0 keeps it).
- Money that paid an order left the chain (a reorganisation): back to **Pending**, with a line saying not to ship. Whichever of the order's payment pages is paid next confirms it again.
- An order you cancel in the admin closes its payment pages at Orboni.
- An order whose status you changed before its payment arrived keeps your status: the payment is recorded, with a line to check it was not paid twice, and nobody is mailed again.
- When the store cannot save a payment (the database, or another extension failing), nothing is half kept: Orboni sends its webhook again and the cron reads the order back, and the order moves once it can be saved.

The three statuses can be changed in the settings. Settings, keys and secrets are kept in Joomla's database; the secrets are never shown again once saved.

## Support

support@orboni.com · [orboni.com/docs/joomshopping](https://orboni.com/docs/joomshopping)

## License

GNU General Public License version 2 or later (see `LICENSE`).
