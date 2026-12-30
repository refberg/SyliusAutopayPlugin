<?php

declare(strict_types=1);

namespace Refberg\SyliusAutopayPlugin\Payment;

use Refberg\SyliusAutopayPlugin\Api\Model\AutopayTransaction;
use Refberg\SyliusAutopayPlugin\Api\Model\RefundCreated;
use Refberg\SyliusAutopayPlugin\AutopayGateway;
use Sylius\Component\Payment\Model\PaymentInterface;
use function array_reverse;
use function is_array;
use function is_int;
use function is_string;

/**
 * Typed access to the Autopay data stored in Payment::$details[AutopayGateway::DETAILS_KEY].
 *
 * Shape:
 *   orders:             map OrderID => {service_id, method_code, remote_id, status, amount, currency}
 *   current_order_id:   OrderID started most recently for this payment
 *   completed_order_id: OrderID that completed this payment
 *   refunds:            map MessageID => {status, amount, currency, remote_id, remote_out_id?};
 *                       refunds made in the Autopay panel: "autopay-<remoteOutID>" => {..., external: true}
 *   warnings:           list of {type, order_id}
 *
 * Only scalars and arrays are stored, so the data stays JSON-serializable.
 */
final class PaymentDetails
{
    public const WARNING_DUPLICATE_PAYMENT = 'duplicate_payment';

    public const WARNING_LATE_PAYMENT = 'payment_completed_after_failure';

    public const WARNING_PAYMENT_METHOD_CHANGED = 'paid_with_previous_payment_method';

    /** The transaction belongs to another Autopay service, so the plugin could not cancel it. */
    public const WARNING_NOT_CANCELLED = 'transaction_not_cancelled_at_autopay';

    /** @var array<array-key, mixed> */
    private array $data;

    private function __construct(private readonly PaymentInterface $payment)
    {
        $data = $payment->getDetails()[AutopayGateway::DETAILS_KEY] ?? [];
        $this->data = is_array($data) ? $data : [];
    }

    public static function of(PaymentInterface $payment): self
    {
        return new self($payment);
    }

    public function save(): void
    {
        $details = $this->payment->getDetails();
        $details[AutopayGateway::DETAILS_KEY] = $this->data;
        $this->payment->setDetails($details);
    }

    public function addOrder(string $orderId, string $serviceId, string $remoteId, int $amount, string $currency, ?string $methodCode = null): void
    {
        $orders = $this->orders();
        $orders[$orderId] = [
            'service_id' => $serviceId,
            'method_code' => $methodCode,
            'remote_id' => $remoteId,
            'status' => AutopayTransaction::STATUS_PENDING,
            'amount' => $amount,
            'currency' => $currency,
        ];
        $this->data['orders'] = $orders;
        $this->data['current_order_id'] = $orderId;
    }

    public function hasOrder(string $orderId): bool
    {
        return isset($this->orders()[$orderId]);
    }

    /**
     * The OrderID was started for this payment by the given Autopay service.
     */
    public function hasOrderOfService(string $orderId, string $serviceId): bool
    {
        return $this->hasOrder($orderId) && ($this->orders()[$orderId]['service_id'] ?? null) === $serviceId;
    }

    /**
     * The OrderID that completed the payment was started by the given Autopay service and paid with the remoteID.
     */
    public function isPaidWithRemoteId(string $remoteId, string $serviceId): bool
    {
        $orderId = $this->getCompletedOrderId();

        return null !== $orderId && $this->hasOrderOfService($orderId, $serviceId) && $this->getRemoteId($orderId) === $remoteId;
    }

    /**
     * Code of the Sylius payment method that started the OrderID.
     */
    public function getMethodCode(string $orderId): ?string
    {
        $value = $this->orders()[$orderId]['method_code'] ?? null;

        return is_string($value) ? $value : null;
    }

    public function getRemoteId(string $orderId): ?string
    {
        $value = $this->orders()[$orderId]['remote_id'] ?? null;

        return is_string($value) ? $value : null;
    }

