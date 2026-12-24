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
use Magento\Sales\Model\Order\Shipment;
use SpringEdge\MagentoSms\Model\Config;
use SpringEdge\MagentoSms\Model\Queue;


/**
 * Queues the "shipped" message when a shipment is created.
 */
class ShipmentSaved implements ObserverInterface
{
    public function __construct(private readonly Queue $queue)
    {
    }

    public function execute(Observer $observer): void
    {
        $shipment = $observer->getEvent()->getData('shipment');
        if (!$shipment instanceof Shipment || !$shipment->getId() || $shipment->getOrigData('entity_id') !== null) {
            return;
        }
        $id = (int)$shipment->getId();
        $this->queue->add(Config::SHIPPED, (int)$shipment->getStoreId(), (string)$id, (int)$shipment->getOrderId(), $id);
    }
}
