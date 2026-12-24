<?php
/**
 * SpringEdge Messaging for Magento 2
 *
 * @license MIT
 */
declare(strict_types=1);

namespace SpringEdge\MagentoSms\Console\Command;

use SpringEdge\MagentoSms\Model\ClientFactory;
use SpringEdge\MagentoSms\Model\Config;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento springedge:sms:check
 */
class Check extends Command
{
    public function __construct(private readonly ClientFactory $clientFactory, private readonly Config $config)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('springedge:sms:check')
            ->setDescription('Check the SpringEdge API key, sender ID and WhatsApp settings. Sends nothing.')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store ID', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $storeId = (int)$input->getOption('store');
        try {
            $client = $this->clientFactory->create($storeId);
            $names = array_map(static fn ($sender) => (string)$sender->getName(), $client->sms()->listSenders());
            $output->writeln('<info>API key works.</info> Sender IDs: ' . (implode(', ', $names) ?: 'none'));
            $sender = $this->config->general('sender', $storeId);
            $ok = in_array(strtoupper($sender), array_map('strtoupper', $names), true);
            $output->writeln($ok
                ? "<info>Sender ID $sender is in the account.</info>"
                : '<error>The sender ID "' . $sender . '" is not in the account.</error>');
            if ($this->config->general('wa_phone_number_id', $storeId) !== '') {
                $wa = $client->whatsapp()->testConnection();
                $output->writeln($wa['ok']
                    ? '<info>WhatsApp number ' . $wa['displayPhoneNumber'] . ' is connected.</info>'
                    : '<error>The WhatsApp Phone Number ID was not found in the account.</error>');
                $ok = $ok && $wa['ok'];
            }
        } catch (\Exception $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        return $ok ? Command::SUCCESS : Command::FAILURE;
    }
}
