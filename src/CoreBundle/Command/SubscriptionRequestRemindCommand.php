<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Component\LegacyCliBootstrapper;
use Chamilo\CoreBundle\Entity\SessionSubscriptionRequest;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionSubscriptionRequestRepository;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestNotifier;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpKernel\KernelInterface;

#[AsCommand(
    name: 'chamilo:subscription-request:remind',
    description: 'Remind student bosses and administrators of the session subscription requests waiting for them.',
)]
final class SubscriptionRequestRemindCommand extends Command
{
    public function __construct(
        private readonly SubscriptionRequestSettings $settings,
        private readonly SessionSubscriptionRequestRepository $requestRepository,
        private readonly UserRepository $userRepository,
        private readonly SubscriptionRequestNotifier $notifier,
        private readonly KernelInterface $kernel,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('send', null, InputOption::VALUE_NONE, 'Send the reminders; without it, only list them.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        LegacyCliBootstrapper::bootstrap($this->kernel, $this->em);

        if (!$this->settings->isEnabled()) {
            $io->warning('Session subscription requests are disabled.');

            return Command::SUCCESS;
        }

        /** @var array<string, array{User, bool, SessionSubscriptionRequest[]}> $reminders */
        $reminders = [];
        $pending = $this->requestRepository->findBy(['status' => SessionSubscriptionRequest::PENDING], ['id' => 'ASC']);
        foreach ($pending as $request) {
            $asBoss = SessionSubscriptionRequest::PENDING_BOSS === $request->getStatus();
            $recipients = $asBoss
                ? $this->userRepository->getStudentBosses($request->getUser())
                : $this->notifier->administrators($request);

            foreach ($recipients as $recipient) {
                $key = $recipient->getId().'-'.$request->getAccessUrl()->getId().'-'.(int) $asBoss;
                $reminders[$key] ??= [$recipient, $asBoss, []];
                $reminders[$key][2][] = $request;
            }
        }

        $send = (bool) $input->getOption('send');
        foreach ($reminders as [$recipient, $asBoss, $requests]) {
            $io->writeln(\sprintf(
                '%s (%s): %d request(s)',
                $recipient->getUsername(),
                $asBoss ? 'student boss' : 'administrator',
                \count($requests),
            ));
            if ($send) {
                $this->notifier->remind($recipient, $requests, $asBoss);
            }
        }

        $io->success(\sprintf(
            '%d reminder(s) %s.',
            \count($reminders),
            $send ? 'sent' : 'to send (dry run, add --send to send them)',
        ));

        return Command::SUCCESS;
    }
}
