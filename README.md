# Crypto payments for OpenCart (StegoPay)

Customers pay in crypto on a hosted checkout. The money goes straight to your own wallets: your StegoPay signer holds
the keys. Orders are confirmed only from signed webhooks, after the payment is read back through the API with your key.

For OpenCart 4.1 (tested on 4.1.0.4 with PHP 8.6 and MySQL 9.6).

## Install
1. Download `stegopay.ocmod.zip` (or zip the *contents* of the `stegopay` folder under that exact name:
   `cd stegopay && zip -r ../stegopay.ocmod.zip install.json admin catalog system`).
2. **Extensions > Installer**: upload it, then press the green install button next to it.
3. **Extensions > Extensions > Payments**: install **Crypto payments (StegoPay)**, then edit it.
4. Paste your API keys. In the StegoPay dashboard set the webhook URL to the one shown at the top of the settings
   (`https://<your store>/index.php?route=extension/stegopay/payment/stegopay.callback`) and paste its signing
   secret. Test and live webhooks can share that URL.
5. Turn **Test mode** and **Status** on. Place a test order, check it turns *Processing*, then switch to live.

Customers see the payment method as **Cryptocurrency** (change it with *Title*), with a small, muted "Powered by StegoPay"
line under it that links to stegopay.com. The line is on by default; switch off *Powered by* to hide it.

## Settings
| Setting | Default | |
|---|---|---|
| Paid order status | Processing | what a paid order becomes (the customer gets OpenCart's order email) |
| Check-needed order status | *Crypto payment: check needed* (added on install) | short payments, changed totals, late payments when *Late payments* is off |
| Late payments | on | paid in full after the 30-minute price window: mark paid; off: check needed |
| Powered by | on | the small "Powered by StegoPay" line under the payment option at checkout |
| Geo Zone, Sort Order | all zones | as for other payment methods |

## What happens when
Confirming the order sends the customer to the checkout. Until it is paid, the order stays at OpenCart's status 0
(**Sales > Orders**, filter *Missing Orders*): no stock is taken, and if the customer comes back to change the cart or
pick another payment method, OpenCart reuses the order. Confirming again reopens the same checkout while it is open.

| StegoPay says | Order |
|---|---|
| payment seen, confirming | history comment (not sent to the customer) |
| paid | **Paid order status**, transaction id = the payment id, customer notified; stock and coupons as usual |
| paid after the 30-minute price window | paid, or check needed if *Late payments* is off |
| paid for an order already paid (two checkouts, even for another total) | comment to refund the extra one; status unchanged |
| paid, but the order total changed since | check needed, with the difference |
| paid for an order now with another status (e.g. switched to cash on delivery, cancelled) | check needed: refund it or keep it and fulfil |
| ended short | check needed: ask for the rest or refund |
| expired, nothing paid | comment |

Each payment is applied once, however often its webhook repeats. Problems are written to `storage/logs/stegopay.log`
(**System > Maintenance > Error Logs** shows OpenCart's own log).

## Currencies
Payments are priced in US dollars. The order's currency is converted with the European Central Bank's daily rate from
frankfurter.dev, cached for an hour. The order keeps its own currency and total.

## Refunds
Not automatic: send them from your own wallet, then add a *Refunded* history entry on the order.

## Uninstalling
The extension's tables, the order status it added and its store key stay, so orders paid after a reinstall still match.

## Tests
`php tests/run.php`: the shared logic against a fake store and API, and the OpenCart adapter against stand-ins for
OpenCart's DB (in-memory SQLite copy of the extension's tables), config, cache and order model (39 tests).

## License
GPL-3.0-or-later, the licence of OpenCart itself: the extension runs inside OpenCart and extends its classes, so it is
offered under the same terms. See [LICENSE](LICENSE).
