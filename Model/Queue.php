<?php
/**
 * SpringEdge Messaging for Magento 2
 *
 * @license MIT
 */
declare(strict_types=1);

namespace SpringEdge\MagentoSms\Model;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

/**
 * Message queue table. Each message has a unique key, so it is queued once and claimed once.
 */
class Queue
{
    public const PENDING = 'pending';
    public const SENDING = 'sending';
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const UNKNOWN = 'unknown';

    private const TABLE = 'springedge_sms_message';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Queue a message if its event is on. Never throws, so it can not break an order.
     *
     * @param array<string, mixed> $payload
     */
    public function add(
        string $event,
        int $storeId,
        string $key,
        ?int $orderId = null,
        ?int $sourceId = null,
        array $payload = []
    ): void {
        try {
            if (!$this->config->isEventEnabled($event, $storeId)) {
                return;
            }
            $recipients = [null];
            if (in_array($event, Config::ADMIN_EVENTS, true)) {
                $recipients = $this->config->adminMobiles($storeId);
                if (!$recipients) {
                    $this->logger->warning("SpringEdge SMS: no admin mobile number is set, \"$event\" was not sent");
                }
            }
            $now = $this->now();
            foreach ($recipients as $to) {
                $row = [
                    'dedupe_key' => "$event-$key" . ($to === null ? '' : '-' . hash('crc32b', $to)),
                    'event' => $event,
                    'order_id' => $orderId,
                    'source_id' => $sourceId,
                    'store_id' => $storeId,
                    'payload' => json_encode($to === null ? $payload : ['to' => $to] + $payload),
                    'status' => self::PENDING,
                    'available_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $this->connection()->insertOnDuplicate($this->table(), $row, ['dedupe_key']);
            }
        } catch (\Throwable $e) {
            $this->logger->error('SpringEdge SMS: could not queue "' . $event . '": ' . $e->getMessage());
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function due(int $limit): array
    {
        $select = $this->connection()->select()
            ->from($this->table())
            ->where('status = ?', self::PENDING)
            ->where('available_at <= ?', $this->now())
            ->order('entity_id ASC')
            ->limit($limit);
        return $this->connection()->fetchAll($select);
    }

    /**
     * Take a message for sending. Only one process can win.
     */
    public function claim(int $id): bool
    {
        return $this->connection()->update(
            $this->table(),
            [
                'status' => self::SENDING,
                'attempts' => new \Magento\Framework\DB\Sql\Expression('attempts + 1'),
                'updated_at' => $this->now(),
            ],
            ['entity_id = ?' => $id, 'status = ?' => self::PENDING]
        ) === 1;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function finish(int $id, string $status, array $data = []): void
    {
        if (isset($data['error'])) {
            $data['error'] = mb_substr((string)$data['error'], 0, 255);
        }
        $this->connection()->update(
            $this->table(),
            ['status' => $status, 'updated_at' => $this->now()] + $data,
            ['entity_id = ?' => $id]
        );
    }

    public function retryLater(int $id, int $minutes, string $error): void
    {
        $this->finish($id, self::PENDING, ['available_at' => $this->now($minutes * 60), 'error' => $error]);
    }

    /**
     * A process died while sending: the message may have gone out, so it is never sent again.
     */
    public function closeInterrupted(): void
    {
        $this->connection()->update(
            $this->table(),
            ['status' => self::UNKNOWN, 'error' => 'Interrupted while sending', 'updated_at' => $this->now()],
            ['status = ?' => self::SENDING, 'updated_at < ?' => $this->now(-1800)]
        );
    }

    public function deleteOld(int $days): void
    {
        $this->connection()->delete($this->table(), ['created_at < ?' => $this->now(-$days * 86400)]);
    }

    private function now(int $offset = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() + $offset);
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }

    private function connection(): \Magento\Framework\DB\Adapter\AdapterInterface
    {
        return $this->resource->getConnection();
    }
}
