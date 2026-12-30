<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusAutopayPlugin\Unit\CommandHandler;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Refberg\SyliusAutopayPlugin\Api\Exception\AutopayApiException;
use Refberg\SyliusAutopayPlugin\Command\NotifyPaymentRequest;
use Refberg\SyliusAutopayPlugin\CommandHandler\NotifyPaymentRequestHandler;
use Refberg\SyliusAutopayPlugin\Config\CredentialsResolver;
use Refberg\SyliusAutopayPlugin\Notification\Notification;
use Refberg\SyliusAutopayPlugin\Notification\NotificationParser;
use Refberg\SyliusAutopayPlugin\Payment\PaymentDetails;
use Refberg\SyliusAutopayPlugin\Payment\PaymentLockerInterface;
use Refberg\SyliusAutopayPlugin\Payment\PaymentStateApplierInterface;
use Refberg\SyliusAutopayPlugin\Payment\PaymentSynchronizerInterface;
use Refberg\SyliusAutopayPlugin\Payment\RefundSynchronizerInterface;
use Refberg\SyliusAutopayPlugin\Payment\TransactionCancellerInterface;
use Refberg\SyliusAutopayPlugin\Signature\SignatureVerifier;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use Tests\Refberg\SyliusAutopayPlugin\Support\FakeAutopay;
use Tests\Refberg\SyliusAutopayPlugin\Support\HandlerFixtures;
use Tests\Refberg\SyliusAutopayPlugin\Support\MemoryLogger;
use Tests\Refberg\SyliusAutopayPlugin\Support\PaymentStateMachine;
use function array_column;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function hash;
use function in_array;
use function substr;

final class NotifyPaymentRequestHandlerTest extends TestCase
{
    public function test_stored_itn_is_verified_again(): void
    {
        $synchronizer = self::createMock(PaymentSynchronizerInterface::class);
        $synchronizer->expects(self::never())->method('synchronize');
        [$handler, $paymentRequest] = $this->handler($synchronizer, FakeAutopay::itn(['orderID' => 'O1', 'paymentStatus' => 'SUCCESS'], 'attacker-key'));

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
        self::assertSame(['error' => 'Invalid notification hash or body.'], $paymentRequest->getResponseData());
    }

    public function test_order_id_of_another_payment_is_rejected(): void
    {
        $synchronizer = self::createMock(PaymentSynchronizerInterface::class);
        $synchronizer->expects(self::never())->method('synchronize');
        [$handler, $paymentRequest] = $this->handler($synchronizer, FakeAutopay::itn(['orderID' => 'OTHER', 'paymentStatus' => 'SUCCESS']));

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
    }

    #[TestWith([503, null])]
    #[TestWith([200, 'INVALID_HASH'])]
    #[TestWith([401, null])]
    public function test_errors_worth_a_retry_are_rethrown(int $httpStatus, ?string $errorName): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willThrowException(new AutopayApiException('failed', $httpStatus, $errorName));
        [$handler, $paymentRequest] = $this->handler($synchronizer, FakeAutopay::itn(['orderID' => 'O1', 'paymentStatus' => 'SUCCESS']));

