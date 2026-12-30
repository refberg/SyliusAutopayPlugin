# Sylius Autopay Plugin

[![Build](https://github.com/refberg/SyliusAutopayPlugin/actions/workflows/build.yaml/badge.svg?branch=main)](https://github.com/refberg/SyliusAutopayPlugin/actions/workflows/build.yaml)
[![Quality Gate](https://sonarcloud.io/api/project_badges/measure?project=refberg_SyliusAutopayPlugin&metric=alert_status)](https://sonarcloud.io/summary/overall?id=refberg_SyliusAutopayPlugin)
[![PHP](https://img.shields.io/badge/PHP-8.2%20%7C%208.3%20%7C%208.4%20%7C%208.5-777bb4)](composer.json)
[![Sylius](https://img.shields.io/badge/Sylius-2.2%20%7C%202.3-1abb9c)](https://sylius.com)
[![Symfony](https://img.shields.io/badge/Symfony-6.4%20%7C%207.4%20%7C%208-000000)](https://symfony.com)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](phpstan.neon)
[![License](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

[Polska wersja](README.pl.md)

Autopay (formerly Blue Media) online payments gateway for Sylius 2, built on Sylius Payment Requests.
It does not use Payum.

## Features

- Autopay payment page (redirect) in the shop checkout and in the Sylius API. The transaction is started
  server-side, so the amount never passes through the browser.
- Payment state is changed only after the transaction is read from the Autopay API and checked against the Sylius
  payment (service ID, OrderID, amount and currency). An ITN (Autopay notification) only triggers that check, and the
  customer's return from Autopay is never treated as proof of payment.
- ITNs and ISTNs are verified twice (hash compared with `hash_equals`) and answered with the signed confirmation Autopay expects.
- Duplicated and out-of-order ITNs do not change the result and never pay an order twice.
- Full refunds from the admin panel. Their status comes with ISTN notifications or is read by a console command;
  refunds made in the Autopay panel, also partial ones, are recorded from ISTN.
- Cancelling a payment in Sylius cancels its open Autopay transactions.
- The admin order page shows the Autopay transaction (OrderID, RemoteID, status), refunds and warnings of each payment.
- Credentials are stored encrypted by Sylius and are not written to logs.

Out of scope: payment channel (gateway) selection in the shop, BLIK level 0, cards and recurring payments,
partial refunds started from Sylius.

The plugin relies on Autopay behaviour that is partly not confirmed yet; see
[Assumptions not yet confirmed in the Autopay test environment](#assumptions-not-yet-confirmed-in-the-autopay-test-environment)
and [docs/autopay.md](docs/autopay.md) for the facts, the assumptions (A1–A5) and how to check them.

## Requirements

| Sylius  | PHP     | Symfony                            |
|---------|---------|------------------------------------|
| 2.2.12+ | 8.2–8.4 | 6.4, 7.4                           |
| 2.3.2+  | 8.3–8.5 | 6.4, 7.4, 8.x (8.x needs PHP 8.4+) |

The plugin requires Sylius 2.2.12+ or 2.3.2+ because earlier releases have Sylius bugs in the payment flow: before
2.2.12 and 2.3.2, paying again in the shop with the same payment method after two unsuccessful payment requests can
fail with HTTP 500 (`NonUniqueResultException` in Sylius); before 2.2.10, Sylius does not declare a conflict with
`doctrine/orm` 3.7+, with which cancelling a payment request fails; and before 2.2.9, the Shop API accepts the
`refund` payment request action. Use the latest 2.2.x or 2.3.x release: older releases have known security
vulnerabilities (Composer refuses to install them unless you disable its security blocking).

As of 2026-12-30, Composer cannot make a new installation on Symfony 6.4 either, unless its security blocking is
disabled: the API Platform releases that support Symfony 6.4 have known vulnerabilities. Use Symfony 7.4 or newer.

API Platform 5.1 is not supported yet: with Sylius 2.3.5, the API Platform alias
`ApiPlatform\Metadata\UriVariablesFromIriInterface` points to a Sylius class that does not implement that interface,
and with Sylius 2.3.6 the same happens when `api-platform/metadata` 5.1 is installed with `api-platform/symfony` 5.0.
The plugin therefore declares a `conflict` with `api-platform/metadata` 5.1+, which every API Platform 5.1 component
requires.

The Sylius shop (`SyliusShopBundle`), the admin panel (`SyliusAdminBundle`) and Twig Hooks are optional, so the plugin
also works in API-only applications.

The `sylius_payment` state machine must use the Symfony Workflow adapter, which is the Sylius default.
Refunds and cancellations are sent to Autopay from listeners of the `workflow.sylius_payment.completed.refund`
and `workflow.sylius_payment.completed.cancel` events. With the winzou adapter for `sylius_payment`
(`winzou_state_machine` in `sylius_state_machine_abstraction.graphs_to_adapters_mapping` or `default_adapter`),
refunds made in Sylius are not sent to Autopay and have to be made in the Autopay panel.

## Installation

1. Install the package:

   ```bash
   composer require refberg/sylius-autopay-plugin
   ```

2. Register the bundle in `config/bundles.php`, if Symfony Flex did not do it:

   ```php
   Refberg\SyliusAutopayPlugin\RefbergSyliusAutopayPlugin::class => ['all' => true],
   ```

3. Make sure the Sylius gateway configuration encryption key exists (Sylius generates it during installation):

   ```bash
   bin/console sylius:payment:generate-key
   ```

4. Applications without the Sylius shop only: import the payment notification route, which Sylius otherwise imports
   together with the shop routes, in `config/routes/sylius_payment.yaml`:

   ```yaml
   sylius_payment_notify:
       resource: "@SyliusPaymentBundle/Resources/config/routing/integrations/sylius.yaml"
   ```

   Without this route Autopay cannot deliver ITNs. In an application with the admin panel, the edit page of an
   Autopay payment method cannot be rendered either, because it shows the ITN address.
   API clients must also send `return_url` in the capture payload (see [API](#api)).

5. Schedule the refund status check, for example every hour, also when Autopay sends ISTNs for your service (see
   [Configuration](#configuration)): Autopay can still report a refund in progress at its last ISTN, and a refund
   request that did not reach Autopay has to be repeated.

   ```bash
   bin/console refberg:autopay:refresh-refunds
   ```

No database migrations are needed. The plugin keeps its data in `sylius_payment.details`.

## Configuration

In the admin panel, go to **Configuration → Payment methods → Create → Autopay** and fill in:

| Field          | Autopay name                                          |
|----------------|-------------------------------------------------------|
| Environment    | test (`testpay.autopay.eu`) or production (`pay.autopay.eu`) |
| Service ID     | `ServiceID`                                           |
| Shared key     | shared key (klucz współdzielony)                       |
| Hash algorithm | hash function of the service (SHA-256 by default)     |
| Currency       | the one currency of the service (PLN by default)      |

Autopay accepts one currency per service ID. The method is offered only for payments in the configured currency;
for other currencies create another payment method with another service ID.

The shared key is never shown again after saving. Leave the field empty to keep the stored value.

Autopay sends ITNs to the address configured for the service ID, not to an address sent with the transaction.
Give Autopay the address `https://<your-shop>/payment-methods/<PAYMENT_METHOD_CODE>`; the edit page of the payment
method shows it. The domain needs a publicly trusted certificate with the full chain and TLS 1.2 or 1.3.

**ISTN** (settlement and refund notifications) is optional and off by default; Autopay enables it on the merchant's
request. Ask Autopay to enable it (with all statuses if possible) and to send it to the same address. With ISTN the
plugin usually learns the result of refunds right away and sees refunds made in the Autopay panel. Without ISTN, refunds
made in the Autopay panel do not reach Sylius. In both cases schedule `bin/console refberg:autopay:refresh-refunds` (see
[Installation](#installation)), which updates the status of refunds requested from Sylius.

### Container parameters

| Parameter                             | Default | Meaning                                                                    |
|---------------------------------------|---------|----------------------------------------------------------------------------|
| `refberg_autopay.http_timeout`        | `15.0`  | Idle timeout of requests to Autopay, in seconds.                           |
| `refberg_autopay.transaction_validity`| `0`     | Seconds a started transaction can be paid (`ValidityTime`, at most 31 days); `0` keeps the Autopay default of 6 days. |
| `refberg_autopay.allowed_return_hosts`| `[]`    | Hosts a `return_url` payload of the API may point to, besides the order channel's hostname. |

```yaml
parameters:
    refberg_autopay.http_timeout: 30.0
    refberg_autopay.transaction_validity: 86400
```

Autopay traffic goes through the `refberg_autopay.http_client` service (an alias of `http_client`). Override it,
for example to use a proxy.

### Creating the payment method outside the admin panel

An Autopay payment method created in fixtures, migrations or code must have `usePayum` set to `false`.
Sylius sets it to `true` by default; the admin form turns it off by itself for gateways without a Payum factory.
With `usePayum` set to `true`, the shop hands the payment over to Payum instead of the plugin, so the pay page
fails, and Sylius does not encrypt the gateway configuration.

Fixture (`sylius_fixtures`):

```yaml
sylius_fixtures:
    suites:
        default:
            fixtures:
                payment_method:
                    options:
                        custom:
                            autopay:
                                code: AUTOPAY
                                name: Autopay
                                gatewayName: autopay
                                gatewayFactory: !php/const Refberg\SyliusAutopayPlugin\AutopayGateway::FACTORY_NAME
                                gatewayConfig:
                                    !php/const Refberg\SyliusAutopayPlugin\AutopayGateway::CONFIG_ENVIRONMENT: sandbox
                                    !php/const Refberg\SyliusAutopayPlugin\AutopayGateway::CONFIG_SERVICE_ID: '...'
                                    !php/const Refberg\SyliusAutopayPlugin\AutopayGateway::CONFIG_SHARED_KEY: '...'
                                    !php/const Refberg\SyliusAutopayPlugin\AutopayGateway::CONFIG_HASH_ALGORITHM: sha256
                                usePayum: false
                                enabled: true
                                channels: [FASHION_WEB]
```

Code, with the `sylius.factory.payment_method` and `sylius.repository.payment_method` services:

```php
use Refberg\SyliusAutopayPlugin\AutopayGateway;

$paymentMethod = $paymentMethodFactory->createWithGateway(AutopayGateway::FACTORY_NAME);
$paymentMethod->setCode('AUTOPAY');
$paymentMethod->setName('Autopay');
$paymentMethod->addChannel($channel);

/** @var \Sylius\Bundle\PayumBundle\Model\GatewayConfigInterface $gatewayConfig */
$gatewayConfig = $paymentMethod->getGatewayConfig();
$gatewayConfig->setGatewayName('autopay');
$gatewayConfig->setUsePayum(false);
$gatewayConfig->setConfig([
    AutopayGateway::CONFIG_ENVIRONMENT => 'sandbox',
    AutopayGateway::CONFIG_SERVICE_ID => '...',
    AutopayGateway::CONFIG_SHARED_KEY => '...',
    AutopayGateway::CONFIG_HASH_ALGORITHM => 'sha256',
]);

$paymentMethodRepository->add($paymentMethod);
```

## How it works

### Shop

1. The customer places the order and clicks **Pay**. The plugin starts an Autopay transaction in the background
   (with a new `OrderID` for every attempt) and redirects the customer to the Autopay page.
2. After the payment the customer returns to the shop (`/order/after-pay/{hash}`). The plugin reads the transaction
   status from the Autopay API; the parameters of the return URL are ignored. While Autopay is still processing
   the payment, the customer sees the thank-you page and the payment stays unpaid.
3. Autopay sends an ITN to `/payment-methods/{code}`. The payment is completed when the Autopay API confirms
   `SUCCESS`; after a `FAILURE` it stays unpaid.

Opening the pay page again reuses the transaction in progress instead of starting a new one. Once the ITN or the
status check finds the transaction `SUCCESS`, its capture payment request is completed. After a `FAILURE` the capture
payment request stays processing, so **Pay** sends the customer back to the same `OrderID`, which can still be paid,
instead of starting a second transaction.

### API

Create a payment request for a placed order:

```http
POST /api/v2/shop/orders/{tokenValue}/payment-requests
Content-Type: application/ld+json

{
    "paymentId": 123,
    "paymentMethodCode": "AUTOPAY",
    "payload": {"return_url": "https://app.example/payment/return"}
}
```

`responseData.redirect_url` contains the Autopay page. `return_url` is optional when the shop is installed; without it
the customer returns to the shop's after-pay page. `return_url` must point to the channel's hostname or to a host
listed in `refberg_autopay.allowed_return_hosts` (any host is accepted only when the channel has no hostname and the
list is empty), so the Autopay page cannot send customers to another site. Without the shop, a capture request without `return_url` fails and
Autopay is not called.

When the customer is back, ask for the status:

```http
POST /api/v2/shop/orders/{tokenValue}/payment-requests
Content-Type: application/ld+json

{"paymentId": 123, "paymentMethodCode": "AUTOPAY", "action": "status"}
```

`responseData.payment_state` holds the Sylius payment state and `responseData.autopay_status` the Autopay status
(`PENDING`, `SUCCESS` or `FAILURE`).

### Payment state rules

| Autopay status of the OrderID | Sylius payment                                                      |
|-------------------------------|---------------------------------------------------------------------|
| `PENDING`                     | unchanged (`new`)                                                   |
| `SUCCESS`                     | `completed`, once                                                   |
| `FAILURE`                     | unchanged (`new`): the customer can still pay the same `OrderID`    |

The customer can make several attempts for one `OrderID` on the Autopay page, also after a `FAILURE` (Autopay sends
`FAILURE` right away when the customer leaves the page without choosing a channel, and the link still works). The
`OrderID` is `SUCCESS` when any attempt succeeded, so the plugin never fails the Sylius payment: a failed payment
could not be completed by a later attempt, and the money would be taken for an unpaid order. The customer tries again
from the order page; unpaid orders are cancelled by Sylius (`sylius:cancel-unpaid-orders`), which cancels the Autopay
transactions too. When more than one attempt of the same `OrderID` was paid, the payment is completed once and gets the
`duplicate_payment` warning.

Once a transaction completes the payment, the other transactions of that payment that may still be paid (another
tab, a second click on **Pay**) are cancelled at Autopay. The plugin also asks Autopay to cancel the `FAILURE`
transactions: an attempt that the customer started again there and that waits for the payment is cancelled. If such a
transaction is paid anyway, the payment gets the `duplicate_payment` warning.

If Autopay refuses to start a transaction or cannot be reached, the shop shows an error message and the customer can
try again.

A completed payment never goes back to an earlier state. If a second transaction of the same payment is paid (for
example after the customer retried in another tab), the Sylius order is not paid twice: the plugin records the
`duplicate_payment` warning in the payment details (`refberg_autopay.warnings`) and logs a critical error on the
`autopay` channel. Refund that transaction manually in the Autopay panel.

If the customer switches the order to another payment method after the redirect to Autopay, the transaction started
before the switch stays linked to the payment. Its ITN, or the customer's return from Autopay, completes the payment
once the Autopay API confirms it; the plugin sets the payment method back to the Autopay method that was paid, records
the `paid_with_previous_payment_method` warning and logs a warning. Refunds of that payment from Sylius therefore reach
Autopay. A `status` request through the API with the new method checks only transactions of that method's service ID.

ITNs with a missing or invalid hash, or for another service ID, get HTTP 400 and are not stored. Correctly signed ITNs
for transactions no Sylius payment knows (for example started outside Sylius on the same service) are confirmed and
logged as errors, so Autopay does not repeat them for days. When the Autopay API cannot be reached, answers with HTTP 5xx or rejects the plugin
credentials, the endpoint answers with HTTP 5xx, so Autopay repeats the ITN. This works only with the synchronous
payment request transport (`SYLIUS_MESSENGER_TRANSPORT_PAYMENT_REQUEST_DSN=sync://`, the Sylius default): with an
asynchronous transport the ITN is confirmed before it is processed and Autopay does not repeat it. Other errors
(for example an amount mismatch) are final: the ITN is confirmed and the payment request keeps the reason.

### Refunds

Click **Refund** on a completed Autopay payment in the admin panel. The plugin requests a refund of the payment
amount less the refunds that are not canceled (also those made in the Autopay panel). `MessageID` is derived from the
payment request ID, so a redelivered request does not refund twice.

Autopay processes refunds asynchronously (up to 30 minutes), and a confirmed refund can still fail. The result is
recorded from the ISTN, when Autopay sends them, or by `bin/console refberg:autopay:refresh-refunds`
(option `--days`, default 30).

Sylius marks the payment as refunded right away. The plugin records the refund before calling Autopay. If Autopay
cannot be reached (timeout, HTTP 5xx), the refund stays `REQUESTING` and `refberg:autopay:refresh-refunds` requests it
again with the same `MessageID`, which Autopay never refunds twice. If Autopay refuses the refund, or it fails later
(ISTN `FAILURE` or `CANCELED_*` status), the plugin records it as canceled and logs an error; the payment stays
`refunded`, so refund the money manually in the Autopay panel. A canceled refund that Autopay makes after all (for
example after its support re-runs it) is recorded as done only from its ISTN `SUCCESS`;
`refberg:autopay:refresh-refunds` does not read the status of a canceled refund again. Exception: when the canceled
refund was not linked to a `remoteOutID` yet, an ISTN `SUCCESS` without `orderOutID` cannot be matched to it and is
recorded as a separate refund made in the Autopay panel (external); the canceled one stays canceled, so the amount
counts once.

If an Autopay notification changed the payment state after the payment was loaded (for example the ISTN of a full
refund made in the Autopay panel), the state written by the notification is kept: the refund either completes without
calling Autopay, because the notification already recorded the refund, or fails with
`Doctrine\ORM\OptimisticLockException` (HTTP 409 in the API, an error page in the admin panel) without saving anything;
reload the page and check the payment again.

### Refunds made in the Autopay panel

With ISTN enabled, a refund of the paid transaction that Sylius did not request is recorded in the payment details as
external, also a partial one. When done refunds cover the whole payment amount, the payment is moved to `refunded`
without sending another refund to Autopay (the refund payment request completes with
`covered_by_autopay_panel_refunds`). Partial refunds only show up in the payment details, because Sylius has no state
for them. A refund from Sylius after a partial panel refund asks for the remaining amount.

Autopay sends the same kind of ISTN for refunds requested by Sylius and made in its panel, without the `MessageID`. The
plugin treats an ISTN as being about its own refund when the amount and currency match a refund requested by Sylius that
is not canceled, and then reads the status from the Autopay API; when the API reports that refund as canceled or refuses
it and the ISTN says `SUCCESS`, the refund is recorded as done from the signed ISTN. Any other refund is recorded as
made in the panel. Refund ISTNs are recognized by an undocumented prefix (A6 in
[docs/autopay.md](docs/autopay.md#istn-settlement-and-refund-notifications)).

Without ISTN the plugin does not see panel refunds: a refund from Sylius then asks for the full amount, which Autopay
refuses when it exceeds what is left; the refund request fails and has to be finished in the panel.

### Cancellation

When an Autopay payment is cancelled in Sylius (for example when the order is cancelled), the plugin cancels every
transaction of that payment that may still be paid (`transactionCancel`). If Autopay reports that a transaction was
already paid, the cancel payment request is marked as failed and an error is logged; the later ITN records the `payment_completed_after_failure` warning and the payment is not completed.
Refund it in the Autopay panel. Transactions of another Autopay service (started before the customer switched methods)
cannot be cancelled with the current credentials; they get the `transaction_not_cancelled_at_autopay` warning.

If an Autopay notification changed the payment state after the payment was loaded (for example an ITN `SUCCESS`), the
cancellation fails with `Doctrine\ORM\OptimisticLockException` (HTTP 409 in the API, an error page in the admin panel)
and nothing is saved, so for example a paid payment is not overwritten as cancelled; reload the page and decide again
(for example refund the payment). The `sylius:cancel-unpaid-orders` command stops on this exception; some orders of the
current batch cancelled before it may already be saved, the others (including the conflicting order) are not, and the
next run finishes them. A paid payment (ITN `SUCCESS`) protects the order from that run.

## Limitations

- The `sylius_payment` state machine must use the Symfony Workflow adapter (see [Requirements](#requirements)).
- Retries of ITNs after temporary errors need the `sync://` payment request transport.
- With an asynchronous transport, set `framework.router.default_uri` to the public shop URL, so the return URL is
  generated correctly.
- Refunds made in the Autopay panel are synchronized only with ISTN enabled by Autopay. They cannot be read back from
  the API, so the signed ISTN is trusted, within the paid transaction, its currency and the payment amount.
- One currency per Autopay service ID (one payment method per currency).
- Models in which Autopay adds its commission to the transaction amount are not supported.
- A payment whose method was changed after the redirect to a method outside Autopay and that is then cancelled in Sylius
  is not cancelled at Autopay; check the old transaction in the Autopay panel.

## Assumptions not yet confirmed in the Autopay test environment

Confirmed in the Autopay test environment on 2026-12-21: starting a transaction, the transaction status read, a
payment completed by its ITN (through a public shop), payment of an old transaction after the customer switched the
payment method (A5), `transactionCancel`, refunds through the API with the status of a just requested refund from
`outDetails/v2`, and a repeated `MessageID` refused with `MESSAGE_ID_NOT_UNIQUE`. A refund from the admin panel that
Autopay refused (`EXTERNAL_REFUND_ERROR`, because the service balance, which does not include the Autopay commission,
was lower than the refund amount) was recorded as canceled with an error in the log, and the payment stayed
`refunded`. On 2026-12-22 the status of a refund requested through the API was read from `outDetails/v2`: in progress
right after the request, `DONE` 10 seconds later. On the same day, in the public demo shop, a refund from Sylius was
recorded as `PENDING` and `refberg:autopay:refresh-refunds` changed it to `DONE` 25 seconds later. These points are not
confirmed yet:

- ISTN: on 2026-12-30 Autopay enabled it for the test service. ISTNs arrive at the ITN address (A3 confirmed) and none
  was repeated after the plugin's answer (A2 confirmed indirectly). ISTNs of refunds requested through the API and made
  in the Autopay panel were received with 1.0.0, which ignored their format; handling them since 1.0.1 is covered by
  tests against the fake API that sends the observed format. Not received: ISTNs of settlements (`SE_`) and with
  `FAILURE`. That the `RF_` prefix always means a refund is an assumption (A6).
- The undocumented error names `WRONG_HASH` and `INVALID_SERVICE_ID` (A1). A wrong shared key or service ID gave
  HTTP 403 without an error name, which the plugin treats as rejected credentials.
- The failure statuses of `outDetails/v2` (`CANCELED_*`) and their mapping.
- Recording a canceled refund that Autopay makes after all (it depends on the ISTN).
- A cancelled transaction cannot be paid on the old link (documented by Autopay, not tried).

Version 1.0.0 is released with these points open; ISTN is optional (see [Configuration](#configuration)). The plugin
follows [Semantic Versioning](https://semver.org). Before going to production, test payments, notifications,
cancellations and refunds on your own Autopay test account, and ISTN too if Autopay enabled it for your service.

## Security notes

- Secrets are stored in the gateway configuration, which Sylius encrypts.
- Refund and cancel requests act only on a payment that is already refunded or cancelled in Sylius, so they cannot be
  triggered through the shop API.
- The shared key and hashes are never logged or put into payment request data. The plugin's exception messages contain only
  HTTP statuses and Autopay error names; the previous exception can add the network error with the API URL, or the name
  of a missing setting.
- The `notify` payment requests keep the full body of notifications, including personal data: the payer's data in an ITN,
  and the recipient's name, address and account number in the ISTN of a refund.
- XML from Autopay is parsed without network access and documents with a DTD are rejected.

## Extending

The services below are registered under their interface. Decorate or replace them by the interface:

| Service ID                                                                 | Responsibility                                 |
|----------------------------------------------------------------------------|------------------------------------------------|
| `Refberg\SyliusAutopayPlugin\Api\AutopayClientInterface`                   | Autopay API calls                              |
| `Refberg\SyliusAutopayPlugin\Config\CredentialsResolverInterface`          | Credentials from the gateway configuration     |
| `Refberg\SyliusAutopayPlugin\Signature\SignatureVerifierInterface`         | `Hash` calculation and verification            |
| `Refberg\SyliusAutopayPlugin\Notification\NotificationParserInterface`     | ITN parsing                                    |
| `Refberg\SyliusAutopayPlugin\Notification\ConfirmationFactoryInterface`    | ITN confirmation document                      |
| `Refberg\SyliusAutopayPlugin\Order\TransactionRequestFactoryInterface`     | Transaction parameters                         |
| `Refberg\SyliusAutopayPlugin\Order\ExtOrderIdGeneratorInterface`           | `OrderID` values                               |
| `Refberg\SyliusAutopayPlugin\Order\AutopayTransactionValidatorInterface`   | Check of a transaction against the payment     |
| `Refberg\SyliusAutopayPlugin\Payment\PaymentLockerInterface`               | Payment lock                                   |
| `Refberg\SyliusAutopayPlugin\Payment\PaymentStateApplierInterface`         | Payment state changes                          |
| `Refberg\SyliusAutopayPlugin\Payment\PaymentSynchronizerInterface`         | Reading, checking and applying a transaction   |
| `Refberg\SyliusAutopayPlugin\Payment\RefundSynchronizerInterface`          | Reading refund statuses                        |

`ExtOrderIdGeneratorInterface::extractPaymentId()` must read the payment ID back from every value returned by
`generate()`, because ITNs are matched to payments by it. Classes and traits marked `@internal` are not part of the
public API.

## Development

```bash
composer install
vendor/bin/ecs check
vendor/bin/rector process --dry-run
vendor/bin/composer-dependency-analyser
APP_ENV=test vendor/bin/console cache:warmup   # PHPStan reads the compiled test container
vendor/bin/phpstan analyse
vendor/bin/phpunit --testsuite=unit
```

Integration tests run the Sylius test application against MySQL 8:

```bash
docker run -d --name autopay-mysql -e MYSQL_ALLOW_EMPTY_PASSWORD=yes -p 3306:3306 mysql:8.0
APP_ENV=test vendor/bin/console doctrine:database:create
APP_ENV=test vendor/bin/console doctrine:schema:create
vendor/bin/phpunit --testsuite=integration
```

Tests never call Autopay. All requests go to an in-memory fake of the Autopay test environment
(`tests/Support/FakeAutopay.php`), which checks every hash and rejects any other host. The test application uses
an encrypted gateway configuration with a committed, test-only key, renders admin icons without the Iconify API and
processes payment requests with `sync://`. `tests/HeadlessApplication` runs the plugin without the shop, the admin
panel and Twig Hooks. CI also runs Infection (mutation tests).

### Tests against the Autopay test environment

`tests/Sandbox` checks the assumptions of [docs/autopay.md](docs/autopay.md) against `testpay.autopay.eu`.
It is not part of CI and is skipped unless enabled:

```bash
AUTOPAY_SANDBOX=1 AUTOPAY_SANDBOX_SERVICE_ID=... AUTOPAY_SANDBOX_SHARED_KEY=... \
vendor/bin/phpunit --testsuite=sandbox
```

The refund test also needs `AUTOPAY_SANDBOX_PAID_REMOTE_ID`, the RemoteID of a transaction paid on the Autopay
test page. The manual scenarios are listed in [docs/autopay.md](docs/autopay.md#manual-checks-in-the-test-environment).

## License

MIT, see [LICENSE](LICENSE).
