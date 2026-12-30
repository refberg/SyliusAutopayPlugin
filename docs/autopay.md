# Autopay: integration facts and assumptions

This page fills in the "to be checked with the operator" part of the plugin plan. The facts come from the
official Autopay documentation for online payments (<https://developers.autopay.pl/online/dokumentacja>), the
official Autopay PHP SDK (`bluepayment-plugin/bm-sdk`, including its test vectors) and the official Magento 2 module.
What the documentation does not state, or what was not checked in the Autopay test environment yet, is an
**assumption** with an ID (A1–A6). The same IDs mark the tests that depend on them, and
`tests/Sandbox/SandboxFlowTest.php` checks what can be checked automatically.

Status on 2026-12-21 (`main` at `fa0ca53`, test environment, partly through the public demo shop): A4 and A5 are
confirmed, A1 is confirmed for the status read that ITNs trigger, A2 and A3 are not confirmed (no ISTN was received).
The refund status read was checked on 2026-12-22 (see [Refunds](#refunds)).
Release 1.0.0 ships with A2 and A3 open, because ISTN is optional
(see [ISTN](#istn-settlement-and-refund-notifications)).
Status on 2026-12-30 (test service with ISTN enabled by Autopay, public demo shop with 1.0.0): A3 is confirmed, A2 is
confirmed indirectly, and ISTNs have another format than the documented one, which adds A6. The A1 error names, ISTNs of
settlements and ISTNs with `FAILURE` are still open.

## Hosts

| Environment | Base URL                       |
|-------------|--------------------------------|
| test        | `https://testpay.autopay.eu`   |
| production  | `https://pay.autopay.eu`       |

## Authentication and hash

There is no token: every request and every message carries `Hash`, which is
`hash(algorithm, value1|value2|...|sharedKey)` over the field values in the order of their numbers in the
documentation. Empty values are skipped, without a separator. The algorithm is set by Autopay for the service ID:
SHA-256 (default) or SHA-512. The implementation matches the documented example and three test vectors of the
Autopay SDK (`tests/Unit/Signature/SignatureVerifierTest.php`).

Errors come as an `<error>` document (`statusCode`, `name`, `description`) or, for some calls, as
`confirmation=NOTCONFIRMED` with a `reason`; usually with HTTP 200. The documentation says the list of errors is not
maintained and only `description` is reliable.

- **A1** – The plugin treats the error names `INVALID_HASH` (documented), `WRONG_HASH` and `INVALID_SERVICE_ID`
  (not documented), and HTTP 401/403 without an error name, as rejected credentials: an ITN that hits one is
  answered with HTTP 5xx, so Autopay repeats it after the merchant fixes the configuration.
  Checked on the test environment on 2026-12-21: `transactionStatus` with a wrong shared key or a wrong service ID
  answers HTTP 403 without an error name, which the plugin treats as rejected credentials. The error names
  `WRONG_HASH` and `INVALID_SERVICE_ID` were not seen.

## Starting a transaction (pre-transaction)

`POST /payment` with `BmHeader: pay-bm-continue-transaction-url` and the fields
`ServiceID (1), OrderID (2), Amount (3), Description (4), Currency (6), CustomerEmail (7), ValidityTime (19),
ReturnURL (49), Hash`. The answer is `<transaction><status/><redirecturl/><orderID/><remoteID/><hash/></transaction>`,
whose hash the plugin verifies; a refused start is `<transaction><orderID/><confirmation>NOTCONFIRMED</confirmation>
<reason/></transaction>`.

- `OrderID`: up to 32 characters of `[A-Za-z0-9_-]`. The plugin generates a new one per payment attempt:
  `<order number>-<payment ID>-<8 hex>`. Autopay does not check its uniqueness by default; the plugin never reuses one.
- `Description`: up to 79 characters, Latin letters, digits and `. : - ,`; the plugin strips anything else.
- `CustomerEmail` is required by Autopay.
- `ValidityTime` (CET): default 6 days, at most 31 days; after it the link stops working and late transfers are
  returned to the payer. Set by `refberg_autopay.transaction_validity`.
- `ReturnURL`: dynamic return address.
- The ITN address is not sent with the transaction: it is configured by Autopay for the service ID.

## Transaction status

`POST /webapi/transactionStatus` (`BmHeader: pay-bm`) with `ServiceID, OrderID, Hash` returns every transaction
(`remoteID`) of the `OrderID`: the customer can start several on the Autopay page, for example by changing the payment
channel. The answer is signed: `serviceID` followed by `orderID|remoteID|amount|currency|gatewayID|paymentDate|
paymentStatus|paymentStatusDetails` of each transaction in order; the plugin verifies it. More than 50 transactions of
one `OrderID` give HTTP 403 with `LIMIT_REQUESTED_TRANSACTIONS_WITH_THE_SAME_ORDER_ID_AND_SERVICE_ID_EXCEEDED`.

`paymentStatus` is `PENDING`, `SUCCESS` or `FAILURE`. One transaction never goes from `SUCCESS` to another status
(except special business agreements). Following the documentation's proposal, the plugin treats an `OrderID` as:

| Transactions of the OrderID                | Plugin                                              |
|--------------------------------------------|-----------------------------------------------------|
| at least one `SUCCESS`                     | `SUCCESS`; more than one: `duplicate_payment` warning |
| a `PENDING` one and no `SUCCESS`           | `PENDING`                                           |
| only `FAILURE`                             | `FAILURE` – the Sylius payment stays `new`, a new attempt can still pay it |

- **A4** – Checked on the test environment on 2026-12-18, also on an answer with two transactions of one `OrderID`:
  the elements of each transaction come in another order than the hash: `orderID, remoteID, gatewayID, paymentDate,
  paymentStatus, paymentStatusDetails, amount, currency` (`gatewayID`, `paymentDate` and `paymentStatusDetails` when
  present). The plugin computes the hash in the documented order, whatever the order of the elements.

## ITN (transaction notifications)

Autopay posts the form field `transactions` with a base64-encoded `<transactionList>` with exactly one transaction.
The hash covers the values of all elements in order (except `hash`). The merchant answers with
`<confirmationList>` signed with `serviceID|orderID|confirmation`. Without a correct answer Autopay repeats the
message: 12 times every 3 minutes, 144 times every 10 minutes, 48 times every hour, then 5 times every day
(about 8 days in total).

- The plugin uses only `orderID` (and checks `serviceID`): the state is always read again from the transaction status
  API and validated (service ID, OrderID, amount, currency) before the payment changes.
- An ITN rejected for good (for example an amount mismatch) is still answered `CONFIRMED`, so Autopay stops
  repeating it; the payment request keeps the reason. Temporary errors answer HTTP 5xx, which is not a correct answer,
  so Autopay repeats the ITN.
- In models where Autopay adds its commission to the amount, the ITN `amount` is higher than the started amount
  (`startAmount` holds the original). The plugin does not support these models: such a payment never completes.
- The customer's return (`ReturnURL?ServiceID=...&OrderID=...&Hash=...`) is never treated as proof of payment.
- Checked on the test environment on 2026-12-21 through the demo shop: the ITN of a transaction paid on the Autopay
  test page was delivered, accepted and completed the payment after the status read; repeated ITNs of the same
  `OrderID` left it unchanged.

## Refunds

`POST /settlementapi/transactionRefund` with `ServiceID, MessageID, RemoteID, Amount, Currency, Hash`; the answer is
`<transactionRefund><serviceID/><messageID/><hash/></transactionRefund>` signed with `serviceID|messageID`.
`MessageID` (32 characters) is never refunded twice, but a repeated `MessageID` is not confirmed: the test environment
(2026-12-18) answers HTTP 200 with `<error>` `MESSAGE_ID_NOT_UNIQUE` ("ID komunikatu <id> nie jest unikalny"), while
`outDetails/v2` knows the first refund. The plugin then records the status read from `outDetails/v2`, whatever the
HTTP status of the error. An `outDetails/v2` answer with an invalid hash or `messageId` is treated as a temporary
error: a refund still `REQUESTING` stays `REQUESTING` and is requested again, a `PENDING` one stays `PENDING` and its
status is read again. When the status cannot be read for a reason other than a temporary error (e.g. `outDetails/v2`
does not know the `MessageID`, or its answer has no status), the refund stays `PENDING` with an error in the log;
`refberg:autopay:refresh-refunds` reads the status again and reports a failed read on every run, and the refund is
handled manually in the Autopay panel if this persists. When Autopay rejects the credentials, the refund also stays
`PENDING`, and its status is read again once the configuration is fixed. The command reads only payments updated within
its `--days` window (30 by default) and a failed read does not update the payment, so an older refund is read with
`refberg:autopay:refresh-refunds --days N`.
The plugin derives `MessageID` from the refund payment request hash. A full refund can be made once; partial refunds
as long as their sum does not exceed the transaction. Refunds are possible up to 12 months back (BLIK: 6 months),
otherwise `TRANSACTION_TOO_OLD_TO_REFUND`. A confirmed request is processed asynchronously (up to 30 minutes) and
can still fail.

The status of a refund is read with `POST /settlementapi/outDetails/v2` (JSON `serviceId, messageId,
method=TRANSACTION_REFUND, hash`; answer `serviceId, messageId, status, remoteOutId, hash, errorStatus...`, signed with
`serviceId|messageId|status|remoteOutId`). `DONE` is final; `CANCELED_NO_FUNDS_ON_BALANCE`,
`CANCELED_AMOUNT_EXCEEDS_TRANSACTION` and `CANCELED_MANUALLY_BY_SERVICES` are final failures; `NEW`,
`WAITING_FOR_TRANSFER_DATA`, `COMMISSIONS_CALCULATED`, `FAILED_ATTEMPT_OF_BALANCE_CHANGE` and `PROCESSING` are in progress.
The `refberg:autopay:refresh-refunds` command reads it. Checked on the test environment on 2026-12-22 with the API
client: a refund of PLN 1.00 requested with `transactionRefund` was in progress right after the request (the plugin
maps every status other than `DONE` and `CANCELED_*` to `PENDING`; the status name Autopay sent was not recorded) and
`DONE` 10 seconds later, and the answer hash was verified with the shared key of the service. An unknown `MessageID`
gives HTTP 200 with `TRANSACTION_NOT_FOUND`, which the plugin treats as a failed status read. On the same day, in the
public demo shop, a refund of PLN 22.17 from Sylius was recorded as `PENDING`, and the command run 25 seconds later
changed it to `DONE`.

### ISTN (settlement and refund notifications)

When Autopay enables ISTN for the service (it is off by default and has to be requested together with its address), it
notifies about every payout, including refunds made in the Autopay panel. The document has the same envelope as an ITN;
according to the documentation its transaction has `isRefund`, `orderID` (the refunded transaction), `orderOutID` (the
`MessageID` of a refund requested through the API), `remoteID`, `remoteOutID`, `amount`, `currency` and `transferStatus`
(`PENDING`, `SUCCESS`, `FAILURE`; the basic model sends only `SUCCESS`). The answer refers to `remoteOutID`.

The plugin maps `SUCCESS` to `DONE`, `FAILURE` to `CANCELED` and `PENDING` to `PENDING`. A refund requested by Sylius
is found by its `MessageID`; any other refund of the paid `OrderID` is recorded as external (made in the panel) and,
once done refunds cover the payment, the payment is moved to `refunded`. ISTNs about settlements are confirmed and
ignored. `DONE` never changes and `CANCELED` changes only to `DONE`, so a late `PENDING` changes neither.

The ISTNs received on 2026-12-30 have no `isRefund`, `orderID` and `orderOutID`. Their transaction has, in this order:

- `remoteID`: the paid transaction; missing in a payout of the service balance,
- `remoteOutID`: `RF_…` for a refund, `BP_…` for a payout of the service balance,
- `amount`, `currency`, `transferDate` (not in `PENDING`), `transferStatus`, `transferStatusDetails` (not in `PENDING`),
- `title`, `receiverBank`, `receiverNRB`, `receiverName`, `receiverAddress` (only in the last message of a refund),
  `senderBank` and `senderNRB` (not in `PENDING`).

The format is the same for a refund requested through the API and for one made in the Autopay panel. Each refund gave
three ISTNs within about a minute: `PENDING`, `SUCCESS`, and `SUCCESS` again with `receiverAddress`. The hash covers the
values in document order, as for ITNs. The plugin handles an ISTN about a refund without `orderID` as follows:

- The payment is the completed or refunded one whose completed `OrderID` was paid with the `remoteID` on the same
  service ID, however old it is. Without such a payment the ISTN is logged, confirmed and ignored.
- When the payment has a refund requested by Sylius that is not canceled, has the same amount and currency and is not
  linked to another `remoteOutID`, the ISTN is about that refund: the plugin links it to the `remoteOutID` and reads its
  status from `outDetails/v2` (a refund still `REQUESTING` is requested again). If it is still in progress there at the
  last ISTN, `refberg:autopay:refresh-refunds` completes it. When the refund is canceled after that read, or was
  canceled before with the same `remoteOutID`, an ISTN `SUCCESS` changes it to `DONE`: for example Autopay refuses the
  repeated request because the refund was made in the panel. A `FAILURE` that `outDetails/v2` does not confirm links
  nothing, because it can be a late one of an earlier panel refund of the same amount.
  If a refund canceled before it was linked to a `remoteOutID` is made after all, its ISTN `SUCCESS` is recorded as a
  separate external refund; the canceled one stays canceled, so the amount counts once.
- Any other refund, also a partial one, was made in the Autopay panel and cannot be read back, because `outDetails/v2`
  needs our `MessageID`. It is recorded as external in the payment details, with the status of the signed ISTN, when its
  currency matches and its amount does not exceed the payment. Once done refunds cover the payment, it is moved to
  `refunded`, without requesting a refund from Autopay.

ISTN is optional: Autopay enables it on the merchant's request. Without ISTN, refunds made in the Autopay panel do not
reach Sylius. With and without ISTN, schedule `refberg:autopay:refresh-refunds` (for example from cron): it updates the
status of refunds requested from Sylius that are still in progress and requests again those that did not reach Autopay.

- **A2** – The ISTN answer is signed with `serviceID|remoteOutID|confirmation` (the documentation shows the structure
  only). Confirmed indirectly on 2026-12-30: no ISTN was repeated after this answer; Autopay did not confirm the order
  explicitly.
- **A3** – Autopay can send ISTNs to the same address as ITNs (`/payment-methods/{code}`); otherwise ask Autopay to use it.
  Confirmed on 2026-12-30, after Autopay enabled ISTN for the test service. Before that, on 2026-12-21 and 2026-12-22,
  no ISTN arrived after refunds requested through the API and in the Autopay panel (PLN 1.00 each, done by Autopay
  within seconds), although the ISTN address of the test service in the Autopay panel was the ITN address.
  Setting the address is not enough: Autopay has to enable ISTN for the service.
- **A6** – In an ISTN without `isRefund`, the `RF_` prefix of `remoteOutID` means a refund and any other prefix does not.
  Autopay does not document the prefixes. In the Autopay test panel (transactions from 2026-12-18 to 2026-12-30) every
  refund has `RF_`, every balance payout `BP_` and every daily settlement `SE_`. If Autopay changes the prefix, ISTNs
  about refunds are confirmed and ignored again: `refberg:autopay:refresh-refunds` still reads the status of refunds
  requested by Sylius, but refunds made in the Autopay panel do not reach Sylius. Not received yet: the ISTN of a
  settlement and an ISTN with `FAILURE`.

## Cancellation

`POST /webapi/transactionCancel` (`BmHeader: pay-bm`) with `ServiceID, MessageID, OrderID, Hash` cancels every
transaction of the `OrderID` that waits for a payment. Answer: `<transaction><serviceID/><messageID/><confirmation/>
<reason/><hash/></transaction>`, signed for `CONFIRMED`. Reasons: `CANCELED_FULLY`, `CANCELED_PARTIALLY` (some were
already paid), `INCORRECT_PAYMENT_STATUS` (none was waiting), `TRANSACTION_NOT_FOUND`. After a cancellation no new
transaction with the same `OrderID` can be started, and Autopay sends an ITN with `FAILURE`.

## Changing the payment method after the redirect

- **A5** – A transaction started before the customer switched to another method in Sylius can still be paid on the
  Autopay page until `ValidityTime`. The plugin handles it (the ITN of the old transaction completes the payment and
  restores the Autopay method). Checked on the test environment on 2026-12-21 through the demo shop: after the switch
  to bank transfer, the old Autopay link could still be paid, and its ITN completed the payment with the Autopay method
  restored and the `paid_with_previous_payment_method` warning.

## Manual checks in the test environment

1. Payment accepted and rejected on the Autopay test page; ITN delivered to a public URL (tunnel).
2. Refund from the Sylius admin panel; ISTN (if enabled) or `bin/console refberg:autopay:refresh-refunds`.
3. Refund in the Autopay panel with ISTN enabled (A2, A3, A6), then a refund from Sylius.
4. Cancellation of the payment in Sylius, then an attempt to pay the old link.
5. Switching the payment method after the redirect, then payment of the old transaction (A5).