        try {
            $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));
            self::fail('Expected an exception.');
        } catch (AutopayApiException) {
            self::assertSame(PaymentRequestInterface::STATE_NEW, $paymentRequest->getState());
        }
    }

    public function test_permanent_error_fails_the_request(): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willThrowException(new AutopayApiException('not found', 404));
        [$handler, $paymentRequest] = $this->handler($synchronizer, FakeAutopay::itn(['orderID' => 'O1', 'paymentStatus' => 'SUCCESS']));

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
    }

    public function test_completed_payment_gets_the_paid_method_back(): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $payment): string {
            $payment->setState(PaymentInterface::STATE_COMPLETED);

            return PaymentStateApplierInterface::RESULT_COMPLETED;
        });
        [$handler, $paymentRequest, $payment, $method] = $this->handler($synchronizer, FakeAutopay::itn(['orderID' => 'O1', 'paymentStatus' => 'SUCCESS']));
        $other = new PaymentMethod();
        $other->setCode('BANK_TRANSFER');
        $payment->setMethod($other);

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $paymentRequest->getState());
        self::assertSame([
            'type' => Notification::TYPE_TRANSACTION,
            'order_id' => 'O1',
            'result' => PaymentStateApplierInterface::RESULT_COMPLETED,
            'payment_state' => PaymentInterface::STATE_COMPLETED,
        ], $paymentRequest->getResponseData());
        self::assertSame($method, $payment->getMethod());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'order_id' => 'O1']], PaymentDetails::of($payment)->warnings());
    }

    public function test_payment_that_already_has_a_method_with_the_code_that_started_the_order_id_is_not_changed(): void
    {
        [$handler, , $payment] = $this->handler(self::completingSynchronizer(), FakeAutopay::itn(['orderID' => 'O1', 'paymentStatus' => 'SUCCESS']), startedWith: 'AUTOPAY');
        $sameCode = HandlerFixtures::method();
        $payment->setMethod($sameCode);

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame($sameCode, $payment->getMethod());
        self::assertSame([], PaymentDetails::of($payment)->warnings());
    }

    public function test_switched_method_is_restored_when_the_notified_method_started_the_order_id(): void
    {
        [$handler, , $payment, $method] = $this->handler(self::completingSynchronizer(), FakeAutopay::itn(['orderID' => 'O1', 'paymentStatus' => 'SUCCESS']), startedWith: 'AUTOPAY');
        $other = new PaymentMethod();
        $other->setCode('BANK_TRANSFER');
        $payment->setMethod($other);

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame($method, $payment->getMethod());
        self::assertSame([['type' => PaymentDetails::WARNING_PAYMENT_METHOD_CHANGED, 'order_id' => 'O1']], PaymentDetails::of($payment)->warnings());
    }

    public function test_method_other_than_the_one_that_started_the_order_id_is_not_restored(): void
    {
        $logger = new MemoryLogger();
        [$handler, , $payment] = $this->handler(self::completingSynchronizer(), FakeAutopay::itn(['orderID' => 'O1', 'paymentStatus' => 'SUCCESS']), logger: $logger, startedWith: 'AUTOPAY_OTHER');
        $other = new PaymentMethod();
        $other->setCode('BANK_TRANSFER');
        $payment->setMethod($other);

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame($other, $payment->getMethod());
        self::assertSame([], PaymentDetails::of($payment)->warnings());
        self::assertSame(['warning'], array_column($logger->records, 'level'));
    }

    public function test_payment_is_locked_once(): void
    {
        $paymentLocker = self::createMock(PaymentLockerInterface::class);
        $paymentLocker->expects(self::once())->method('lock');
        [$handler] = $this->handler(self::completingSynchronizer(), FakeAutopay::itn(['orderID' => 'O1', 'paymentStatus' => 'SUCCESS']), paymentLocker: $paymentLocker);

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));
    }

    public function test_other_order_id_is_cancelled_with_a_message_id_derived_from_the_request_and_the_order_id(): void
    {
        $canceller = self::createMock(TransactionCancellerInterface::class);
        $canceller->expects(self::once())->method('cancel')
            ->with(self::anything(), 'O2', substr(hash('sha256', HandlerFixtures::HASH . '|O2'), 0, 32), self::anything())
            ->willReturn(TransactionCancellerInterface::RESULT_CANCELLED);
        [$handler, , $payment] = $this->handler(self::completingSynchronizer(), FakeAutopay::itn(['orderID' => 'O1', 'paymentStatus' => 'SUCCESS']), canceller: $canceller);
        $details = PaymentDetails::of($payment);
        $details->addOrder('O2', FakeAutopay::SERVICE_ID, 'R2', 1500, 'PLN');
        $details->save();

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));
    }

    public function test_failed_cancellation_does_not_stop_the_next_one_and_other_services_are_skipped(): void
    {
        $cancelled = [];
        $canceller = self::createStub(TransactionCancellerInterface::class);
        $canceller->method('cancel')->willReturnCallback(static function (PaymentInterface $payment, string $orderId) use (&$cancelled): string {
            $cancelled[] = $orderId;
            if ('O3' === $orderId) {
                throw new AutopayApiException('Autopay is down.', 503);
            }

            return TransactionCancellerInterface::RESULT_CANCELLED;
        });
        $logger = new MemoryLogger();
        [$handler, , $payment] = $this->handler(self::completingSynchronizer(), FakeAutopay::itn(['orderID' => 'O1', 'paymentStatus' => 'SUCCESS']), canceller: $canceller, logger: $logger);
        $details = PaymentDetails::of($payment);
        $details->addOrder('O2', '200002', 'R2', 1500, 'PLN');
        $details->addOrder('O3', FakeAutopay::SERVICE_ID, 'R3', 1500, 'PLN');
        $details->addOrder('O4', FakeAutopay::SERVICE_ID, 'R4', 1500, 'PLN');
        $details->save();

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame(['O4', 'O3'], $cancelled);
        self::assertSame(['warning'], array_column($logger->records, 'level'));
        self::assertSame('Autopay is down.', $logger->records[0]['context']['reason'] ?? null);
    }

    /**
     * @param list<string> $expectedLevels
     */
    #[TestWith([TransactionCancellerInterface::RESULT_CANCELLED, []])]
    #[TestWith([TransactionCancellerInterface::RESULT_NOTHING_PENDING, []])]
    #[TestWith([TransactionCancellerInterface::RESULT_PAID, ['warning']])]
    public function test_other_order_id_that_could_not_be_cancelled_is_logged_as_a_warning(string $cancelResult, array $expectedLevels): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $payment, string $orderId): string {
            $details = PaymentDetails::of($payment);
            $details->recordOrderStatus($orderId, 'SUCCESS');
            $details->save();
            $payment->setState(PaymentInterface::STATE_COMPLETED);

            return PaymentStateApplierInterface::RESULT_COMPLETED;
        });
        $canceller = self::createStub(TransactionCancellerInterface::class);
        $canceller->method('cancel')->willReturn($cancelResult);
        $logger = new MemoryLogger();
        [$handler, , $payment] = $this->handler($synchronizer, FakeAutopay::itn(['orderID' => 'O1', 'paymentStatus' => 'SUCCESS']), canceller: $canceller, logger: $logger);
        $details = PaymentDetails::of($payment);
        $details->addOrder('O2', FakeAutopay::SERVICE_ID, 'R2', 1500, 'PLN');
        $details->recordOrderStatus('O2', 'FAILURE');
        $details->save();

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame($expectedLevels, array_column($logger->records, 'level'));
    }

    #[TestWith(['SUCCESS', PaymentRequestInterface::STATE_COMPLETED])]
    #[TestWith(['FAILURE', PaymentRequestInterface::STATE_PROCESSING])]
    #[TestWith(['PENDING', PaymentRequestInterface::STATE_PROCESSING])]
    public function test_capture_request_of_the_notified_order_id_is_completed_once_it_is_paid(string $autopayStatus, string $expectedState): void
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $payment, string $orderId) use ($autopayStatus): string {
            $details = PaymentDetails::of($payment);
            $details->recordOrderStatus($orderId, $autopayStatus);
            $details->save();

            return PaymentStateApplierInterface::RESULT_UNCHANGED;
        });
        $paymentRequestRepository = self::createStub(PaymentRequestRepositoryInterface::class);
        [$handler, $paymentRequest, $payment, $method] = $this->handler($synchronizer, FakeAutopay::itn(['orderID' => 'O1', 'paymentStatus' => $autopayStatus]), $paymentRequestRepository);
        $details = PaymentDetails::of($payment);
        $details->addOrder('O2', FakeAutopay::SERVICE_ID, 'R2', 1500, 'PLN');
        $details->recordOrderStatus('O2', 'SUCCESS');
        $details->save();
        $capture = self::captureRequest($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, 'O1');
        $otherOrderCapture = self::captureRequest($payment, $method, PaymentRequestInterface::ACTION_CAPTURE, 'O2');
        $statusRequest = self::captureRequest($payment, $method, PaymentRequestInterface::ACTION_STATUS, 'O1');
        $requests = [$capture, $otherOrderCapture, $statusRequest, $paymentRequest];
        $paymentRequestRepository->method('findByPaymentIdAndStates')->willReturnCallback(
            static fn (mixed $paymentId, array $states): array => array_values(array_filter($requests, static fn (PaymentRequestInterface $request): bool => in_array($request->getState(), $states, true))),
        );

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame($expectedState, $capture->getState());
        self::assertSame(['redirect_url' => 'https://' . FakeAutopay::HOST . '/payment/continue/R-O1', 'order_id' => 'O1'], $capture->getResponseData());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $otherOrderCapture->getState());
        self::assertSame(PaymentRequestInterface::STATE_PROCESSING, $statusRequest->getState());
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $paymentRequest->getState());
    }

    public function test_refund_istn_without_order_id_reads_the_matching_requested_refund_from_the_api(): void
    {
        $refundSynchronizer = self::createStub(RefundSynchronizerInterface::class);
        $refundSynchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $payment): int {
            $details = PaymentDetails::of($payment);
            $details->updateRefundStatus('M1', 'DONE');
            $details->save();

            return 1;
        });
        [$handler, $paymentRequest, $payment] = $this->handler(self::createStub(PaymentSynchronizerInterface::class), self::refundIstn('PENDING'), refundSynchronizer: $refundSynchronizer);
        self::completeOrder($payment, 'PENDING');

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $paymentRequest->getState());
        self::assertSame(['type' => Notification::TYPE_REFUND, 'order_id' => 'O1', 'refund' => 'M1', 'refund_status' => 'DONE'], $paymentRequest->getResponseData());
        self::assertSame(
            ['M1' => ['remote_id' => 'R1', 'status' => 'DONE', 'amount' => 1500, 'currency' => 'PLN', 'remote_out_id' => 'RF_1']],
            PaymentDetails::of($payment)->refunds(),
        );
    }

    public function test_refund_istn_without_order_id_that_matches_no_requested_refund_is_recorded_as_external(): void
    {
        $refundSynchronizer = self::createMock(RefundSynchronizerInterface::class);
        $refundSynchronizer->expects(self::never())->method('synchronize');
        [$handler, $paymentRequest, $payment] = $this->handler(self::createStub(PaymentSynchronizerInterface::class), self::refundIstn('SUCCESS'), refundSynchronizer: $refundSynchronizer);
        self::completeOrder($payment);
        $payment->setState(PaymentInterface::STATE_COMPLETED);

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame(['type' => Notification::TYPE_REFUND, 'order_id' => 'O1', 'refund' => 'autopay-RF_1', 'refund_status' => 'DONE'], $paymentRequest->getResponseData());
        self::assertSame(PaymentInterface::STATE_REFUNDED, $payment->getState());
    }

    /**
     * @param array<string, string> $expectedStatuses
     */
    #[TestWith(['SUCCESS', '15.00', 'PLN', ['autopay-RF_1' => 'DONE']])]
    #[TestWith(['FAILURE', '0.01', 'PLN', ['autopay-RF_1' => 'CANCELED']])]
    #[TestWith(['SUCCESS', '15.01', 'PLN', []])]
    #[TestWith(['SUCCESS', '0.00', 'PLN', []])]
    #[TestWith(['SUCCESS', '15.00', 'EUR', []])]
    public function test_panel_refund_is_recorded_only_within_the_amount_and_currency_of_the_payment(string $status, string $amount, string $currency, array $expectedStatuses): void
    {
        [$handler, , $payment] = $this->handler(self::createStub(PaymentSynchronizerInterface::class), self::refundIstn($status, amount: $amount, currency: $currency));
        self::completeOrder($payment);

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame($expectedStatuses, array_map(static fn (array $refund): mixed => $refund['status'] ?? null, PaymentDetails::of($payment)->refunds()));
    }

    public function test_canceled_requested_refund_takes_the_status_of_its_refund_istn_without_order_id(): void
    {
        $refundSynchronizer = self::createMock(RefundSynchronizerInterface::class);
        $refundSynchronizer->expects(self::never())->method('synchronize');
        [$handler, , $payment] = $this->handler(self::createStub(PaymentSynchronizerInterface::class), self::refundIstn('SUCCESS'), refundSynchronizer: $refundSynchronizer);
        self::completeOrder($payment, 'CANCELED');
        $details = PaymentDetails::of($payment);
        $details->setRefundRemoteOutId('M1', 'RF_1');
        $details->save();

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame(['M1'], array_keys(PaymentDetails::of($payment)->refunds()));
        self::assertSame('DONE', PaymentDetails::of($payment)->refunds()['M1']['status']);
    }

    #[TestWith(['SUCCESS', 'CANCELED', 'DONE', 'RF_1'])]
    #[TestWith(['FAILURE', 'CANCELED', 'CANCELED', 'RF_1'])]
    #[TestWith(['FAILURE', 'PENDING', 'PENDING', null])]
    public function test_refund_istn_status_counts_only_when_the_api_reports_the_requested_refund_canceled(string $istnStatus, string $apiStatus, string $expectedStatus, ?string $expectedRemoteOutId): void
    {
        $refundSynchronizer = self::createStub(RefundSynchronizerInterface::class);
        $refundSynchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $payment) use ($apiStatus): int {
            $details = PaymentDetails::of($payment);
            $details->updateRefundStatus('M1', $apiStatus);
            $details->save();

            return 1;
        });
        [$handler, $paymentRequest, $payment] = $this->handler(self::createStub(PaymentSynchronizerInterface::class), self::refundIstn($istnStatus), refundSynchronizer: $refundSynchronizer);
        self::completeOrder($payment, 'PENDING');

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame(['type' => Notification::TYPE_REFUND, 'order_id' => 'O1', 'refund' => 'M1', 'refund_status' => $expectedStatus], $paymentRequest->getResponseData());
        self::assertSame(['M1'], array_keys(PaymentDetails::of($payment)->refunds()));
        self::assertSame($expectedRemoteOutId, PaymentDetails::of($payment)->refunds()['M1']['remote_out_id'] ?? null);
    }

    public function test_refund_istn_of_another_remote_id_is_rejected(): void
    {
        [$handler, $paymentRequest, $payment] = $this->handler(self::createStub(PaymentSynchronizerInterface::class), self::refundIstn('SUCCESS', 'R2'));
        self::completeOrder($payment);

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
        self::assertSame([], PaymentDetails::of($payment)->refunds());
    }

    #[TestWith([503])]
    #[TestWith([401])]
    public function test_refund_istn_rethrows_errors_worth_a_retry(int $httpStatus): void
    {
        $refundSynchronizer = self::createStub(RefundSynchronizerInterface::class);
        $refundSynchronizer->method('synchronize')->willThrowException(new AutopayApiException('failed', $httpStatus));
        [$handler, $paymentRequest, $payment] = $this->handler(self::createStub(PaymentSynchronizerInterface::class), self::refundIstn('SUCCESS'), refundSynchronizer: $refundSynchronizer);
        self::completeOrder($payment, 'PENDING');

        try {
            $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));
            self::fail('Expected an exception.');
        } catch (AutopayApiException) {
            self::assertSame(PaymentRequestInterface::STATE_NEW, $paymentRequest->getState());
        }
    }

    public function test_refund_istn_permanent_error_fails_the_request(): void
    {
        $refundSynchronizer = self::createStub(RefundSynchronizerInterface::class);
        $refundSynchronizer->method('synchronize')->willThrowException(new AutopayApiException('not found', 404));
        [$handler, $paymentRequest, $payment] = $this->handler(self::createStub(PaymentSynchronizerInterface::class), self::refundIstn('SUCCESS'), refundSynchronizer: $refundSynchronizer);
        self::completeOrder($payment, 'PENDING');

        $handler(new NotifyPaymentRequest(HandlerFixtures::HASH));

        self::assertSame(PaymentRequestInterface::STATE_FAILED, $paymentRequest->getState());
        self::assertSame(['error' => 'not found'], $paymentRequest->getResponseData());
        self::assertSame(['M1'], array_keys(PaymentDetails::of($payment)->refunds()));
    }

    private static function refundIstn(string $status, string $remoteId = 'R1', string $amount = '15.00', string $currency = 'PLN'): string
    {
        return FakeAutopay::itn(['remoteID' => $remoteId, 'remoteOutID' => 'RF_1', 'amount' => $amount, 'currency' => $currency, 'transferStatus' => $status]);
    }

    private static function completeOrder(Payment $payment, ?string $requestedRefundStatus = null): void
    {
        $details = PaymentDetails::of($payment);
        $details->recordOrderStatus('O1', 'SUCCESS');
        $details->setCompletedOrderId('O1');
        if (null !== $requestedRefundStatus) {
            $details->recordRefund('M1', 'R1', $requestedRefundStatus, 1500, 'PLN');
        }
        $details->save();
    }

    private static function completingSynchronizer(): PaymentSynchronizerInterface
    {
        $synchronizer = self::createStub(PaymentSynchronizerInterface::class);
        $synchronizer->method('synchronize')->willReturnCallback(static function (PaymentInterface $payment, string $orderId): string {
            $details = PaymentDetails::of($payment);
            $details->recordOrderStatus($orderId, 'SUCCESS');
            $details->save();
            $payment->setState(PaymentInterface::STATE_COMPLETED);

            return PaymentStateApplierInterface::RESULT_COMPLETED;
        });

        return $synchronizer;
    }

    private static function captureRequest(Payment $payment, PaymentMethod $method, string $action, string $orderId): PaymentRequestInterface
    {
        $request = new PaymentRequest($payment, $method);
        $request->setAction($action);
        $request->setState(PaymentRequestInterface::STATE_PROCESSING);
        $request->setResponseData(['redirect_url' => 'https://' . FakeAutopay::HOST . '/payment/continue/R-' . $orderId, 'order_id' => $orderId]);

        return $request;
    }

    /**
     * @param PaymentRequestRepositoryInterface<PaymentRequestInterface>|null $paymentRequestRepository
     *
     * @return array{NotifyPaymentRequestHandler, PaymentRequestInterface, Payment, PaymentMethod}
     */
    private function handler(
        PaymentSynchronizerInterface $synchronizer,
        string $body,
        ?PaymentRequestRepositoryInterface $paymentRequestRepository = null,
        ?TransactionCancellerInterface $canceller = null,
        LoggerInterface $logger = new NullLogger(),
        ?string $startedWith = null,
        ?PaymentLockerInterface $paymentLocker = null,
        ?RefundSynchronizerInterface $refundSynchronizer = null,
    ): array {
        $method = HandlerFixtures::method();
        $payment = HandlerFixtures::payment($method, PaymentInterface::STATE_NEW);
        $details = PaymentDetails::of($payment);
        $details->addOrder('O1', FakeAutopay::SERVICE_ID, 'R1', 1500, 'PLN', $startedWith);
        $details->save();
        $paymentRequest = HandlerFixtures::paymentRequest($payment, $method, PaymentRequestInterface::ACTION_NOTIFY);
        $paymentRequest->setPayload(['http_request' => ['content' => $body, 'headers' => []]]);

        $paymentRequestProvider = self::createStub(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($paymentRequest);

        $handler = new NotifyPaymentRequestHandler(
            $paymentRequestProvider,
            new CredentialsResolver(),
            new NotificationParser(new SignatureVerifier()),
            $synchronizer,
            $canceller ?? self::createStub(TransactionCancellerInterface::class),
            $refundSynchronizer ?? self::createStub(RefundSynchronizerInterface::class),
            $paymentLocker ?? self::createStub(PaymentLockerInterface::class),
            new PaymentStateMachine(),
            $logger,
            $paymentRequestRepository,
        );

        return [$handler, $paymentRequest, $payment, $method];
    }
}
