<?php

declare(strict_types=1);

namespace Tests\Refberg\SyliusAutopayPlugin\Integration;

use DateTimeImmutable;
use Doctrine\ORM\OptimisticLockException;
use PHPUnit\Framework\Attributes\TestWith;
use Refberg\SyliusAutopayPlugin\Console\RefreshRefundsCommand;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentTransitions;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;
use Tests\Refberg\SyliusAutopayPlugin\Support\FakeAutopay;
use function array_key_first;
use function array_keys;
use function parse_str;

/**
 * ISTN: Autopay notifies about refunds (also those made in its panel) when ISTN is enabled for the service.
 * Assumptions A2, A3 and A6 (docs/autopay.md).
 */
final class RefundNotificationTest extends IntegrationTestCase
{
    public function test_istn_records_the_status_of_a_refund_requested_by_sylius(): void
    {
        $payment = $this->paidPayment();
        $orderId = $this->autopay->lastOrderId();
        $this->refundInAdmin($payment);
        $messageId = (string) array_key_first($this->autopay->refunds());

        $response = $this->notify($this->autopay->istnBody($orderId, 'ZWTR_1', $messageId, 1500, 'SUCCESS'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(self::confirmation('ZWTR_1'), $response->getContent());
        $refund = $this->details($payment)->refunds()[$messageId];
        self::assertSame('DONE', $refund['status']);
        self::assertSame('ZWTR_1', $refund['remote_out_id']);
        self::assertSame('refunded', $this->reloadPayment($payment)->getState());

        // The refresh command has nothing left to read.
        self::assertSame([], $this->details($payment)->getPendingRefundIds());
    }

    public function test_failed_refund_istn_marks_the_refund_canceled(): void
    {
        $payment = $this->paidPayment();
        $orderId = $this->autopay->lastOrderId();
        $this->refundInAdmin($payment);
        $messageId = (string) array_key_first($this->autopay->refunds());

        self::assertSame(Response::HTTP_OK, $this->notify($this->autopay->istnBody($orderId, 'ZWTR_1', $messageId, 1500, 'FAILURE'))->getStatusCode());

        self::assertSame('CANCELED', $this->details($payment)->refunds()[$messageId]['status']);
        self::assertFalse($this->details($payment)->hasActiveRefund());
    }

    public function test_full_refund_made_in_the_autopay_panel_marks_the_payment_refunded(): void
    {
        $payment = $this->paidPayment();
        $orderId = $this->autopay->lastOrderId();
        $remoteOutId = $this->autopay->panelRefund($orderId, 1500);
        $body = $this->autopay->istnBody($orderId, $remoteOutId, null, 1500, 'SUCCESS');

        self::assertSame(Response::HTTP_OK, $this->notify($body)->getStatusCode());
        self::assertSame(Response::HTTP_OK, $this->notify($body)->getStatusCode());

        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
        $details = $this->details($payment);
        self::assertSame(1500, $details->finalizedRefundAmount());
        self::assertTrue($details->refunds()['autopay-' . $remoteOutId]['external'] ?? false);
        // Sylius must not ask Autopay for a second refund.
        self::assertSame([], $this->autopay->requests('POST', '#transactionRefund$#'));
        $requests = $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND);
        self::assertCount(1, $requests);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $requests[0]->getState());
        self::assertTrue(self::at($requests[0]->getResponseData(), 'covered_by_autopay_panel_refunds'));
    }

