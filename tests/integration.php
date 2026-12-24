<?php
/**
 * End-to-end test inside a real Magento. Run from the Magento root: php integration.php
 * Orders are placed, paid, shipped, refunded and cancelled for real; the SpringEdge API is a mock, nothing is sent.
 */
declare(strict_types=1);

use Magento\Framework\App\Bootstrap;
use Magento\Sales\Model\Order;
use SpringEdge\MagentoSms\Cron\LowStock;
use SpringEdge\MagentoSms\Cron\SendQueue;

require getcwd() . '/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(\Magento\Framework\App\State::class)->setAreaCode('frontend');
$om->configure($om->get(\Magento\Framework\App\ObjectManager\ConfigLoader::class)->load('frontend'));

const MOCK = 'http://127.0.0.1:8787';
$passed = 0;
$failed = 0;
function check(string $name, bool $ok, $got = null): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo($ok ? 'ok   ' : 'FAIL ') . $name . ($ok ? '' : '  got: ' . json_encode($got)) . "\n";
}
function mock(string $path, ?array $body = null)
{
    $ctx = $body === null ? null : stream_context_create(['http' => [
        'method' => 'POST', 'header' => 'Content-Type: application/json', 'content' => json_encode($body)]]);
    return json_decode(file_get_contents(MOCK . '/__mock/' . $path, false, $ctx), true);
}
$db = $om->get(\Magento\Framework\App\ResourceConnection::class)->getConnection();
$rows = fn (string $where = '1') => $db->fetchAll("SELECT * FROM springedge_sms_message WHERE $where ORDER BY entity_id");
$events = fn (int $orderId) => array_column($rows("order_id = $orderId"), 'event');
$texts = fn () => array_column(mock('sms'), 'text');
$writer = $om->get(\Magento\Framework\App\Config\Storage\WriterInterface::class);
$set = function (string $path, string $value) use ($om, $writer) {
    $writer->save("springedge_sms/$path", $value);
    $om->get(\Magento\Framework\App\Config\ScopeConfigInterface::class)->clean();
};
// Real cron is a new process each time, so give every run its own order repositories (they cache what they load).
$run = fn () => $om->create(SendQueue::class, ['sender' => $om->create(\SpringEdge\MagentoSms\Model\Sender::class, [
    'orders' => $om->create(\Magento\Sales\Api\OrderRepositoryInterface::class),
    'shipments' => $om->create(\Magento\Sales\Api\ShipmentRepositoryInterface::class),
    'creditmemos' => $om->create(\Magento\Sales\Api\CreditmemoRepositoryInterface::class),
])])->execute();
$history = fn (int $id) => implode("\n", $db->fetchCol("SELECT comment FROM sales_order_status_history WHERE parent_id = $id"));

// ---- catalogue
$product = $om->create(\Magento\Catalog\Model\Product::class);
$product->setTypeId('simple')->setAttributeSetId(4)->setWebsiteIds([1])->setName('Blue Kurta')->setSku('KURTA-1')
    ->setPrice(499)->setVisibility(4)->setStatus(1)->setWeight(1)
    ->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1]);
$product = $om->get(\Magento\Catalog\Api\ProductRepositoryInterface::class)->save($product);

$stock = function (int $qty) use ($om) {
    $registry = $om->create(\Magento\CatalogInventory\Api\StockRegistryInterface::class);
    $item = $registry->getStockItemBySku('KURTA-1');
    $item->setQty($qty)->setIsInStock(true);
    $registry->updateStockItemBySku('KURTA-1', $item);
};
$stock(100);
foreach (['cataloginventory_stock', 'inventory', 'catalog_product_price'] as $indexer) {
    $om->create(\Magento\Indexer\Model\Indexer::class)->load($indexer)->reindexAll();
}

$place = function (string $phone = '98765 43210', string $country = 'IN') use ($om): Order {
    $store = $om->get(\Magento\Store\Model\StoreManagerInterface::class)->getStore('default');
    $quote = $om->create(\Magento\Quote\Model\Quote::class);
    $quote->setStore($store)->setCustomerIsGuest(true)->setCustomerEmail('asha@example.com')->setCheckoutMethod('guest');
    $quote->addProduct($om->create(\Magento\Catalog\Model\ProductRepository::class)->get('KURTA-1', false, 1, true), 2);
    $address = ['firstname' => 'Asha', 'lastname' => 'Rao', 'street' => ['1 MG Road'], 'city' => 'Bengaluru',
        'postcode' => $country === 'IN' ? '560001' : '10001', 'country_id' => $country, 'telephone' => $phone]
        + ($country === 'US' ? ['region_id' => 43, 'region' => 'New York'] : ['region' => 'Karnataka', 'region_id' => 0]);
    $quote->getBillingAddress()->addData($address);
    $quote->getShippingAddress()->addData($address)->setCollectShippingRates(true)->setShippingMethod('flatrate_flatrate');
    $quote->getPayment()->setQuote($quote)->setMethod('checkmo');
    $quote->collectTotals();
    $om->get(\Magento\Quote\Api\CartRepositoryInterface::class)->save($quote);
    $order = $om->create(\Magento\Quote\Model\QuoteManagement::class)->submit($quote);
    return $om->create(Order::class)->load($order->getId());
};
$reload = fn (Order $o) => $om->create(Order::class)->load($o->getId());
$invoice = function (Order $o) use ($om, $reload): Order {
    $invoice = $om->get(\Magento\Sales\Model\Service\InvoiceService::class)->prepareInvoice($o);
    $invoice->register();
    $o->setIsInProcess(true);
    $om->create(\Magento\Framework\DB\Transaction::class)->addObject($invoice)->addObject($o)->save();
    return $reload($o);
};

