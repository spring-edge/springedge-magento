<?php
/**
 * SpringEdge Messaging for Magento 2
 *
 * @license MIT
 */
declare(strict_types=1);

namespace SpringEdge\MagentoSms\Cron;

use SpringEdge\MagentoSms\Model\Queue;

class Cleanup
{
    private const KEEP_DAYS = 180;

    public function __construct(private readonly Queue $queue)
    {
    }

    public function execute(): void
    {
        $this->queue->deleteOld(self::KEEP_DAYS);
    }
}
