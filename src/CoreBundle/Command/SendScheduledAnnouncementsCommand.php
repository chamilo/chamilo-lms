<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ScheduledAnnouncementHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\Announcement\RelativeSessionAnnouncementService;
use Chamilo\CoreBundle\State\Announcement\ScheduledCourseAnnouncementProcessor;
use Database;
use Doctrine\ORM\EntityManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpKernel\KernelInterface;
use Throwable;

#[AsCommand(
    name: 'app:send-scheduled-announcements',
    description: 'Send scheduled announcements to all users.',
)]
class SendScheduledAnnouncementsCommand extends Command
{
    public function __construct(
        private readonly AccessUrlRepository $accessUrlRepository,
        private readonly ScheduledAnnouncementHelper $scheduledAnnouncementHelper,
        private readonly ScheduledCourseAnnouncementProcessor $scheduledCourseAnnouncementProcessor,
        private readonly EntityManager $em,
        private readonly KernelInterface $kernel,
        private readonly RelativeSessionAnnouncementService $relativeSessionAnnouncementService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('debug', null, InputOption::VALUE_NONE, 'If set, debug messages will be shown.')
            ->addOption('relative-session', null, InputOption::VALUE_REQUIRED, 'Process only enrollment-relative announcements for this session.')
            ->addOption('relative-portal', null, InputOption::VALUE_REQUIRED, 'Access URL for the relative-session run.')
            ->addOption('relative-dry-run', null, InputOption::VALUE_NONE, 'Count due recipients without sending; requires relative-session and relative-portal.')
            ->addOption(
                'also-internal-message',
                null,
                InputOption::VALUE_NONE,
                'If set, an internal message will also be created for each recipient.'
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        Database::setManager($this->em);

        $container = $this->kernel->getContainer();
        Container::setContainer($container);

        $io = new SymfonyStyle($input, $output);
        $debug = (bool) $input->getOption('debug');
        $alsoInternalMessage = (bool) $input->getOption('also-internal-message');

        $relativeSession = $input->getOption('relative-session');
        $relativePortal = $input->getOption('relative-portal');
        $relativeDryRun = (bool) $input->getOption('relative-dry-run');
        if (null !== $relativeSession || null !== $relativePortal || $relativeDryRun) {
            if (!ctype_digit((string) $relativeSession) || (int) $relativeSession < 1 || !ctype_digit((string) $relativePortal) || (int) $relativePortal < 1) {
                $io->error('Both relative-session and relative-portal must be positive integers.');

                return Command::INVALID;
            }
            $result = $this->relativeSessionAnnouncementService->dispatch((int) $relativePortal, (int) $relativeSession, $relativeDryRun);
            $io->writeln(\sprintf('Relative announcements: due=%d sent=%d failed=%d', $result['due'], $result['sent'], $result['failed']));

            return $result['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
        }

        $urlList = $this->accessUrlRepository->findAll();

        if (empty($urlList)) {
            $io->warning('No access URLs found.');

            return Command::SUCCESS;
        }

        foreach ($urlList as $url) {
            $urlId = $url->getId();
            $io->writeln('Portal: #'.$urlId.' - '.$url->getUrl());

            try {
                $messagesSent = $this->scheduledAnnouncementHelper->sendPendingMessages($urlId, $debug);
                $io->writeln('Session scheduled announcements sent: '.$messagesSent);
                $relative = $this->relativeSessionAnnouncementService->dispatch($urlId);
                $io->writeln(\sprintf('Relative announcements: due=%d sent=%d failed=%d', $relative['due'], $relative['sent'], $relative['failed']));
                if ($relative['failed'] > 0) {
                    $io->warning('Some relative announcement deliveries need review.');
                }
            } catch (Throwable $throwable) {
                $io->error(
                    'Error processing session scheduled announcements for portal #'.$urlId.': '.
                    $throwable->getMessage(),
                );

                return Command::FAILURE;
            }

            try {
                $courseMessagesSent = $this->scheduledCourseAnnouncementProcessor->sendPendingMessages(
                    $urlId,
                    $debug,
                    $io,
                    $alsoInternalMessage,
                );
                $io->writeln('Course scheduled announcements sent: '.$courseMessagesSent);
            } catch (Throwable $throwable) {
                $io->error(
                    'Error processing course scheduled announcements for portal #'.$urlId.': '.
                    $throwable->getMessage(),
                );

                return Command::FAILURE;
            }
        }

        $io->success('All scheduled announcements have been processed.');

        return Command::SUCCESS;
    }
}
