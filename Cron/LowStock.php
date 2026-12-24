<?php
/**
 * SpringEdge Messaging for Magento 2
 *
 * @license MIT
 */
declare(strict_types=1);

namespace SpringEdge\MagentoSms\Cron;

use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use SpringEdge\MagentoSms\Model\Config;
use SpringEdge\MagentoSms\Model\Queue;

/**
 * Alerts the admin about products that ran low since the last check. A product is reported again only after a restock.
 */
class LowStock
{
    private const TYPES = ['simple', 'virtual', 'downloadable'];

    public function __construct(
        private readonly Config $config,
        private readonly Queue $queue,
        private readonly CollectionFactory $products,
        private readonly ResourceConnection $resource,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function execute(): void
    {
        if (!$this->config->isEventEnabled(Config::ADMIN_LOW_STOCK)) {
            return;
        }
        $low = $this->lowProducts((float)$this->config->event(Config::ADMIN_LOW_STOCK, 'threshold'));
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('springedge_sms_low_stock');
        $known = array_map('intval', $connection->fetchCol($connection->select()->from($table, 'product_id')));

        $restocked = array_diff($known, array_keys($low));
        if ($restocked) {
            $connection->delete($table, ['product_id IN (?)' => $restocked]);
        }
        $new = array_diff_key($low, array_flip($known));
        if (!$new) {
            return;
        }
        $first = reset($new);
        $this->queue->add(Config::ADMIN_LOW_STOCK, 0, gmdate('YmdHis'), null, null, [
            'sku' => $first['sku'],
            'product_name' => $first['name'],
            'qty' => $first['qty'],
            'low_stock_count' => count($new),
        ]);
        $connection->insertMultiple($table, array_map(static fn (int $id): array => ['product_id' => $id], array_keys($new)));
    }

    /**
     * Enabled products with managed stock at or below the threshold, lowest first.
     *
     * @return array<int, array{sku: string, name: string, qty: string}>
     */
    private function lowProducts(float $threshold): array
    {
        $collection = $this->products->create();
        $collection->addAttributeToSelect('name')
            ->addAttributeToFilter('status', Status::STATUS_ENABLED)
            ->addAttributeToFilter('type_id', ['in' => self::TYPES]);
        $managed = 'stock.use_config_manage_stock = 0 AND stock.manage_stock = 1';
        if ($this->scopeConfig->isSetFlag('cataloginventory/item_options/manage_stock')) {
            $managed = "stock.use_config_manage_stock = 1 OR ($managed)";
        }
        $collection->getSelect()
            ->join(
                ['stock' => $this->resource->getTableName('cataloginventory_stock_item')],
                'stock.product_id = e.entity_id',
                ['low_qty' => 'stock.qty']
            )
            ->where($managed)
            ->where('stock.qty <= ?', $threshold)
            ->order('stock.qty ASC');

        $low = [];
        foreach ($collection as $product) {
            $low[(int)$product->getId()] = [
                'sku' => (string)$product->getSku(),
                'name' => (string)$product->getName(),
                'qty' => (string)(float)$product->getData('low_qty'),
            ];
        }
        return $low;
    }
}
