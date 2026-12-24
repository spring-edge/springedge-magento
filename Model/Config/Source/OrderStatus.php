<?php
/**
 * SpringEdge Messaging for Magento 2
 *
 * @license MIT
 */
declare(strict_types=1);

namespace SpringEdge\MagentoSms\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;
use Magento\Sales\Model\ResourceModel\Order\Status\CollectionFactory;

class OrderStatus implements OptionSourceInterface
{
    public function __construct(private readonly CollectionFactory $collectionFactory)
    {
    }

    /**
     * @inheritdoc
     */
    public function toOptionArray(): array
    {
        return $this->collectionFactory->create()->toOptionArray();
    }
}