    public function getOrderStatus(string $orderId): ?string
    {
        $value = $this->orders()[$orderId]['status'] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * Records the latest known state. SUCCESS is never overwritten; FAILURE is, because the customer can still pay
     * the same OrderID with a new attempt. The remoteID is the attempt that decided the status; for SUCCESS
     * it is the one refunds are made for.
     */
    public function recordOrderStatus(string $orderId, string $status, ?string $remoteId = null): void
    {
        $orders = $this->orders();
        if (!isset($orders[$orderId])) {
            return;
        }

        if (AutopayTransaction::STATUS_SUCCESS === ($orders[$orderId]['status'] ?? null)) {
            return;
        }

        $orders[$orderId]['status'] = $status;
        if (null !== $remoteId) {
            $orders[$orderId]['remote_id'] = $remoteId;
        }
        $this->data['orders'] = $orders;
    }

    public function getCurrentOrderId(): ?string
    {
        $value = $this->data['current_order_id'] ?? null;

        return is_string($value) ? $value : null;
    }

    public function getCompletedOrderId(): ?string
    {
        $value = $this->data['completed_order_id'] ?? null;

        return is_string($value) ? $value : null;
    }

    public function setCompletedOrderId(string $orderId): void
    {
        $this->data['completed_order_id'] = $orderId;
    }

    /**
     * @return list<string> OrderIDs whose last known status is not final, newest first
     */
    public function getOpenOrderIds(): array
    {
        $open = [];
        foreach ($this->orders() as $orderId => $order) {
            $status = $order['status'] ?? null;
            if (!AutopayTransaction::isFinalStatus(is_string($status) ? $status : null)) {
                $open[] = (string) $orderId;
            }
        }

        return array_reverse($open);
    }

    /**
     * @return list<string> OrderIDs not known as paid, newest first (a failed OrderID can still be paid)
     */
    public function getUnpaidOrderIds(): array
    {
        $unpaid = [];
        foreach ($this->orders() as $orderId => $order) {
            if (AutopayTransaction::STATUS_SUCCESS !== ($order['status'] ?? null)) {
                $unpaid[] = (string) $orderId;
            }
        }

        return array_reverse($unpaid);
    }

    public function hasOpenOrders(): bool
    {
        return [] !== $this->getOpenOrderIds();
    }

    public function addWarning(string $type, string $orderId): void
    {
        $warnings = $this->warnings();
        foreach ($warnings as $warning) {
            if (($warning['type'] ?? null) === $type && ($warning['order_id'] ?? null) === $orderId) {
                return;
            }
        }

        $warnings[] = ['type' => $type, 'order_id' => $orderId];
        $this->data['warnings'] = $warnings;
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    public function warnings(): array
    {
        $warnings = $this->data['warnings'] ?? [];
        if (!is_array($warnings)) {
            return [];
        }

        $result = [];
        foreach ($warnings as $warning) {
            if (is_array($warning)) {
                $result[] = $warning;
            }
        }

        return $result;
    }

    public function recordRefund(string $messageId, string $remoteId, string $status, int $amount, string $currency): void
    {
        $refunds = $this->refunds();
        $refunds[$messageId] = [
            'remote_id' => $remoteId,
            'status' => $status,
            'amount' => $amount,
            'currency' => $currency,
        ];
        $this->data['refunds'] = $refunds;
    }

    /**
     * DONE is never overwritten and CANCELED only by DONE (Autopay can still make a canceled refund): a late PENDING
     * must not make a canceled refund count as active again.
     *
     * @return bool true when the stored status changed
     */
    public function updateRefundStatus(string $messageId, string $status): bool
    {
        $refunds = $this->refunds();
        $current = $refunds[$messageId]['status'] ?? null;
        if (!isset($refunds[$messageId]) || $current === $status || RefundCreated::STATUS_DONE === $current) {
            return false;
        }

        if (RefundCreated::STATUS_CANCELED === $current && RefundCreated::STATUS_DONE !== $status) {
            return false;
        }

        $refunds[$messageId]['status'] = $status;
        $this->data['refunds'] = $refunds;

        return true;
    }

    /**
     * @return list<string> MessageIDs of refunds requested by Sylius whose final status is not known yet
     */
    public function getPendingRefundIds(): array
    {
        $pending = [];
        foreach ($this->refunds() as $messageId => $refund) {
            $status = $refund['status'] ?? null;
            if (true !== ($refund['external'] ?? false) && !RefundCreated::isFinalStatus(is_string($status) ? $status : null)) {
                $pending[] = (string) $messageId;
            }
        }

        return $pending;
    }

    public function finalizedRefundAmount(): int
    {
        return $this->refundAmount(static fn (mixed $status): bool => RefundCreated::STATUS_DONE === $status);
    }

    /**
     * Refunds that are not canceled: done or still in progress.
     */
    public function activeRefundAmount(): int
    {
        return $this->refundAmount(static fn (mixed $status): bool => RefundCreated::STATUS_CANCELED !== $status);
    }

    public function hasRefund(string $key): bool
    {
        return isset($this->refunds()[$key]);
    }

    /**
     * @return array{remote_id: string, amount: int, currency: string, status: string}|null
     */
    public function getRefund(string $key): ?array
    {
        $refund = $this->refunds()[$key] ?? null;
        if (!is_array($refund) || !is_string($refund['remote_id'] ?? null) || !is_int($refund['amount'] ?? null) || !is_string($refund['currency'] ?? null) || !is_string($refund['status'] ?? null)) {
            return null;
        }

        return ['remote_id' => $refund['remote_id'], 'amount' => $refund['amount'], 'currency' => $refund['currency'], 'status' => $refund['status']];
    }

    /**
     * Finds the refund requested by Sylius that an ISTN without orderOutID is about: the one already linked to
     * the remoteOutID, or a not canceled one of the same amount and currency that is not linked to any yet.
     *
     * @return string|null MessageID; null when the refund was made in the Autopay panel
     */
    public function findRequestedRefund(string $remoteOutId, ?int $amount, ?string $currency): ?string
    {
        if ($this->hasRefund(self::externalRefundKey($remoteOutId))) {
            return null;
        }

        foreach ($this->refunds() as $messageId => $refund) {
            $linkedTo = $refund['remote_out_id'] ?? null;
            $isUnlinkedMatch = null === $linkedTo &&
                RefundCreated::STATUS_CANCELED !== ($refund['status'] ?? null) &&
                ($refund['amount'] ?? null) === $amount &&
                ($refund['currency'] ?? null) === $currency;
            if ($linkedTo === $remoteOutId || $isUnlinkedMatch) {
                return (string) $messageId;
            }
        }

        return null;
    }

    public function setRefundRemoteOutId(string $key, string $remoteOutId): void
    {
        $refunds = $this->refunds();
        if (isset($refunds[$key])) {
            $refunds[$key]['remote_out_id'] = $remoteOutId;
            $this->data['refunds'] = $refunds;
        }
    }

    /**
     * Records a refund made outside Sylius (in the Autopay panel), reported by an ISTN.
     *
     * @return string key of the refund
     */
    public function recordExternalRefund(string $remoteOutId, string $status, int $amount, string $currency): string
    {
        $key = self::externalRefundKey($remoteOutId);
        $refunds = $this->refunds();
        if (!isset($refunds[$key])) {
            $refunds[$key] = [
                'remote_out_id' => $remoteOutId,
                'status' => $status,
                'amount' => $amount,
                'currency' => $currency,
                'external' => true,
            ];
            $this->data['refunds'] = $refunds;
        }

        return $key;
    }

    /**
     * Only refunds requested by Sylius count; refunds made in the Autopay panel are covered by activeRefundAmount().
     */
    public function hasActiveRefund(): bool
    {
        foreach ($this->refunds() as $refund) {
            if (true !== ($refund['external'] ?? false) && ($refund['status'] ?? null) !== RefundCreated::STATUS_CANCELED) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<array-key, array<array-key, mixed>>
     */
    public function refunds(): array
    {
        $refunds = $this->data['refunds'] ?? [];

        return is_array($refunds) ? self::mapOfArrays($refunds) : [];
    }

    private static function externalRefundKey(string $remoteOutId): string
    {
        return 'autopay-' . $remoteOutId;
    }

    /**
     * @return array<array-key, array<array-key, mixed>>
     */
    private function orders(): array
    {
        $orders = $this->data['orders'] ?? [];

        return is_array($orders) ? self::mapOfArrays($orders) : [];
    }

    /**
     * @param array<array-key, mixed> $items
     *
     * @return array<array-key, array<array-key, mixed>>
     */
    private static function mapOfArrays(array $items): array
    {
        $result = [];
        foreach ($items as $key => $item) {
            if (is_array($item)) {
                $result[$key] = $item;
            }
        }

        return $result;
    }

    /**
     * @param callable(mixed): bool $statusFilter
     */
    private function refundAmount(callable $statusFilter): int
    {
        $total = 0;
        foreach ($this->refunds() as $refund) {
            $amount = $refund['amount'] ?? 0;
            if (is_int($amount) && $statusFilter($refund['status'] ?? null)) {
                $total += $amount;
            }
        }

        return $total;
    }
}
