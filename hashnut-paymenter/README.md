# HashNut for Paymenter 0.1.0

Clients pay Paymenter invoices in USDT or USDC on the HashNut payment page. The money goes straight to your own wallet. Tested on Paymenter 1.6.1.

## Install
1. Copy the `extensions/Gateways/HashNut` folder into your Paymenter `extensions/Gateways/` folder.
2. In the Paymenter admin: **Extensions → Gateways → New** → choose **HashNut (USDT / USDC)**. Tick **Sandbox** for test networks, paste the secret key and the webhook signing secret from HashNut (**Developers → API keys** and **Developers → Webhooks**), save.
3. In HashNut **Developers → Webhooks**, set the endpoint to `https://your-paymenter.example/extensions/gateways/hashnut/webhook`.

## How it works
- The client clicks **Pay Now → HashNut** on an invoice. A HashNut order is created for the amount due in US dollars and reused while it's open. USD and NGN invoices only (Paymenter has no exchange rates); other currencies show a message in the payment dialog.
- The order is kept in the extension's own table (`hashnut_payments`), not as an invoice transaction, so the invoice keeps its Pay Now button if the client leaves the HashNut page.
- HashNut's signed webhook adds the payment only when the HashNut order is paid and its ID, USD amount and invoice match that table. A replayed webhook can't add it twice.
- Renewals: Paymenter issues renewal invoices before the due date; clients pay them here. Crypto can't be charged automatically.
- Refunds: send the money back from your wallet and record it in HashNut.