    public function test_admin_refund_racing_a_panel_refund_istn_does_not_overwrite_the_payment(): void
    {
        $payment = $this->paidPayment();
        $stale = $this->reloadPayment($payment);
        // Only the narrow window: the ISTN is stored after the listener looked for an existing refund request.
        $this->storeInAnotherProcess($stale, PaymentInterface::STATE_REFUNDED, externalRefundRemoteOutId: 'ZWTR_1');

        try {
            $this->applyStaleTransition($stale, PaymentTransitions::TRANSITION_REFUND);
            self::fail('The stale refund transition was saved.');
        } catch (OptimisticLockException) {
        }

        self::assertSame(PaymentInterface::STATE_REFUNDED, $this->storedState($stale));
        self::assertSame([], $this->autopay->requests('POST', '#transactionRefund$#'));
        // The refund request a real ISTN completes is not recreated here: none may come from the stale transition.
        self::assertSame([], $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND));
    }

    public function test_partial_panel_refund_is_recorded_and_an_admin_refund_asks_for_the_rest(): void
    {
        $payment = $this->paidPayment();
        $orderId = $this->autopay->lastOrderId();
        $remoteOutId = $this->autopay->panelRefund($orderId, 500);
        self::assertSame(Response::HTTP_OK, $this->notify($this->autopay->istnBody($orderId, $remoteOutId, null, 500, 'SUCCESS'))->getStatusCode());
        self::assertSame('completed', $this->reloadPayment($payment)->getState());

        $this->refundInAdmin($payment);

        $calls = $this->autopay->requests('POST', '#transactionRefund$#');
        self::assertCount(1, $calls);
        parse_str($calls[0]['body'], $sent);
        self::assertSame('10.00', $sent['Amount'] ?? null);
        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $this->paymentRequests(PaymentRequestInterface::ACTION_REFUND)[0]->getState());
    }

    public function test_settlement_istn_is_confirmed_and_ignored(): void
    {
        $payment = $this->paidPayment();
        $orderId = $this->autopay->lastOrderId();

        $response = $this->notify($this->autopay->istnBody($orderId, 'ROZL_1', 'ROZL_1', 1500, 'SUCCESS', false));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(self::confirmation('ROZL_1'), $response->getContent());
        self::assertCount(1, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    public function test_istn_with_a_wrong_hash_is_rejected(): void
    {
        $payment = $this->paidPayment();
        $orderId = $this->autopay->lastOrderId();

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify($this->autopay->istnBody($orderId, 'ZWTR_1', null, 1500, 'SUCCESS', sharedKey: 'attacker-key'))->getStatusCode());

        self::assertSame([], $this->details($payment)->refunds());
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    public function test_refund_istn_that_does_not_match_the_paid_transaction_is_ignored(): void
    {
        $payment = $this->paidPayment();
        $orderId = $this->autopay->lastOrderId();

        self::assertSame(Response::HTTP_OK, $this->notify($this->autopay->istnBody($orderId, 'ZWTR_9', null, 1500, 'SUCCESS', currency: 'EUR'))->getStatusCode());

        self::assertSame([], $this->details($payment)->refunds());
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    public function test_observed_istn_reads_the_status_of_a_requested_refund_from_the_api(): void
    {
        $payment = $this->paidPayment();
        $remoteId = $this->remoteId();
        $this->refundInAdmin($payment);
        $messageId = (string) array_key_first($this->autopay->refunds());

        // The API still reports the refund in progress, so SUCCESS of the ISTN is not trusted.
        self::assertSame(Response::HTTP_OK, $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_1', 1500, 'SUCCESS'))->getStatusCode());
        self::assertSame('PENDING', $this->details($payment)->refunds()[$messageId]['status']);

        $this->autopay->setRefundStatus($messageId, 'DONE');
        $response = $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_1', 1500, 'SUCCESS'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(self::confirmation('RF_1'), $response->getContent());
        $refunds = $this->details($payment)->refunds();
        self::assertSame([$messageId], array_keys($refunds));
        self::assertSame('DONE', $refunds[$messageId]['status']);
        self::assertSame('RF_1', $refunds[$messageId]['remote_out_id']);
        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
    }

    public function test_observed_istn_sequence_of_a_requested_refund_ends_with_a_done_refund(): void
    {
        $payment = $this->paidPayment();
        $remoteId = $this->remoteId();
        $this->refundInAdmin($payment);
        $messageId = (string) array_key_first($this->autopay->refunds());

        $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_1', 1500, 'PENDING'));
        self::assertSame('PENDING', $this->details($payment)->refunds()[$messageId]['status']);
        $this->autopay->setRefundStatus($messageId, 'DONE');
        foreach (['SUCCESS', 'SUCCESS', 'PENDING'] as $status) {
            self::assertSame(Response::HTTP_OK, $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_1', 1500, $status))->getStatusCode());
        }

        $refunds = $this->details($payment)->refunds();
        self::assertSame([$messageId], array_keys($refunds));
        self::assertSame('DONE', $refunds[$messageId]['status']);
        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
    }

    public function test_repeated_observed_istn_of_a_failed_requested_refund_is_not_recorded_as_external(): void
    {
        $payment = $this->paidPayment();
        $remoteId = $this->remoteId();
        $this->refundInAdmin($payment);
        $messageId = (string) array_key_first($this->autopay->refunds());
        $this->autopay->setRefundStatus($messageId, 'CANCELED_NO_FUNDS_ON_BALANCE');

        $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_1', 1500, 'FAILURE'));
        $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_1', 1500, 'FAILURE'));

        $refunds = $this->details($payment)->refunds();
        self::assertSame([$messageId], array_keys($refunds));
        self::assertSame('CANCELED', $refunds[$messageId]['status']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_late_pending_istn_of_a_failed_panel_refund_does_not_block_an_admin_refund(bool $documentedFormat): void
    {
        $payment = $this->paidPayment();
        $orderId = $this->autopay->lastOrderId();
        foreach (['FAILURE', 'PENDING'] as $status) {
            $body = $documentedFormat
                ? $this->autopay->istnBody($orderId, 'RF_1', null, 1500, $status)
                : $this->autopay->observedRefundIstnBody($this->remoteId(), 'RF_1', 1500, $status);
            self::assertSame(Response::HTTP_OK, $this->notify($body)->getStatusCode());
        }
        self::assertSame('CANCELED', $this->details($payment)->refunds()['autopay-RF_1']['status']);

        $this->refundInAdmin($payment);

        $calls = $this->autopay->requests('POST', '#transactionRefund$#');
        self::assertCount(1, $calls);
        parse_str($calls[0]['body'], $sent);
        self::assertSame('15.00', $sent['Amount'] ?? null);
    }

    public function test_requested_refund_that_autopay_refuses_after_a_panel_refund_is_done_from_the_observed_istn(): void
    {
        $payment = $this->paidPayment();
        $remoteId = $this->remoteId();
        $this->autopay->failNextRequest(503);
        $this->refundInAdmin($payment);
        $messageId = (string) array_key_first($this->details($payment)->refunds());
        self::assertSame('REQUESTING', $this->details($payment)->refunds()[$messageId]['status']);
        $this->autopay->panelRefund($this->autopay->lastOrderId(), 1500);

        self::assertSame(Response::HTTP_OK, $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_1', 1500, 'SUCCESS'))->getStatusCode());

        self::assertSame([], $this->autopay->refunds());
        $refunds = $this->details($payment)->refunds();
        self::assertSame([$messageId], array_keys($refunds));
        self::assertSame('DONE', $refunds[$messageId]['status']);
        self::assertSame('RF_1', $refunds[$messageId]['remote_out_id']);
    }

    public function test_late_failure_istn_of_an_earlier_panel_refund_is_not_linked_to_the_requested_refund(): void
    {
        $payment = $this->paidPayment();
        $remoteId = $this->remoteId();
        $this->refundInAdmin($payment);
        $messageId = (string) array_key_first($this->autopay->refunds());

        $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_1', 1500, 'FAILURE'));
        $refund = $this->details($payment)->refunds()[$messageId];
        self::assertSame('PENDING', $refund['status']);
        self::assertArrayNotHasKey('remote_out_id', $refund);

        $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_2', 1500, 'PENDING'));
        $this->autopay->setRefundStatus($messageId, 'DONE');
        $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_2', 1500, 'SUCCESS'));

        $refunds = $this->details($payment)->refunds();
        self::assertSame([$messageId], array_keys($refunds));
        self::assertSame('DONE', $refunds[$messageId]['status']);
        self::assertSame('RF_2', $refunds[$messageId]['remote_out_id']);
    }

    public function test_requested_refund_canceled_by_the_refresh_command_and_made_after_all_counts_once(): void
    {
        $payment = $this->paidPayment();
        $remoteId = $this->remoteId();
        $this->refundInAdmin($payment);
        $messageId = (string) array_key_first($this->autopay->refunds());

        $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_1', 1500, 'FAILURE'));
        self::assertSame('PENDING', $this->details($payment)->refunds()[$messageId]['status']);
        $this->autopay->setRefundStatus($messageId, 'CANCELED_NO_FUNDS_ON_BALANCE');
        self::assertSame(Command::SUCCESS, $this->refreshRefunds()->getStatusCode());
        self::assertSame('CANCELED', $this->details($payment)->refunds()[$messageId]['status']);
        $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_1', 1500, 'SUCCESS'));

        $details = $this->details($payment);
        self::assertCount(2, $details->refunds());
        self::assertSame('CANCELED', $details->refunds()[$messageId]['status']);
        self::assertSame('DONE', $details->refunds()['autopay-RF_1']['status']);
        self::assertSame(1500, $details->finalizedRefundAmount());
        self::assertCount(1, $this->autopay->requests('POST', '#transactionRefund$#'));
    }

    public function test_observed_istns_of_partial_panel_refunds_mark_the_payment_refunded_once_they_cover_it(): void
    {
        $payment = $this->paidPayment();
        $remoteId = $this->remoteId();
        $this->autopay->panelRefund($this->autopay->lastOrderId(), 500);

        foreach (['PENDING', 'SUCCESS', 'SUCCESS', 'PENDING'] as $status) {
            $response = $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_1', 500, $status));
            self::assertSame(Response::HTTP_OK, $response->getStatusCode());
            self::assertSame(self::confirmation('RF_1'), $response->getContent());
        }

        self::assertEquals(
            ['autopay-RF_1' => ['remote_out_id' => 'RF_1', 'status' => 'DONE', 'amount' => 500, 'currency' => 'PLN', 'external' => true]],
            $this->details($payment)->refunds(),
        );
        self::assertSame('completed', $this->reloadPayment($payment)->getState());

        $this->autopay->panelRefund($this->autopay->lastOrderId(), 1000);
        $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_2', 1000, 'SUCCESS'));

        self::assertSame(1500, $this->details($payment)->finalizedRefundAmount());
        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
        self::assertSame([], $this->autopay->requests('POST', '#transactionRefund$#'));
    }

    public function test_observed_istn_of_a_full_panel_refund_marks_the_payment_refunded(): void
    {
        $payment = $this->paidPayment();
        $this->autopay->panelRefund($this->autopay->lastOrderId(), 1500);
        $body = $this->autopay->observedRefundIstnBody($this->remoteId(), 'RF_1', 1500, 'SUCCESS');

        self::assertSame(Response::HTTP_OK, $this->notify($body)->getStatusCode());
        self::assertSame(Response::HTTP_OK, $this->notify($body)->getStatusCode());

        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
        self::assertSame(['autopay-RF_1'], array_keys($this->details($payment)->refunds()));
        self::assertSame([], $this->autopay->requests('POST', '#transactionRefund$#'));
    }

    public function test_observed_istn_of_a_panel_refund_made_after_a_canceled_one_is_recorded_as_external(): void
    {
        $payment = $this->paidPayment();
        $this->autopay->failNextRequest(200, 'OUT_OF_BALANCE');
        $this->refundInAdmin($payment);
        self::assertFalse($this->details($payment)->hasActiveRefund());

        self::assertSame(Response::HTTP_OK, $this->notify($this->autopay->observedRefundIstnBody($this->remoteId(), 'RF_1', 1500, 'SUCCESS'))->getStatusCode());

        $details = $this->details($payment);
        self::assertCount(2, $details->refunds());
        self::assertSame('DONE', $details->refunds()['autopay-RF_1']['status']);
        self::assertSame(1500, $details->finalizedRefundAmount());
        self::assertSame('refunded', $this->reloadPayment($payment)->getState());
        self::assertCount(1, $this->autopay->requests('POST', '#transactionRefund$#'));
    }

    public function test_observed_istn_finds_a_payment_that_did_not_change_for_a_long_time(): void
    {
        $payment = $this->paidPayment();
        $metadata = $this->em()->getClassMetadata($payment::class);
        $this->em()->getConnection()->update(
            $metadata->getTableName(),
            [$metadata->getColumnName('updatedAt') => (new DateTimeImmutable('-300 days'))->format('Y-m-d H:i:s')],
            ['id' => $payment->getId()],
        );

        $this->notify($this->autopay->observedRefundIstnBody($this->remoteId(), 'RF_1', 500, 'SUCCESS'));

        self::assertSame(500, $this->details($payment)->finalizedRefundAmount());
    }

    public function test_observed_istn_finds_the_payment_among_other_paid_ones(): void
    {
        $first = $this->paidPayment();
        $firstRemoteId = $this->remoteId();
        $second = $this->createSecondPlacedOrder('000000002', 'second-token');
        $this->payInShop('second-token');
        $this->autopay->setStatus($this->autopay->lastOrderId(), 'SUCCESS');
        $this->notifyOrder($this->autopay->lastOrderId());

        $this->notify($this->autopay->observedRefundIstnBody($firstRemoteId, 'RF_1', 500, 'SUCCESS'));
        $this->notify($this->autopay->observedRefundIstnBody($this->remoteId(), 'RF_2', 700, 'SUCCESS'));

        self::assertSame(500, $this->details($first)->finalizedRefundAmount());
        self::assertSame(700, $this->details($second)->finalizedRefundAmount());
    }

    public function test_observed_istn_that_is_not_a_refund_of_a_sylius_payment_is_confirmed_and_ignored(): void
    {
        $payment = $this->paidPayment();
        $remoteId = $this->remoteId();
        $this->createAutopayMethod('AUTOPAY_OTHER', '200002', FakeAutopay::SHARED_KEY);
        $this->em()->flush();

        $payout = $this->notify($this->autopay->observedPayoutIstnBody('BP_1', 1500));
        self::assertSame(Response::HTTP_OK, $payout->getStatusCode());
        self::assertSame(self::confirmation('BP_1'), $payout->getContent());
        $settlement = $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'SE_1', 1500, 'SUCCESS'));
        self::assertSame(Response::HTTP_OK, $settlement->getStatusCode());
        self::assertSame(self::confirmation('SE_1'), $settlement->getContent());
        $unknown = $this->notify($this->autopay->observedRefundIstnBody('UNKNOWN1', 'RF_1', 1500, 'SUCCESS'));
        self::assertSame(Response::HTTP_OK, $unknown->getStatusCode());
        self::assertSame(self::confirmation('RF_1'), $unknown->getContent());
        self::assertSame(Response::HTTP_OK, $this->notify($this->autopay->observedRefundIstnBody($remoteId, 'RF_1', 1500, 'SUCCESS', serviceId: '200002'), 'AUTOPAY_OTHER')->getStatusCode());

        self::assertSame([], $this->details($payment)->refunds());
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
        self::assertCount(1, $this->paymentRequests(PaymentRequestInterface::ACTION_NOTIFY));
    }

    #[TestWith([1501, 'PLN'])]
    #[TestWith([1500, 'EUR'])]
    public function test_observed_refund_istn_that_does_not_match_the_paid_transaction_is_ignored(int $amount, string $currency): void
    {
        $payment = $this->paidPayment();

        self::assertSame(Response::HTTP_OK, $this->notify($this->autopay->observedRefundIstnBody($this->remoteId(), 'RF_1', $amount, 'SUCCESS', currency: $currency))->getStatusCode());

        self::assertSame([], $this->details($payment)->refunds());
        self::assertSame('completed', $this->reloadPayment($payment)->getState());
    }

    public function test_observed_istn_with_a_wrong_hash_is_rejected(): void
    {
        $payment = $this->paidPayment();

        self::assertSame(Response::HTTP_BAD_REQUEST, $this->notify($this->autopay->observedRefundIstnBody($this->remoteId(), 'RF_1', 1500, 'SUCCESS', 'attacker-key'))->getStatusCode());

        self::assertSame([], $this->details($payment)->refunds());
    }

    private function remoteId(): string
    {
        return $this->autopay->transaction($this->autopay->lastOrderId())['attempts'][0]['remoteID'];
    }

    private function paidPayment(): PaymentInterface
    {
        $payment = $this->createPlacedOrder();
        $this->payInShop();
        $orderId = $this->autopay->lastOrderId();
        $this->autopay->setStatus($orderId, 'SUCCESS');
        $this->notifyOrder($orderId);
        self::assertSame('completed', $this->reloadPayment($payment)->getState());

        return $payment;
    }

    private function refundInAdmin(PaymentInterface $payment): void
    {
        $payment = $this->reloadPayment($payment);
        self::service(StateMachineInterface::class, 'sylius_abstraction.state_machine')->apply($payment, PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_REFUND);
        $this->em()->flush();
    }

    private function refreshRefunds(): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $tester = new CommandTester((new Application($kernel))->find(RefreshRefundsCommand::NAME));
        $tester->execute([]);

        return $tester;
    }

    private static function confirmation(string $remoteOutId): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
            '<confirmationList><serviceID>' . FakeAutopay::SERVICE_ID . '</serviceID>' .
            '<transactionsConfirmations><transactionConfirmed><remoteOutID>' . $remoteOutId . '</remoteOutID>' .
            '<confirmation>CONFIRMED</confirmation></transactionConfirmed></transactionsConfirmations>' .
            '<hash>' . FakeAutopay::sign(FakeAutopay::SERVICE_ID, $remoteOutId, 'CONFIRMED') . '</hash></confirmationList>';
    }
}
