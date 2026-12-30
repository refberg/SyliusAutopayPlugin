<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusAutopayPlugin\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Refberg\SyliusAutopayPlugin\OrderPay\CaptureHttpResponseProvider;
use Refberg\SyliusAutopayPlugin\Payment\PaymentDetails;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Sylius\Component\Payment\PaymentTransitions;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Tests\Refberg\SyliusAutopayPlugin\Support\FakeAutopay;
use Tests\Refberg\SyliusAutopayPlugin\Support\MemoryLogger;
use function array_column;
use function base64_encode;
use function http_build_query;
use function str_replace;

final class ShopPaymentFlowTest extends IntegrationTestCase
{
    public function test_customer_is_redirected_to_autopay_with_server_side_amount(): void
    {
        $payment = $this->createPlacedOrder();

        $redirect = $this->payInShop();

        $orderId = $this->autopay->lastOrderId();
        $transaction = $this->autopay->transaction($orderId);
        self::assertSame('https://' . FakeAutopay::HOST . '/payment/continue/' . $transaction['attempts'][0]['remoteID'] . '/ABCDEFGH', $redirect);

        $fields = $transaction['fields'];
        self::assertSame(FakeAutopay::SERVICE_ID, $fields['ServiceID']);
        self::assertSame('15.00', $fields['Amount']);
        self::assertSame('PLN', $fields['Currency']);
        self::assertSame('Order 000000001', $fields['Description']);
        self::assertSame('buyer@example.com', $fields['CustomerEmail']);
        self::assertMatchesRegularExpression('#^http://localhost/en_US/order/after-pay/[0-9a-f-]{36}$#', $fields['ReturnURL']);
        $paymentId = $payment->getId();
        self::assertIsInt($paymentId);
        self::assertMatchesRegularExpression('#^000000001-' . $paymentId . '-[0-9a-f]{8}$#', $orderId);

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        $details = $this->details($payment);
        self::assertSame($orderId, $details->getCurrentOrderId());
        self::assertTrue($details->hasOrderOfService($orderId, FakeAutopay::SERVICE_ID));
    }

    public function test_failed_start_shows_an_error_and_lets_the_customer_try_again(): void
    {
        $payment = $this->createPlacedOrder();
        $this->autopay->failNextRequest(503);

        $this->client->request('GET', '/en_US/order/order-token/pay');
        $this->client->request('GET', (string) $this->client->getResponse()->headers->get('Location'));

        $response = $this->client->getResponse();
        self::assertTrue($response->isRedirect());
        self::assertStringContainsString('/order/after-pay/', (string) $response->headers->get('Location'));
        $session = $this->client->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        self::assertSame([CaptureHttpResponseProvider::FLASH_CAPTURE_FAILED], $session->getFlashBag()->peek('error'));
        self::assertSame('new', $this->reloadPayment($payment)->getState());

        // The next attempt starts a new transaction.
        $this->payInShop();
        self::assertCount(1, $this->autopay->orderIds());
    }

    public function test_opening_the_pay_page_again_reuses_the_autopay_transaction(): void
    {
        $this->createPlacedOrder();

        $first = $this->payInShop();
        $second = $this->payInShop();

        self::assertSame($first, $second);
        self::assertCount(1, $this->autopay->orderIds());
    }

    public function test_returning_from_autopay_does_not_pay_the_order_by_itself(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();

        // The return URL can be opened by anyone, with any parameters: it is not proof of payment.
        $this->client->request('GET', $this->returnPath($orderId) . '?' . http_build_query(['ServiceID' => FakeAutopay::SERVICE_ID, 'OrderID' => $orderId, 'Hash' => FakeAutopay::sign(FakeAutopay::SERVICE_ID, $orderId)]));

        self::assertTrue($this->client->getResponse()->isRedirect());
        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertCount(1, $this->autopay->requests('POST', '#^/webapi/transactionStatus$#'));
    }

