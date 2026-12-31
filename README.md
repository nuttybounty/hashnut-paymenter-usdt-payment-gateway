# HashNut for Paymenter

Let clients pay Paymenter invoices in USDT or USDC, paid straight into wallets you control.

Clients pay on the HashNut payment page, and the invoice is paid once HashNut confirms the payment on-chain. HashNut never holds your funds or keys.

## Requirements

- Paymenter 1.x. Tested with 1.6.1.
- Invoices in USD or NGN. NGN uses HashNut's Nigerian market rate. Paymenter has no exchange rates, so other currencies show a message in the payment dialog.
- A HashNut account. The Free plan covers $1,000 a month in payments.

## Install

1. Download `hashnut-paymenter-0.1.0.zip` from the [latest release](../../releases/latest). Copy `extensions/Gateways/HashNut` into your Paymenter `extensions/Gateways/` folder.
2. In the Paymenter admin, open Extensions > Gateways > New and choose HashNut (USDT / USDC).
3. Tick Sandbox for test networks. Paste a secret key from HashNut Developers > API keys and the signing secret from Developers > Webhooks, then save.
4. In HashNut Developers > Webhooks, set the endpoint to `https://your-paymenter.example/extensions/gateways/hashnut/webhook`.

## Links

- [See how HashNut works](https://demo.hashnut.com/start)
- [Paymenter setup guide](https://business.hashnut.com/docs/hosting-billing#paymenter)

## License

MIT. See [LICENSE](LICENSE).
