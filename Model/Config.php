<?php
/**
 * SpringEdge Messaging for Magento 2
 *
 * @license MIT
 */
declare(strict_types=1);

namespace SpringEdge\MagentoSms\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use SpringEdge\MagentoSms\Model\Config\Source\Channel;

/**
 * Reads the settings under Stores > Configuration > SpringEdge > SpringEdge SMS.
 */
class Config
{
    public const NEW_ORDER = 'new';
    public const PROCESSING = 'processing';
    public const SHIPPED = 'shipped';
    public const DELIVERED = 'delivered';
    public const CANCELLED = 'cancelled';
    public const REFUNDED = 'refunded';
    public const ADMIN_NEW = 'admin_new';
    public const ADMIN_REFUND = 'admin_refund';
    public const ADMIN_LOW_STOCK = 'admin_low_stock';

    public const ADMIN_EVENTS = [self::ADMIN_NEW, self::ADMIN_REFUND, self::ADMIN_LOW_STOCK];

    public function __construct(private readonly ScopeConfigInterface $scopeConfig)
    {
    }

    public function isEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag('springedge_sms/general/enabled', ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function isEventEnabled(string $event, ?int $storeId = null): bool
    {
        return $this->isEnabled($storeId)
            && $this->scopeConfig->isSetFlag("springedge_sms/$event/enabled", ScopeInterface::SCOPE_STORE, $storeId);
    }

    public function general(string $field, ?int $storeId = null): string
    {
        return $this->value("springedge_sms/general/$field", $storeId);
    }

    public function event(string $event, string $field, ?int $storeId = null): string
    {
        return $this->value("springedge_sms/$event/$field", $storeId);
    }

    public function channel(string $event, ?int $storeId = null): string
    {
        $channel = $this->event($event, 'channel', $storeId);
        return in_array($channel, [Channel::WHATSAPP, Channel::WHATSAPP_SMS], true) ? $channel : Channel::SMS;
    }

    /**
     * Order statuses the store uses for "delivered".
     *
     * @return string[]
     */
    public function deliveredStatuses(?int $storeId = null): array
    {
        return $this->split('/,/', $this->event(self::DELIVERED, 'statuses', $storeId));
    }

    /**
     * Admin mobile numbers, as typed.
     *
     * @return string[]
     */
    public function adminMobiles(?int $storeId = null): array
    {
        return array_values(array_unique($this->split('/[,;\r\n]+/', $this->general('admin_mobiles', $storeId))));
    }

    /**
     * WhatsApp template values, one per line.
     *
     * @return string[]
     */
    public function whatsappValues(string $event, ?int $storeId = null): array
    {
        return $this->split('/\r\n|\r|\n/', $this->event($event, 'wa_values', $storeId));
    }

    private function value(string $path, ?int $storeId): string
    {
        return trim((string)$this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId));
    }

    /**
     * @return string[]
     */
    private function split(string $pattern, string $value): array
    {
        return array_values(array_filter(array_map('trim', preg_split($pattern, $value) ?: []), 'strlen'));
    }
}
