# SpringEdge Messaging for Magento 2

Free SMS and WhatsApp order updates for Magento 2 through [SpringEdge](https://www.springedge.com/), with DLT templates for India.

- **Customer messages:** new order, processing, shipped, delivered, cancelled, refunded
- **Admin alerts:** new order, refund, low stock
- **WhatsApp:** choose SMS, WhatsApp, or WhatsApp with SMS as a backup, for each message
- **Safe sending:** messages go out in the background, never during checkout, and a message that may already have been sent is never repeated

Needs Magento Open Source or Adobe Commerce 2.4.7, 2.4.8 or 2.4.9 with PHP 8.2 or later, and Magento cron running.

## Install

```bash
composer require springedge/magento2-sms
php bin/magento module:enable SpringEdge_SMS
php bin/magento setup:upgrade
```

In production mode, also run `php bin/magento setup:di:compile` and `php bin/magento cache:flush`.

## Set up

1. Go to **Stores > Configuration > SpringEdge > SpringEdge SMS**.
2. Under **General**, turn the module on and enter your **API Key** and **Sender ID** from the [SpringEdge panel](https://web.springedge.com/).
3. For admin alerts, enter the **Admin Mobile Numbers**.
4. Open each message you want, turn it on, and set its text. The text must match your approved DLT template, with a placeholder where the template has `{#var#}`.
5. Check the settings (sends nothing): `php bin/magento springedge:sms:check`

Send one real SMS, which uses SMS credits:

```bash
php bin/magento springedge:sms:send-test 9876543210 "Text that matches your DLT template"
```

## Placeholders

| Placeholder | Messages |
|---|---|
| `{{order_id}}`, `{{customer_name}}`, `{{total}}`, `{{status}}` | All order messages |
| `{{tracking}}`, `{{carrier}}` | Order Shipped |
| `{{refund_amount}}` | Order Refunded, Admin Alert: Refund |
| `{{sku}}`, `{{product_name}}`, `{{qty}}`, `{{low_stock_count}}` | Admin Alert: Low Stock |
| `{{store_name}}` | All |

Names are cut to 30 characters, the DLT limit for one variable.

## Good to know

- **Delivered:** Magento has no "delivered" step. Choose the order status you use for it in the Order Delivered settings.
- **New order with online payment:** the message waits until the payment is no longer pending.
- **Phone numbers:** a number without a country code is read as Indian. If the address is in another country and the number has no country code, nothing is sent.
- **SMS** goes to Indian mobile numbers. WhatsApp also works for other countries when the number has its country code.
- **Low stock** uses the stock of the default source and is checked every 30 minutes.
- **What was sent:** each order shows it in its comments. The table `springedge_sms_message` has the full log for 180 days, with masked numbers.

## WhatsApp

Enter the **WhatsApp Phone Number ID** and **WhatsApp Business Account ID** under General. For a message, choose a WhatsApp channel, enter the approved template as `name|language` (for example `order_update|en`), and put one value per line: header first, then the body variables in order, then buttons.

Templates with an image, video or document header are not supported.

## Tests

The tests install real Magento 2.4.7, 2.4.8 and 2.4.9, then place, pay, ship, refund and cancel orders against a mock SpringEdge API. See `.github/workflows/ci.yml`.

## Support

[contact@springedge.com](mailto:contact@springedge.com). MIT licence.
