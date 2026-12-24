<?php
/**
 * SpringEdge Messaging for Magento 2
 *
 * @license MIT
 */
declare(strict_types=1);

namespace SpringEdge\MagentoSms\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use SpringEdge\MagentoSms\Model\Config;
use SpringEdge\MagentoSms\Model\Queue;


/**
 * Queues the messages that depend on the order itself. Only reacts to a change, never to an old order being re-saved.
 */
class OrderSaved implements ObserverInterface
{
    private const WAITING = [Order::STATE_NEW => false, Order::STATE_PENDING_PAYMENT => true, Order::STATE_PAYMENT_REVIEW => true];

    public function __construct(private readonly Queue $queue, private readonly Config $config)
    {
    }

    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getData('order');
        if (!$order instanceof Order || !$order->getId()) {
            return;
        }
        $state = (string)$order->getState();
        $status = (string)$order->getStatus();
        $isNew = $order->getOrigData('entity_id') === null;
        $oldState = $isNew ? null : (string)$order->getOrigData('state');
        $oldStatus = $isNew ? null : (string)$order->getOrigData('status');
        if ($state === $oldState && $status === $oldStatus) {
            return;
        }
        $id = (int)$order->getId();
        $storeId = (int)$order->getStoreId();

        $wasWaiting = $oldState === null || (self::WAITING[$oldState] ?? false);
        if ($wasWaiting && !(self::WAITING[$state] ?? false) && $state !== Order::STATE_CANCELED) {
            $this->queue->add(Config::NEW_ORDER, $storeId, (string)$id, $id);
            $this->queue->add(Config::ADMIN_NEW, $storeId, (string)$id, $id);
        }
        if ($state !== $oldState && $state === Order::STATE_PROCESSING) {
            $this->queue->add(Config::PROCESSING, $storeId, (string)$id, $id);
        }
        if ($state !== $oldState && $state === Order::STATE_CANCELED) {
            $this->queue->add(Config::CANCELLED, $storeId, (string)$id, $id);
        }
        if ($status !== $oldStatus && in_array($status, $this->config->deliveredStatuses($storeId), true)) {
            $this->queue->add(Config::DELIVERED, $storeId, (string)$id, $id);
        }
    }
}
