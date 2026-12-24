<?php
/**
 * SpringEdge Messaging for Magento 2
 *
 * @license MIT
 */
declare(strict_types=1);

namespace SpringEdge\MagentoSms\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Sales\Api\Data\CreditmemoInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Shipment;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Fills {{placeholders}} in SMS texts and WhatsApp template values.
 */
class Placeholders
{
    /** DLT allows up to 30 characters in each {#var#} position. */
    private const MAX_FREE_TEXT = 30;

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function forOrder(Order $order, ?Shipment $shipment = null, ?CreditmemoInterface $creditmemo = null): array
    {
        $address = $order->getBillingAddress() ?: $order->getShippingAddress();
        $name = trim($order->getCustomerFirstname() . ' ' . $order->getCustomerLastname());
        if ($name === '' && $address) {
            $name = trim($address->getFirstname() . ' ' . $address->getLastname());
        }
        $currency = (string)$order->getOrderCurrencyCode();
        $values = [
            'order_id' => (string)$order->getIncrementId(),
            'customer_name' => $this->clip($name !== '' ? $name : (string)__('Customer')),
            'total' => $this->money($currency, (float)$order->getGrandTotal()),
            'status' => (string)$order->getStatusLabel(),
            'store_name' => $this->storeName((int)$order->getStoreId()),
        ];
        if ($shipment) {
            $values['tracking'] = $values['carrier'] = 'N/A';
            foreach ($shipment->getAllTracks() as $track) {
                $values['tracking'] = (string)$track->getTrackNumber() ?: 'N/A';
                $values['carrier'] = $this->clip((string)$track->getTitle()) ?: 'N/A';
                break;
            }
        }
        if ($creditmemo) {
            $values['refund_amount'] = $this->money($currency, (float)$creditmemo->getGrandTotal());
        }
        return $values;
    }

    /**
     * @param array<string, mixed> $data sku, product_name, qty, low_stock_count
     * @return array<string, string>
     */
    public function forLowStock(array $data, int $storeId): array
    {
        return [
            'sku' => $this->clip((string)($data['sku'] ?? '')),
            'product_name' => $this->clip((string)($data['product_name'] ?? '')),
            'qty' => (string)($data['qty'] ?? ''),
            'low_stock_count' => (string)($data['low_stock_count'] ?? ''),
            'store_name' => $this->storeName($storeId),
        ];
    }

    /**
     * Unknown placeholders are an error: better no message than one with "{{typo}}" in it.
     *
     * @param array<string, string> $values
     * @throws NotSendableException
     */
    public function fill(string $text, array $values): string
    {
        $filled = preg_replace_callback(
            '/\{\{\s*([a-z_]+)\s*\}\}/i',
            function (array $m) use ($values): string {
                $key = strtolower($m[1]);
                if (!array_key_exists($key, $values)) {
                    throw new NotSendableException('The text uses {{' . $m[1] . '}}, which this message does not have');
                }
                return trim((string)preg_replace('/\s+/u', ' ', strip_tags($values[$key])));
            },
            $text
        );
        return trim((string)$filled);
    }

    private function storeName(int $storeId): string
    {
        $name = trim((string)$this->scopeConfig->getValue(
            'general/store_information/name',
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
        if ($name !== '') {
            return $name;
        }
        $store = $storeId ? $this->storeManager->getStore($storeId) : $this->storeManager->getDefaultStoreView();
        return $store ? (string)$store->getFrontendName() : '';
    }

    private function money(string $currency, float $amount): string
    {
        return $currency . ' ' . number_format($amount, 2, '.', '');
    }

    private function clip(string $value): string
    {
        return trim(mb_substr(trim($value), 0, self::MAX_FREE_TEXT));
    }
}