// ---- encrypted key
$stored = $db->fetchOne("SELECT value FROM core_config_data WHERE path = 'springedge_sms/general/api_key'");
check('API key is stored encrypted', $stored !== 'test-key' && str_contains((string)$stored, ':'), $stored);
check('API key is readable by the module', $om->get(\SpringEdge\MagentoSms\Model\Config::class)->general('api_key') === 'test-key');

// ---- everything off
$order = $place();
check('nothing is queued while events are off', $rows() === [], $rows());

foreach (['new', 'processing', 'shipped', 'delivered', 'cancelled', 'refunded', 'admin_new', 'admin_refund', 'admin_low_stock'] as $e) {
    $set("$e/enabled", '1');
}
$tpl = 'A note has just been added to your order No. ';
$set('new/message', $tpl . '{{order_id}} {{total}}');
$set('processing/message', $tpl . '{{order_id}} {{status}}');
$set('shipped/message', $tpl . '{{order_id}} {{tracking}}');
$set('delivered/message', $tpl . '{{order_id}} {{customer_name}}');
$set('delivered/statuses', 'complete,closed');
$set('cancelled/message', $tpl . '{{order_id}} cancelled');
$set('refunded/message', $tpl . '{{order_id}} {{refund_amount}}');
$set('admin_new/message', $tpl . '{{order_id}} {{customer_name}}');
$set('admin_refund/message', $tpl . '{{order_id}} {{refund_amount}}');
$set('admin_low_stock/message', $tpl . '{{sku}} {{qty}}');
$set('general/admin_mobiles', '9811111111, 9822222222');

$reload($order)->addCommentToStatusHistory('edited')->getOrder()->save();
check('re-saving an old order queues nothing', $rows() === [], $rows());

// ---- order life cycle
mock('reset', []);
$order = $place();
$id = (int)$order->getId();
$no = $order->getIncrementId();
check('new order: customer + 2 admins queued', $events($id) === ['new', 'admin_new', 'admin_new'], $events($id));
check('nothing is sent during checkout', mock('stats')['smsSends'] === 0);
$run();
check('new order texts', $texts() === [$tpl . "$no INR 1008.00", $tpl . "$no Asha Rao", $tpl . "$no Asha Rao"], $texts());
check('recipients', array_column(mock('sms'), 'to') === ['919876543210', '919811111111', '919822222222'], mock('sms'));
$run();
check('a second run sends nothing again', mock('stats')['smsSends'] === 3);
$row = $rows("order_id = $id")[0];
check('row is sent, with message ID and masked number',
    $row['status'] === 'sent' && $row['message_id'] !== '' && $row['recipient'] === '********3210', $row);
check('order comment added', str_contains($history($id), 'SMS "new" sent to ********3210'), $history($id));

$order = $invoice($reload($order));
check('processing queued once', array_count_values($events($id))['processing'] === 1, $events($id));
mock('reset', []);
$run();
check('processing text', $texts() === [$tpl . "$no Processing"], $texts());

$shipment = $om->get(\Magento\Sales\Model\Order\ShipmentFactory::class)->create(
    $order, array_map(fn ($i) => $i->getQtyOrdered(), $order->getItemsCollection()->getItems()),
    [['number' => 'BD12345', 'carrier_code' => 'custom', 'title' => 'Blue Dart']]
);
$shipment->register();
$order->setIsInProcess(true);
$om->create(\Magento\Framework\DB\Transaction::class)->addObject($shipment)->addObject($order)->save();
$order = $reload($order);
check('order is complete', $order->getState() === 'complete', $order->getState());
$om->create(\Magento\Sales\Model\Order\Shipment::class)->load($shipment->getId())->setPackages([])->save();
mock('reset', []);
$run();
$sorted = $texts();
sort($sorted);
check('shipped with tracking, and delivered through the chosen status',
    $sorted === [$tpl . "$no Asha Rao", $tpl . "$no BD12345"], $sorted);

mock('reset', []);
$memo = $om->get(\Magento\Sales\Model\Order\CreditmemoFactory::class)->createByOrder($order);
$om->get(\Magento\Sales\Api\CreditmemoManagementInterface::class)->refund($memo, true);
$run();
check('refund: customer + 2 admins, delivered not repeated',
    $texts() === array_fill(0, 3, $tpl . "$no INR 1008.00"), $texts());

