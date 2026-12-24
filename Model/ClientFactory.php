<?php
/**
 * SpringEdge Messaging for Magento 2
 *
 * @license MIT
 */
declare(strict_types=1);

namespace SpringEdge\MagentoSms\Model;

use SpringEdge\SpringEdge;

/**
 * Creates the SpringEdge API client for a store.
 */
class ClientFactory
{
    /**
     * The two addresses are only for tests; leave them empty to use SpringEdge.
     */
    public function __construct(
        private readonly Config $config,
        private readonly string $smsBaseUrl = '',
        private readonly string $whatsappBaseUrl = ''
    ) {
    }

    /**
     * @throws NotSendableException
     */
    public function create(int $storeId): SpringEdge
    {
        $apiKey = $this->config->general('api_key', $storeId);
        if ($apiKey === '') {
            throw new NotSendableException('The SpringEdge API key is not set');
        }
        return new SpringEdge([
            'apiKey' => $apiKey,
            'sender' => $this->config->general('sender', $storeId) ?: null,
            'phoneNumberId' => $this->config->general('wa_phone_number_id', $storeId) ?: null,
            'wabaId' => $this->config->general('wa_waba_id', $storeId) ?: null,
            'smsBaseUrl' => $this->smsBaseUrl ?: null,
            'whatsappBaseUrl' => $this->whatsappBaseUrl ?: null,
            'timeoutMs' => 20000,
            'maxRetries' => 0,
            'userAgent' => 'springedge-magento/1.0.0',
        ]);
    }
}
