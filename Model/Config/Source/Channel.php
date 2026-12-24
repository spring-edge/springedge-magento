<?php
/**
 * SpringEdge Messaging for Magento 2
 *
 * @license MIT
 */
declare(strict_types=1);

namespace SpringEdge\MagentoSms\Model\Config\Source;

use Magento\Framework\Data\OptionSourceInterface;

class Channel implements OptionSourceInterface
{
    public const SMS = 'sms';
    public const WHATSAPP = 'whatsapp';
    public const WHATSAPP_SMS = 'whatsapp_sms';

    /**
     * @inheritdoc
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => self::SMS, 'label' => __('SMS')],
            ['value' => self::WHATSAPP, 'label' => __('WhatsApp')],
            ['value' => self::WHATSAPP_SMS, 'label' => __('WhatsApp, and SMS if WhatsApp could not be sent')],
        ];
    }
}