// ---- cancel
mock('reset', []);
$order = $place();
$run();
mock('reset', []);
$om->get(\Magento\Sales\Api\OrderManagementInterface::class)->cancel((int)$order->getId());
$run();
check('cancelled', $texts() === [$tpl . $order->getIncrementId() . ' cancelled'], $texts());

// ---- numbers
$set('admin_new/enabled', '0');
mock('reset', []);
$order = $place('2125550123', 'US');
$run();
$row = $rows('order_id = ' . $order->getId())[0];
check('US number without country code is never sent to an Indian number',
    $row['status'] === 'failed' && mock('stats')['smsSends'] === 0, $row);

// ---- errors
$one = function () use ($place, $rows): array {
    $order = $place();
    return $rows('order_id = ' . $order->getId() . " AND event = 'new'")[0];
};
$again = fn (array $row) => $rows('entity_id = ' . $row['entity_id'])[0];
$due = fn () => $db->update('springedge_sms_message', ['available_at' => '2020-01-01 00:00:00'], "status = 'pending'");

mock('reset', []);
$row = $one();
mock('sms-credits', ['credits' => 0]);
$run();
$r = $again($row);
check('account problem: waits and tries again', $r['status'] === 'pending' && $r['available_at'] > gmdate('Y-m-d H:i:s'), $r);
mock('sms-credits', ['credits' => 50]);
$due();
$run();
check('sent on the next try', $again($row)['status'] === 'sent' && mock('stats')['smsSends'] === 1, $again($row));

mock('reset', []);
$set('new/message', 'Not a DLT template {{order_id}}');
$row = $one();
$run();
check('refused text: failed, not retried', $again($row)['status'] === 'failed', $again($row));
$set('new/message', $tpl . '{{order_id}} {{typo}}');
$row = $one();
$run();
check('unknown placeholder is not sent', $again($row)['status'] === 'failed' && mock('stats')['smsSends'] === 0, $again($row));
$set('new/message', $tpl . '{{order_id}} {{total}}');

$row = $one();
$db->update('springedge_sms_message', ['status' => 'sending', 'updated_at' => '2020-01-01 00:00:00'], 'entity_id = ' . $row['entity_id']);
$run();
check('interrupted send is never repeated', $again($row)['status'] === 'unknown' && mock('stats')['smsSends'] === 0, $again($row));

$row = $one();
$db->update('springedge_sms_message', ['created_at' => gmdate('Y-m-d H:i:s', time() - 90000)], 'entity_id = ' . $row['entity_id']);
$run();
check('message older than a day is not sent', $again($row)['status'] === 'failed' && mock('stats')['smsSends'] === 0, $again($row));

// ---- WhatsApp
$set('new/wa_template', 'order_update|en');
$set('new/wa_values', "{{customer_name}}\n{{order_id}}");
$set('new/channel', 'whatsapp');
mock('reset', []);
$row = $one();
$run();
$r = $again($row);
check('WhatsApp template sent', $r['status'] === 'sent' && $r['channel'] === 'whatsapp' && str_starts_with($r['message_id'], 'wamid.'), $r);
$params = mock('stats')['last']['template']['components'][0]['parameters'] ?? null;
check('WhatsApp values', array_column($params ?? [], 'text')[0] === 'Asha Rao' && count($params) === 2, $params);
check('no SMS on the WhatsApp channel', mock('stats')['smsSends'] === 0);

$set('new/channel', 'whatsapp_sms');
$set('new/wa_values', '{{customer_name}}');
mock('reset', []);
$row = $one();
$run();
$r = $again($row);
check('WhatsApp not possible: SMS goes out', $r['status'] === 'sent' && $r['channel'] === 'sms' && mock('stats')['sends'] === 0, $r);

$set('new/wa_values', "{{customer_name}}\n{{order_id}}");
mock('reset', []);
$row = $one();
mock('fail-next', ['status' => 500, 'body' => ['error' => ['message' => 'boom']]]);
$run();
$r = $again($row);
check('WhatsApp unclear answer: no SMS and no repeat', $r['status'] === 'unknown' && mock('stats')['smsSends'] === 0, $r);

mock('reset', []);
$set('new/channel', 'whatsapp');
$row = $one();
mock('fail-next', ['status' => 429, 'body' => ['error' => ['message' => 'slow down']]]);
$run();
check('WhatsApp rate limit: waits', $again($row)['status'] === 'pending', $again($row));
$due();
$run();
check('WhatsApp sent after the wait, once', $again($row)['status'] === 'sent' && mock('stats')['sends'] === 1, $again($row));

// ---- low stock
$set('new/enabled', '0');
$set('admin_low_stock/threshold', '5');
mock('reset', []);
$low = fn () => $om->create(LowStock::class)->execute();
$low();
check('enough stock: no alert', $rows("event = 'admin_low_stock'") === []);
$stock(3);
$low();
sleep(1);
$low();
$run();
check('low stock alert, once per product', $texts() === array_fill(0, 2, $tpl . 'KURTA-1 3'), $texts());
$stock(50);
$low();
$stock(2);
sleep(1);
$low();
check('alert again after a restock', count($rows("event = 'admin_low_stock'")) === 4, count($rows("event = 'admin_low_stock'")));

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
