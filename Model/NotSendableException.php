<?php
/**
 * SpringEdge Messaging for Magento 2
 *
 * @license MIT
 */
declare(strict_types=1);

namespace SpringEdge\MagentoSms\Model;

/**
 * The message can never be sent as it is (missing number, unknown placeholder). Nothing was sent.
 */
class NotSendableException extends \RuntimeException
{
}