    public function test_returning_while_autopay_is_processing_shows_thank_you_page_and_keeps_payment_unpaid(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();

        $this->client->request('GET', $this->returnPath($orderId));

        self::assertStringContainsString('/order/thank-you', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    public function test_returning_after_autopay_confirmed_the_payment_marks_it_paid(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($orderId, 'SUCCESS');

        $this->client->request('GET', $this->returnPath($orderId));

        self::assertStringContainsString('/order/thank-you', (string) $this->client->getResponse()->headers->get('Location'));
        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame('paid', $payment->getOrder()?->getPaymentState());
    }

    public function test_signed_success_itn_pays_the_order_and_is_confirmed(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($orderId, 'SUCCESS');

        $response = $this->notifyOrder($orderId);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertStringContainsString('application/xml', (string) $response->headers->get('Content-Type'));
        self::assertSame(self::confirmation($orderId, 'CONFIRMED'), $response->getContent());
        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame('paid', $payment->getOrder()?->getPaymentState());
        $details = PaymentDetails::of($payment);
        self::assertSame($orderId, $details->getCompletedOrderId());
        self::assertSame($this->autopay->transaction($orderId)['attempts'][0]['remoteID'], $details->getRemoteId($orderId));
    }

    public function test_duplicated_itns_are_confirmed_and_change_nothing(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($orderId, 'SUCCESS');

        for ($i = 0; $i < 3; ++$i) {
            self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        }

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame([], PaymentDetails::of($payment)->warnings());
        self::assertCount(3, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));
    }

    public function test_itn_with_wrong_hash_or_body_is_rejected_and_not_stored(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($orderId, 'SUCCESS');

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify($this->autopay->itnBody($orderId, sharedKey: 'attacker-key'))->getStatusCode());
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify('')->getStatusCode());
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify('transactions=not-base64!')->getStatusCode());
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify(http_build_query(['transactions' => base64_encode('<transactionList><x>')]))->getStatusCode());

        $valid = $this->autopay->itnBody($orderId, 'PENDING');
        $tampered = http_build_query(['transactions' => base64_encode(str_replace('PENDING', 'SUCCESS', FakeAutopay::transactionListXml(FakeAutopay::SERVICE_ID, [['orderID' => $orderId, 'paymentStatus' => 'PENDING']], FakeAutopay::sign(FakeAutopay::SERVICE_ID, $orderId, 'PENDING'))))]);
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify($tampered)->getStatusCode());
        self::assertNotSame($valid, $tampered);

        // Signed with the right key, but for another service.
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify($this->autopay->itnBody($orderId, serviceId: '999999'))->getStatusCode());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertCount(0, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));
        self::assertCount(0, $this->autopay->requests('POST', '#^/webapi/transactionStatus$#'));
    }

    public function test_itn_with_external_entities_is_rejected(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();

        $xml = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><transactionList><serviceID>' . FakeAutopay::SERVICE_ID . '</serviceID><transactions><transaction><orderID>' . $orderId . '</orderID><remoteID>&e;</remoteID></transaction></transactions><hash>x</hash></transactionList>';

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify(http_build_query(['transactions' => base64_encode($xml)]))->getStatusCode());
        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    public function test_itn_for_an_unknown_order_id_is_confirmed_and_ignored(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $paymentId = $payment->getId();
        self::assertIsInt($paymentId);

        // Confirmed, so Autopay does not repeat it for days, but neither stored nor processed.
        $response = $this->notify(FakeAutopay::itn(['orderID' => 'FOREIGN', 'paymentStatus' => 'SUCCESS']));
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(self::confirmation('FOREIGN', 'CONFIRMED'), $response->getContent());
        self::assertSame(Response::HTTP_OK, $this->notify(FakeAutopay::itn(['orderID' => '000000001-' . $paymentId . '-00000000', 'paymentStatus' => 'SUCCESS']))->getStatusCode());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertCount(0, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));
        self::assertCount(0, $this->autopay->requests('POST', '#^/webapi/transactionStatus$#'));
    }

    public function test_itn_for_a_method_without_credentials_returns_503_so_autopay_retries(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($orderId, 'SUCCESS');
        $this->createAutopayMethod('AUTOPAY2', FakeAutopay::SERVICE_ID, FakeAutopay::SHARED_KEY)->getGatewayConfig()?->setConfig(['environment' => 'sandbox']);
        $this->em()->flush();

        self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $this->notify($this->autopay->itnBody($orderId), 'AUTOPAY2')->getStatusCode());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
        self::assertCount(0, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mismatches(): iterable
    {
        yield 'amount' => ['amount', '0.01'];
        yield 'currency' => ['currency', 'EUR'];
    }

    #[DataProvider('mismatches')]
    public function test_transaction_that_does_not_match_the_payment_never_pays_it(string $field, string $value): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $body = $this->autopay->itnBody($orderId, 'SUCCESS');
        $this->autopay->setStatus($orderId, 'SUCCESS');
        $this->autopay->overrideTransaction($orderId, $field, $value);

        $response = $this->notify($body);

        // Processed for good: confirmed, so Autopay stops repeating it.
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(self::confirmation($orderId, 'CONFIRMED'), $response->getContent());
        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    public function test_itn_status_is_not_trusted(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();

        // Correctly signed, claims SUCCESS, but the Autopay API still reports PENDING.
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId, 'SUCCESS')->getStatusCode());

        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    public function test_late_pending_and_failure_itns_do_not_undo_the_payment(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($orderId, 'SUCCESS');
        $this->notifyOrder($orderId);

        $this->autopay->addAttempt($orderId, 'FAILURE');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId, 'PENDING')->getStatusCode());
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId, 'FAILURE')->getStatusCode());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    public function test_failed_transaction_keeps_the_payment_open_and_a_later_attempt_pays_it(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        // The customer left the Autopay page without choosing a channel.
        $this->autopay->setStatus($orderId, 'FAILURE');

        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        self::assertSame('new', $this->reloadPayment($payment)->getState());

        // Later the customer pays the same OrderID, e.g. from the browser history.
        $this->autopay->addAttempt($orderId, 'SUCCESS');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame('paid', $payment->getOrder()?->getPaymentState());
        self::assertSame([], PaymentDetails::of($payment)->warnings());
    }

    public function test_other_open_transactions_are_cancelled_once_the_payment_is_paid(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $firstOrderId = $this->autopay->lastOrderId();
        // A second attempt in another tab.
        $this->finalizeCaptureRequests(PaymentRequestTransitions::TRANSITION_FAIL);
        $this->payInShop();
        $secondOrderId = $this->autopay->lastOrderId();

        $this->autopay->setStatus($secondOrderId, 'SUCCESS');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($secondOrderId)->getStatusCode());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        self::assertSame([$firstOrderId], $this->autopay->cancelRequests());
        self::assertSame('FAILURE', $this->autopay->transaction($firstOrderId)['attempts'][0]['paymentStatus']);
        self::assertSame('FAILURE', $this->details($payment)->getOrderStatus($firstOrderId));
    }

    public function test_return_from_autopay_completes_the_payment_paid_with_another_transaction_when_reading_the_first_one_fails(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $this->finalizeCaptureRequests(PaymentRequestTransitions::TRANSITION_FAIL);
        $this->payInShop();
        // MySQL reorders the keys of JSON objects, so the order of reading depends on the random part of the OrderIDs.
        [$failingOrderId, $paidOrderId] = $this->details($payment)->getOpenOrderIds();
        $this->autopay->setStatus($paidOrderId, 'SUCCESS');
        $this->autopay->failNextRequest(503);

        $this->client->request('GET', $this->returnPath($failingOrderId));

        self::assertTrue($this->client->getResponse()->isRedirect());
        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        $details = PaymentDetails::of($payment);
        self::assertSame($paidOrderId, $details->getCompletedOrderId());
        self::assertSame([$failingOrderId], $this->autopay->cancelRequests());
        self::assertSame('FAILURE', $details->getOrderStatus($failingOrderId));
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $this->paymentRequests(PaymentRequestInterface::ACTION_STATUS)[0]->getState());
    }

    public function test_failed_transaction_is_asked_to_be_cancelled_once_another_one_pays_the_payment(): void
    {
        $logger = new MemoryLogger();
        self::getContainer()->set('monolog.logger.autopay', $logger);
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $failedOrderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($failedOrderId, 'FAILURE');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($failedOrderId)->getStatusCode());
        $this->finalizeCaptureRequests(PaymentRequestTransitions::TRANSITION_FAIL);
        $this->payInShop();
        $paidOrderId = $this->autopay->lastOrderId();

        $this->autopay->setStatus($paidOrderId, 'SUCCESS');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($paidOrderId)->getStatusCode());

        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        self::assertSame([$failedOrderId], $this->autopay->cancelRequests());
        self::assertNotContains('warning', array_column($logger->records, 'level'));
    }

    public function test_attempt_started_again_for_a_failed_transaction_is_cancelled_once_another_one_pays_the_payment(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $failedOrderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($failedOrderId, 'FAILURE');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($failedOrderId)->getStatusCode());
        $this->finalizeCaptureRequests(PaymentRequestTransitions::TRANSITION_FAIL);
        $this->payInShop();
        $paidOrderId = $this->autopay->lastOrderId();
        // The customer opens the old link again and starts another attempt that waits for the payment.
        $this->autopay->addAttempt($failedOrderId, 'PENDING');

        $this->autopay->setStatus($paidOrderId, 'SUCCESS');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($paidOrderId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame($paidOrderId, PaymentDetails::of($payment)->getCompletedOrderId());
        self::assertSame([$failedOrderId], $this->autopay->cancelRequests());
        self::assertSame('FAILURE', $this->autopay->transaction($failedOrderId)['attempts'][1]['paymentStatus']);
    }

    public function test_failed_transaction_paid_before_it_could_be_cancelled_is_flagged(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $failedOrderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($failedOrderId, 'FAILURE');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($failedOrderId)->getStatusCode());
        $this->finalizeCaptureRequests(PaymentRequestTransitions::TRANSITION_FAIL);
        $this->payInShop();
        $paidOrderId = $this->autopay->lastOrderId();
        // The customer also pays the old link; its ITN comes after the other one.
        $this->autopay->addAttempt($failedOrderId, 'SUCCESS');

        $this->autopay->setStatus($paidOrderId, 'SUCCESS');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($paidOrderId)->getStatusCode());
        self::assertSame([$failedOrderId], $this->autopay->cancelRequests());
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($failedOrderId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        $details = PaymentDetails::of($payment);
        self::assertSame($paidOrderId, $details->getCompletedOrderId());
        self::assertSame([['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'order_id' => $failedOrderId]], $details->warnings());
    }

    public function test_payment_started_by_another_method_of_the_same_service_keeps_its_method(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        // A second Sylius method on the same service (e.g. for another channel) receives the service's ITNs.
        $this->createAutopayMethod('AUTOPAY_B2B', FakeAutopay::SERVICE_ID, FakeAutopay::SHARED_KEY);
        $this->em()->flush();
        $this->autopay->setStatus($orderId, 'SUCCESS');

        self::assertSame(Response::HTTP_OK, $this->notify($this->autopay->itnBody($orderId), 'AUTOPAY_B2B')->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        self::assertSame([], PaymentDetails::of($payment)->warnings());
    }

    public function test_successful_retry_on_the_autopay_page_after_a_failed_attempt_pays_the_order(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($orderId, 'FAILURE');
        $remoteId = $this->autopay->addAttempt($orderId, 'SUCCESS');

        // ITNs of both attempts arrive, the failed one last.
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId, 'SUCCESS')->getStatusCode());
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId, 'FAILURE')->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame($remoteId, PaymentDetails::of($payment)->getRemoteId($orderId));
    }

    public function test_order_id_paid_twice_on_the_autopay_page_is_flagged(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($orderId, 'SUCCESS');
        $this->autopay->addAttempt($orderId, 'SUCCESS');

        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame([['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'order_id' => $orderId]], PaymentDetails::of($payment)->warnings());
    }

    public function test_two_paid_transactions_never_pay_the_sylius_order_twice(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $firstOrderId = $this->autopay->lastOrderId();

        // The first attempt is abandoned; the customer starts a new one.
        $this->finalizeCaptureRequests(PaymentRequestTransitions::TRANSITION_FAIL);
        $this->payInShop();
        $secondOrderId = $this->autopay->lastOrderId();
        self::assertNotSame($firstOrderId, $secondOrderId);

        $this->autopay->setStatus($secondOrderId, 'SUCCESS');
        $this->notifyOrder($secondOrderId);
        $this->autopay->setStatus($firstOrderId, 'SUCCESS');
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($firstOrderId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        $details = PaymentDetails::of($payment);
        self::assertSame($secondOrderId, $details->getCompletedOrderId());
        self::assertSame([['type' => PaymentDetails::WARNING_DUPLICATE_PAYMENT, 'order_id' => $firstOrderId]], $details->warnings());
    }

    /**
     * A1 (docs/autopay.md); Autopay repeats an ITN until it gets a correct answer.
     */
    #[TestWith([503, 'SYSTEM_ERROR'])]
    #[TestWith([200, 'INVALID_HASH'])]
    #[TestWith([401, ''])]
    #[TestWith([403, ''])]
    public function test_transient_or_authorization_api_error_returns_5xx_so_autopay_retries(int $httpStatus, string $errorName): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($orderId, 'SUCCESS');
        $this->autopay->failNextRequest($httpStatus, $errorName);

        $this->client->catchExceptions(true);
        self::assertGreaterThanOrEqual(500, $this->notifyOrder($orderId)->getStatusCode());
        self::assertSame('new', $this->reloadPayment($payment)->getState());

        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    /**
     * An ITN rejected for good is confirmed, so Autopay stops repeating it.
     */
    public function test_permanent_api_error_is_confirmed_and_recorded(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $this->autopay->failNextRequest(200, 'TRANSACTION_NOT_FOUND');

        $response = $this->notifyOrder($orderId);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(self::confirmation($orderId, 'CONFIRMED'), $response->getContent());
        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY);
        self::assertSame(PaymentRequestInterface::STATE_FAILED, $requests[0]->getState());
        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    /**
     * A5 (docs/autopay.md).
     */
    #[TestWith(['notification'])]
    #[TestWith(['return'])]
    public function test_payment_made_at_autopay_after_the_customer_switched_payment_method_completes_it_with_a_warning(string $confirmedBy): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $payment = $this->switchToBankTransfer($payment);

        $this->autopay->setStatus($orderId, 'SUCCESS');
        if ('notification' === $confirmedBy) {
            self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
            $this->client->request('GET', $this->returnPath($orderId));
            self::assertTrue($this->client->getResponse()->isRedirect());
        } else {
            $this->client->request('GET', $this->returnPath($orderId));
            self::assertTrue($this->client->getResponse()->isRedirect());
            self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        }

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        $details = PaymentDetails::of($payment);
        self::assertSame($orderId, $details->getCompletedOrderId());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'order_id' => $orderId]], $details->warnings());

        // The restored Autopay method lets an admin refund reach Autopay.
        $stateMachine = self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine');
        $stateMachine->apply($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_REFUND);
        $this->em()->flush();

        self::assertCount(1, $this->autopay->requests('POST', '#^/settlementapi/transactionRefund$#'));
    }

    #[TestWith(['notification'])]
    #[TestWith(['return'])]
    public function test_pending_transaction_after_the_customer_switched_payment_method_keeps_the_new_method(string $checkedBy): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $this->switchToBankTransfer($payment);

        if ('notification' === $checkedBy) {
            self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        } else {
            $this->client->request('GET', $this->returnPath($orderId));
            self::assertTrue($this->client->getResponse()->isRedirect());
        }

        $payment = $this->reloadPayment($payment);
        self::assertSame('new', $payment->getState());
        self::assertSame('BANK_TRANSFER', $payment->getMethod()?->getCode());
        self::assertSame([], PaymentDetails::of($payment)->warnings());
    }

    public function test_payment_made_in_the_old_transaction_after_switching_to_another_autopay_service_is_refunded_with_the_paid_method(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();

        $payment = $this->reloadPayment($payment);
        $payment->setMethod($this->createAutopayMethod('AUTOPAY2', '999999', 'other-shared-key'));
        $this->em()->flush();
        $this->autopay->setStatus($orderId, 'SUCCESS');

        // The return from Autopay checks the status with the method of the capture request.
        $this->client->request('GET', $this->returnPath($orderId));
        self::assertTrue($this->client->getResponse()->isRedirect());
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());

        $payment = $this->reloadPayment($payment);
        self::assertSame('completed', $payment->getState());
        self::assertSame(self::METHOD_CODE, $payment->getMethod()?->getCode());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'order_id' => $orderId]], PaymentDetails::of($payment)->warnings());

        $stateMachine = self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine');
        $stateMachine->apply($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_REFUND);
        $this->em()->flush();

        self::assertSame(self::METHOD_CODE, $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND)[0]->getMethod()->getCode());
        self::assertCount(1, $this->autopay->requests('POST', '#^/settlementapi/transactionRefund$#'));
    }

    public function test_api_status_check_with_another_autopay_service_leaves_the_old_transaction_alone(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $payment = $this->reloadPayment($payment);
        $method = $this->createAutopayMethod('AUTOPAY2', '999999', 'other-shared-key');
        $channel = $payment->getOrder()?->getChannel();
        self::assertNotNull($channel);
        $method->addChannel($channel);
        $payment->setMethod($method);
        $this->em()->flush();
        $this->autopay->setStatus($orderId, 'SUCCESS');

        $status = $this->postPaymentRequest(['paymentId' => $payment->getId(), 'paymentMethodCode' => 'AUTOPAY2', 'action' => 'status']);
        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        // The old transaction cannot be read with the new service's credentials; its ITN still completes the payment.
        self::assertSame('completed', $status['state']);
        self::assertSame('new', self::at($status, 'responseData', 'payment_state'));
        self::assertCount(0, $this->autopay->requests('POST', '#^/webapi/transactionStatus$#'));
        self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    public function test_itn_of_another_autopay_service_never_pays_the_payment(): void
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $this->createAutopayMethod('AUTOPAY2', '999999', 'other-shared-key');
        $this->em()->flush();
        $this->autopay->setStatus($orderId, 'SUCCESS');

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify($this->autopay->itnBody($orderId), 'AUTOPAY2')->getStatusCode());
        // Signed by the other service: confirmed, but its OrderIDs are not this payment's.
        self::assertSame(Response::HTTP_OK, $this->notify($this->autopay->itnBody($orderId, sharedKey: 'other-shared-key', serviceId: '999999'), 'AUTOPAY2')->getStatusCode());
        self::assertCount(0, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));

        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    #[TestWith(['notification'])]
    #[TestWith(['return'])]
    public function test_capture_request_is_completed_when_autopay_confirms_the_transaction(string $confirmedBy): void
    {
        $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($orderId, 'SUCCESS');

        if ('notification' === $confirmedBy) {
            self::assertSame(Response::HTTP_OK, $this->notifyOrder($orderId)->getStatusCode());
        } else {
            $this->client->request('GET', $this->returnPath($orderId));
            self::assertTrue($this->client->getResponse()->isRedirect());
        }

        $captures = $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE);
        self::assertCount(1, $captures);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $captures[0]->getState());
        self::assertSame($orderId, $captures[0]->getResponseData()['order_id'] ?? null);
    }

    #[TestWith(['notification'])]
    #[TestWith(['return'])]
    public function test_paying_again_after_a_failed_transaction_reuses_it_without_an_error(string $checkedBy): void
    {
        $payment = $this->createPlacedOrder();
        $first = $this->payInShop();
        $failedOrderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($failedOrderId, 'FAILURE');

        if ('notification' === $checkedBy) {
            self::assertSame(Response::HTTP_OK, $this->notifyOrder($failedOrderId)->getStatusCode());
        } else {
            $this->client->request('GET', $this->returnPath($failedOrderId));
            self::assertTrue($this->client->getResponse()->isRedirect());
        }
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE)[0]->getState());
        self::assertSame('new', $this->reloadPayment($payment)->getState());

        $second = $this->payInShop();

        $session = $this->client->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        self::assertNotContains(CaptureHttpResponseProvider::FLASH_CAPTURE_FAILED, $session->getFlashBag()->peek('error'));
        self::assertSame($first, $second);
        self::assertSame([$failedOrderId], $this->autopay->orderIds());
        self::assertSame('new', $this->reloadPayment($payment)->getState());
    }

    private function switchToBankTransfer(PaymentInterface $payment): PaymentInterface
    {
        $bankTransfer = $this->factory('payment_method')->createNew();
        self::assertInstanceOf(PaymentMethodInterface::class, $bankTransfer);
        $bankTransfer->setCode('BANK_TRANSFER');
        $bankTransfer->setCurrentLocale('en_US');
        $bankTransfer->setFallbackLocale('en_US');
        $bankTransfer->setName('Bank transfer');
        $payment = $this->reloadPayment($payment);
        $payment->setMethod($bankTransfer);
        $this->em()->persist($bankTransfer);
        $this->em()->flush();

        return $payment;
    }

    private function finalizeCaptureRequests(string $transition): void
    {
        $stateMachine = self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine');

        foreach ($this->paymentRequests(PaymentRequestInterface::ACTION_CAPTURE) as $request) {
            if ($stateMachine->can($request, PaymentRequestTransitions::GRAPH, $transition)) {
                $stateMachine->apply($request, PaymentRequestTransitions::GRAPH, $transition);
            }
        }
        $this->em()->flush();
    }

    private static function confirmation(string $orderId, string $confirmation): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
            '<confirmationList><serviceID>' . FakeAutopay::SERVICE_ID . '</serviceID>' .
            '<transactionsConfirmations><transactionConfirmed><orderID>' . $orderId . '</orderID>' .
            '<confirmation>' . $confirmation . '</confirmation></transactionConfirmed></transactionsConfirmations>' .
            '<hash>' . FakeAutopay::sign(FakeAutopay::SERVICE_ID, $orderId, $confirmation) . '</hash></confirmationList>';
    }
}
