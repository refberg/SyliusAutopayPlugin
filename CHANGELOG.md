# Changelog

All notable changes are documented here. The project follows [Semantic Versioning](https://semver.org):
deprecations are added in 1.x releases, and deprecated code is removed in 2.0.

## Unreleased

## 1.0.2 (2026-12-30)

### Fixed

- The status check continues with the other open Autopay transactions of the payment when reading one of them fails with
  an API error; before, a paid one that was not read yet waited for its ITN.

## 1.0.1 (2026-12-30)

### Fixed

- ISTNs about refunds in the format Autopay really sends (without `isRefund`, `orderID` and `orderOutID`) are no longer
  ignored. They are recognized by the `RF_` prefix of `remoteOutID` (observed, not documented by Autopay) and the
  payment is found by `remoteID`. For a refund requested by Sylius the plugin reads the status from `outDetails/v2` (an
  ISTN `SUCCESS` also completes a refund that Autopay reports as canceled or refuses to repeat); a refund made in the
  Autopay panel, also a partial one, is recorded in the payment details, and the payment becomes `refunded` once done
  refunds cover its amount.
- A late ISTN `PENDING` no longer reopens a canceled refund. A failed refund made in the Autopay panel counted as active
  again, so a refund from Sylius completed without being requested from Autopay.
- Documentation: schedule `refberg:autopay:refresh-refunds` also when ISTN is enabled; the `notify` payment requests keep
  the personal data sent in notifications.

## 1.0.0 (2026-12-22)

First release.

- Autopay (Blue Media) online payments gateway (`refberg_autopay`) for Sylius 2.2.12+ and 2.3.2+, built on Sylius
  Payment Requests, without Payum.
- Shop and API checkout with the transaction started in the background and a redirect to the Autopay page.
- Status check after the customer returns, based on the Autopay transaction status API.
- ITN endpoint with double hash verification, a signed confirmation and amount, currency, service ID and OrderID checks;
  idempotent and order-independent. Temporary and authorization errors answer HTTP 5xx, so Autopay repeats the ITN.
- Full refunds from the admin panel, idempotent by `MessageID`, with their status from ISTN notifications or the
  `refberg:autopay:refresh-refunds` command.
- Refunds made in the Autopay panel are recorded from ISTN notifications; a full one marks the payment as refunded.
- Cancelling a payment in Sylius cancels its open Autopay transactions (`transactionCancel`).
- A second paid transaction of the same OrderID or payment is flagged with the `duplicate_payment` warning.
- A payment paid with a transaction started before the customer changed the payment method gets the Autopay method
  back and the `paid_with_previous_payment_method` warning.
- Container parameters `refberg_autopay.http_timeout` and `refberg_autopay.transaction_validity`.
- Optional integration with the Sylius shop, admin panel and Twig Hooks.
- Autopay transaction, refunds and warnings shown next to the payment on the admin order page.
- Currency setting of the Autopay service; the method is offered only for payments in that currency.
- Container parameter `refberg_autopay.allowed_return_hosts`; a `return_url` payload must point to the channel's
  hostname or a listed host.
- Refunds that did not reach Autopay are requested again by `refberg:autopay:refresh-refunds` with the same
  `MessageID`.
- After a transaction pays the payment, the other open transactions of the payment are cancelled at Autopay.
- The shop shows an error message when Autopay refuses to start a transaction or cannot be reached.
- A failed Autopay transaction does not fail the Sylius payment, so a later attempt of the same OrderID can pay it.
- Correctly signed notifications for unknown OrderIDs are confirmed and logged, so Autopay stops repeating them.
- Support for PHP 8.2 to 8.5 and Symfony 6.4, 7.4 and 8.x. Requires `sylius/sylius` 2.2.12+ or 2.3.2+. Use the latest
  2.2.x or 2.3.x release: releases before 2.2.13 and 2.3.3 lack the fixes for the Sylius security advisories
  GHSA-qf53-r587-295p, GHSA-vhpc-rcxq-vfgr and GHSA-fpgw-g9hj-m43q of 2026-11-18, releases before 2.2.15 and 2.3.5
  lack the fix for GHSA-rqvj-fxpc-7jc4 of 2026-12-17, and Composer refuses to install them unless its security
  blocking is disabled.
- Conflicts with `api-platform/metadata` 5.1+, which every API Platform 5.1 component requires: API Platform 5.1
  (released 2026-12-19) is not supported yet. With Sylius 2.3.5 the `ApiPlatform\Metadata\UriVariablesFromIriInterface`
  alias of API Platform 5.1 points to the Sylius `IriConverter`, which does not implement that interface, and with
  Sylius 2.3.6 a mix of `api-platform/metadata` 5.1 with `api-platform/symfony` 5.0 makes the alias point to a class
  that does not implement it; in both cases the service container is invalid (`lint:container` fails).
- A transaction paid after the Sylius payment was already completed by another transaction, failed or cancelled, and
  a transaction paid more than once, are logged as `critical`.
- The capture payment request is completed when the ITN or the status check finds its transaction `SUCCESS` (the status
  check also completes capture requests left processing for transactions that were already paid). After a `FAILURE`
  it stays processing, so **Pay** reuses the same `OrderID`, which can still be paid, and no second transaction is
  started.
- After a transaction pays the payment, the plugin also asks Autopay to cancel its `FAILURE` transactions: an attempt
  that the customer started again there and that waits for the payment is cancelled. If such a transaction is paid
  anyway, the payment gets the `duplicate_payment` warning.
- The transaction status hash is verified in the documented field order, whatever the order in which Autopay sends the
  elements.
- A refund requested again with the same `MessageID` (Autopay answers `MESSAGE_ID_NOT_UNIQUE`) is recorded with its
  status read from `outDetails/v2`.
- Cancelling an Autopay payment in Sylius while an Autopay notification changes the same payment keeps the state
  written by the notification: the transition fails with `Doctrine\ORM\OptimisticLockException` (HTTP 409 in the API)
  and nothing is saved. `sylius:cancel-unpaid-orders` stops on this exception; some orders of its batch cancelled before
  the conflict may already be saved, the others (including the conflicting order) are not, and the next run finishes
  them. A paid payment (ITN `SUCCESS`) protects the order from that run. A refund in Sylius racing the ISTN of a full
  refund made in the Autopay panel may fail the same way (HTTP 409); the payment stays `refunded` either way.
