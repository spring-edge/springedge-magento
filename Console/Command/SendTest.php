<?php
/**
 * SpringEdge Messaging for Magento 2
 *
 * @license MIT
 */
declare(strict_types=1);

namespace SpringEdge\MagentoSms\Console\Command;

use SpringEdge\MagentoSms\Model\ClientFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento springedge:sms:send-test 9876543210 "Text that matches a DLT template"
 */
class SendTest extends Command
{
    public function __construct(private readonly ClientFactory $clientFactory)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('springedge:sms:send-test')
            ->setDescription('Send one real SMS. It uses SMS credits.')
            ->addArgument('mobile', InputArgument::REQUIRED, 'Indian mobile number')
            ->addArgument('message', InputArgument::REQUIRED, 'Text that matches an approved DLT template')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store ID', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $result = $this->clientFactory->create((int)$input->getOption('store'))->sms()
                ->send((string)$input->getArgument('mobile'), (string)$input->getArgument('message'));
        } catch (\Exception $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
        $output->writeln('<info>Accepted by SpringEdge.</info> Message ID: ' . implode(', ', $result->getMessageIds()));
        return Command::SUCCESS;
    }
}
