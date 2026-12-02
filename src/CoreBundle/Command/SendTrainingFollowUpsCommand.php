<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Service\Announcement\TrainingFollowUpService;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use const FILTER_VALIDATE_INT;

#[AsCommand(name: 'app:send-training-follow-ups', description: 'Preview or send recurring reminders for incomplete training in a selected portal.')]
final class SendTrainingFollowUpsCommand extends Command
{
    public function __construct(
        private readonly TrainingFollowUpService $service
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('portal', null, InputOption::VALUE_REQUIRED, 'Required access URL identifier.')
            ->addOption('session', null, InputOption::VALUE_REQUIRED, 'Restrict the run to one session identifier.')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum due enrollments to process (1-1000).', '100')
            ->addOption('send', null, InputOption::VALUE_NONE, 'Send mail if the selected portal explicitly enables follow-ups.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview without sending or creating delivery claims (default).')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $portal = filter_var($input->getOption('portal'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $rawSession = $input->getOption('session');
        $session = null === $rawSession ? null : filter_var($rawSession, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        $send = (bool) $input->getOption('send');
        if (false === $portal || false === $session || false === $limit || ($send && $input->getOption('dry-run'))) {
            $output->writeln('<error>Provide a positive --portal, an optional positive --session, and a valid --limit. Do not combine --send and --dry-run.</error>');

            return Command::INVALID;
        }

        try {
            $result = $this->service->dispatch($portal, $session, $limit, $send);
        } catch (InvalidArgumentException $exception) {
            $output->writeln('<error>'.$exception->getMessage().'</error>');

            return Command::INVALID;
        } catch (Throwable) {
            $output->writeln('<error>Training follow-up processing failed. Review application logs and unresolved delivery claims before rerunning.</error>');

            return Command::FAILURE;
        }
        $output->writeln(\sprintf('Training follow-ups: mode=%s portal=%d enabled=%s checked=%d due=%d sent=%d failed=%d skipped=%d', $send ? 'send' : 'preview', $portal, $result['enabled'] ? 'yes' : 'no', $result['checked'], $result['due'], $result['sent'], $result['failed'], $result['skipped']));
        if ($send && !$result['enabled']) {
            $output->writeln('Sending is disabled for this portal. No mail was sent.');
        }

        return $result['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
