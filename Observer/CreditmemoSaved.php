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
use Magento\Sales\Model\Order\Creditmemo;
use SpringEdge\MagentoSms\Model\Config;
use SpringEdge\MagentoSms\Model\Queue;


/**
 * Queues the refund messages once a credit memo is refunded.
 */
class CreditmemoSaved implements ObserverInterface
{
    public function __construct(private readonly Queue $queue)
    {
    }

    public function execute(Observer $observer): void
    {
        $memo = $observer->getEvent()->getData('creditmemo');
        if (!$memo instanceof Creditmemo || !$memo->getId() || (int)$memo->getState() !== Creditmemo::STATE_REFUNDED) {
            return;
        }
        if ($memo->getOrigData('entity_id') !== null && (int)$memo->getOrigData('state') === Creditmemo::STATE_REFUNDED) {
            return;
        }
        $id = (int)$memo->getId();
        foreach ([Config::REFUNDED, Config::ADMIN_REFUND] as $event) {
            $this->queue->add($event, (int)$memo->getStoreId(), (string)$id, (int)$memo->getOrderId(), $id);
        }
    }
}
