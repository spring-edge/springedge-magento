<?php
/**
 * SpringEdge Messaging for Magento 2
 *
 * @license MIT
 */
declare(strict_types=1);

namespace SpringEdge\MagentoSms\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Api\ShipmentRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;
use SpringEdge\MagentoSms\Model\Config\Source\Channel;
use SpringEdge\Phone;
use SpringEdge\SpringEdge;
use SpringEdge\SpringEdgeException;
use SpringEdge\WhatsApp\Idempotency;
use SpringEdge\WhatsApp\Templates;

/**
 * Sends one queued message.
 *
 * Something that may already have reached the customer is never sent again. Only a clear "not sent, try later"
 * is retried.
 */
class Sender
{
    private const MAX_ATTEMPTS = 5;
    private const MAX_AGE = 86400;

    public function __construct(
        private readonly Queue $queue,
        private readonly Config $config,
        private readonly ClientFactory $clientFactory,
        private readonly Placeholders $placeholders,
        private readonly OrderRepositoryInterface $orders,
        private readonly ShipmentRepositoryInterface $shipments,
        private readonly CreditmemoRepositoryInterface $creditmemos,
        private readonly OrderStatusHistoryRepositoryInterface $histories,
        private readonly CacheInterface $cache,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param array<string, mixed> $row A row of the queue table
     */
    public function process(array $row): void
    {
        $id = (int)$row['entity_id'];
        if (!$this->queue->claim($id)) {
            return;
        }
        $event = (string)$row['event'];
        $storeId = (int)$row['store_id'];
        $order = null;
        $masked = null;
        $sending = false;
        try {
            if (strtotime($row['created_at'] . ' UTC') < time() - self::MAX_AGE) {
                throw new NotSendableException('Older than 24 hours, not sent. Is Magento cron running?');
            }
            if (!$this->config->isEventEnabled($event, $storeId)) {
                throw new NotSendableException('This message was turned off before it was sent');
            }
            $payload = json_decode((string)$row['payload'], true) ?: [];
            if ($row['order_id']) {
                $order = $this->orders->get((int)$row['order_id']);
            }
            $values = $this->values($event, $row, $order, $payload);
            $to = isset($payload['to']) ? Phone::normalize((string)$payload['to']) : $this->customerPhone($order);
            $masked = $this->mask($to);
            $client = $this->clientFactory->create($storeId);

            $sending = true;
            [$channel, $messageId] = $this->send($client, $event, $storeId, $id, $to, $values);
        } catch (NoSuchEntityException $e) {
            $this->queue->finish($id, Queue::FAILED, ['error' => 'The order no longer exists']);
            return;
        } catch (NotSendableException | SpringEdgeException $e) {
            $this->failed($row, $order, $masked, $e);
            return;
        } catch (\Throwable $e) {
            // Unexpected: after a send began it may have gone out, before that it certainly did not.
            $this->queue->finish($id, $sending ? Queue::UNKNOWN : Queue::FAILED, ['error' => $e->getMessage()]);
            $this->logger->error('SpringEdge SMS: ' . $e->getMessage(), ['exception' => $e]);
            return;
        }

        $this->queue->finish($id, Queue::SENT, [
            'channel' => $channel,
            'recipient' => $masked,
            'message_id' => $messageId,
            'error' => null,
        ]);
        $name = $channel === Channel::WHATSAPP ? 'WhatsApp' : 'SMS';
        $this->comment($order, sprintf('SpringEdge: %s "%s" sent to %s', $name, $event, $masked));
    }

    /**
     * @param array<string, string> $values
     * @return array{0: string, 1: string} Channel and message ID
     */
    private function send(SpringEdge $client, string $event, int $storeId, int $id, string $to, array $values): array
    {
        $channel = $this->config->channel($event, $storeId);
        if ($channel !== Channel::SMS) {
            try {
                return [Channel::WHATSAPP, $this->sendWhatsApp($client, $event, $storeId, $id, $to, $values)];
            } catch (NotSendableException | SpringEdgeException $e) {
                $mayHaveBeenSent = $e instanceof SpringEdgeException && !$e->canFallBackToSms();
                if ($channel === Channel::WHATSAPP || $mayHaveBeenSent) {
                    throw $e;
                }
                $this->logger->info('SpringEdge SMS: WhatsApp was not sent (' . $e->getMessage() . '), sending an SMS');
            }
        }

        $text = $this->placeholders->fill($this->config->event($event, 'message', $storeId), $values);
        $result = $client->sms()->send($to, $text);
        return [Channel::SMS, (string)($result->getMessageIds()[0] ?? $result->getGroupId())];
    }

    /**
     * @param array<string, string> $values
     */
    private function sendWhatsApp(
        SpringEdge $client,
        string $event,
        int $storeId,
        int $id,
        string $to,
        array $values
    ): string {
        $template = $this->template($client, $event, $storeId);
        $lines = array_map(
            fn (string $line): string => $this->placeholders->fill($line, $values),
            $this->config->whatsappValues($event, $storeId)
        );

        // Lines are used in this order: header text, body variables, buttons.
        $needs = Templates::requirements($template);
        $input = [];
        $expected = 0;
        if ($needs['header'] && $needs['header']['variables']) {
            $input['header'] = ['text' => $lines[$expected++] ?? ''];
        }
        foreach ($needs['body']['variables'] as $variable) {
            $value = $lines[$expected++] ?? '';
            if ($needs['body']['named']) {
                $input['body'][$variable] = $value;
            } else {
                $input['body'][] = $value;
            }
        }
        foreach ($needs['buttons'] as $button) {
            if ($button['needsValue']) {
                $input['buttons'][$button['index']] = $lines[$expected++] ?? '';
            }
        }
        if (count($lines) !== $expected) {
            throw new NotSendableException(sprintf(
                'The WhatsApp template "%s" needs %d value(s), but %d are set',
                $needs['name'],
                $expected,
                count($lines)
            ));
        }

        $result = $client->whatsapp()->sendTemplateWithValues($to, $template, $input, [
            'idempotencyKey' => Idempotency::key('magento', $this->storeManager->getStore($storeId)->getBaseUrl(), $id),
        ]);
        return $result['messageId'];
    }

    /**
     * The approved template, remembered for an hour.
     *
     * @return array<string, mixed>
     */
    private function template(SpringEdge $client, string $event, int $storeId): array
    {
        [$name, $language] = array_map('trim', explode('|', $this->config->event($event, 'wa_template', $storeId) . '|'));
        if ($name === '') {
            throw new NotSendableException('No WhatsApp template is set');
        }
        $account = $this->config->general('wa_waba_id', $storeId);
        $cacheKey = 'springedge_sms_tpl_' . hash('sha256', "$account|$name|$language");
        $cached = $this->cache->load($cacheKey);
        if ($cached) {
            return json_decode($cached, true);
        }
        try {
            $templates = $client->whatsapp()->listTemplates(['name' => $name]);
        } catch (SpringEdgeException $e) {
            if ($e->getKind() !== SpringEdgeException::KIND_UNKNOWN) {
                throw $e;
            }
            // Only a lookup failed, so nothing was sent and it is safe to try again.
            throw new SpringEdgeException($e->getMessage(), SpringEdgeException::KIND_RETRY);
        }
        foreach ($templates as $template) {
            if (($template['name'] ?? '') === $name
                && ($language === '' || strcasecmp((string)($template['language'] ?? ''), $language) === 0)
            ) {
                if (strtoupper((string)($template['status'] ?? '')) !== 'APPROVED') {
                    throw new NotSendableException("The WhatsApp template \"$name\" is not approved");
                }
                $this->cache->save((string)json_encode($template), $cacheKey, [], 3600);
                return $template;
            }
        }
        throw new NotSendableException("There is no WhatsApp template \"$name\" ($language) in the account");
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private function values(string $event, array $row, ?Order $order, array $payload): array
    {
        if (!$order) {
            return $this->placeholders->forLowStock($payload, (int)$row['store_id']);
        }
        $sourceId = (int)$row['source_id'];
        return $this->placeholders->forOrder(
            $order,
            $event === Config::SHIPPED ? $this->shipments->get($sourceId) : null,
            in_array($event, [Config::REFUNDED, Config::ADMIN_REFUND], true) ? $this->creditmemos->get($sourceId) : null
        );
    }

    private function customerPhone(?Order $order): string
    {
        foreach ($order ? [$order->getBillingAddress(), $order->getShippingAddress()] : [] as $address) {
            $phone = $address ? trim((string)$address->getTelephone()) : '';
            if ($phone === '') {
                continue;
            }
            // A bare 10-digit number is read as Indian, so it must not come from another country's address.
            if ($address->getCountryId() !== 'IN' && !preg_match('/^(\+|00)/', $phone)) {
                throw new NotSendableException('The phone number is not Indian and has no country code');
            }
            return Phone::normalize($phone);
        }
        throw new NotSendableException('The order has no phone number');
    }

    /**
     * @param array<string, mixed> $row
     */
    private function failed(array $row, ?Order $order, ?string $masked, \Exception $e): void
    {
        $id = (int)$row['entity_id'];
        $error = $e->getMessage();
        if ($e instanceof SpringEdgeException) {
            if ($e->getKind() === SpringEdgeException::KIND_UNKNOWN) {
                $this->queue->finish($id, Queue::UNKNOWN, ['error' => $error, 'recipient' => $masked]);
                $this->logger->warning("SpringEdge SMS: message $id may or may not have been sent: $error");
                $this->comment($order, sprintf(
                    'SpringEdge: "%s" to %s may or may not have been sent, so it is not sent again: %s',
                    $row['event'],
                    $masked,
                    $error
                ));
                return;
            }
            $canRecover = $e->getKind() === SpringEdgeException::KIND_RETRY
                || $e->getSmsReason() === SpringEdgeException::SMS_REASON_ACCOUNT;
            $attempt = (int)$row['attempts'] + 1;
            if ($canRecover && $attempt < self::MAX_ATTEMPTS) {
                $this->queue->retryLater($id, 5 * 2 ** ($attempt - 1), $error);
                return;
            }
        }
        $this->queue->finish($id, Queue::FAILED, ['error' => $error, 'recipient' => $masked]);
        $this->logger->warning("SpringEdge SMS: message $id was not sent: $error");
        $this->comment($order, sprintf('SpringEdge: "%s" was not sent: %s', $row['event'], $error));
    }

    /**
     * Private order comment. Saved on its own, so the order itself is not saved again.
     */
    private function comment(?Order $order, string $text): void
    {
        if (!$order) {
            return;
        }
        try {
            $history = $order->addCommentToStatusHistory($text);
            $history->setIsCustomerNotified(false);
            $this->histories->save($history);
        } catch (\Throwable $e) {
            $this->logger->warning('SpringEdge SMS: could not add the order comment: ' . $e->getMessage());
        }
    }

    private function mask(string $phone): string
    {
        return str_repeat('*', max(0, strlen($phone) - 4)) . substr($phone, -4);
    }
}
