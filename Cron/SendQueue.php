<?php
/**
 * SpringEdge Messaging for Magento 2
 *
 * @license MIT
 */
declare(strict_types=1);

namespace SpringEdge\MagentoSms\Cron;

use SpringEdge\MagentoSms\Model\Queue;
use SpringEdge\MagentoSms\Model\Sender;

class SendQueue
{
    private const BATCH = 100;
    private const MAX_SECONDS = 50;

    public function __construct(private readonly Queue $queue, private readonly Sender $sender)
    {
    }

    public function execute(): void
    {
        $start = time();
        $this->queue->closeInterrupted();
        foreach ($this->queue->due(self::BATCH) as $row) {
            $this->sender->process($row);
            if (time() - $start > self::MAX_SECONDS) {
                break;
            }
        }
    }
}
