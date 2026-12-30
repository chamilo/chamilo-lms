<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Service\Session\SessionWriter;
use Database;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManager;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\KernelInterface;
use Throwable;

#[AsCommand(
    name: 'chamilo:delete-sessions-outside-access-url',
    description: 'Delete every session that is not attached to a given access URL.'
)]
final class DeleteSessionsOutsideAccessUrlCommand extends Command
{
    use DryRunByDefaultTrait;
    use KeepAccessUrlOptionTrait;

    private const int SAMPLE_SIZE = 20;
    private const int CLEAR_EVERY = 100;

    private const string WHERE = 'NOT EXISTS (SELECT 1 FROM access_url_rel_session ars'
        .' WHERE ars.session_id = s.id AND ars.access_url_id = :urlId)';

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManager $em,
        private readonly KernelInterface $kernel,
        private readonly SessionWriter $sessionWriter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(
            'Deletes the sessions that are not attached to the access URL given with --url, sessions attached to no '
            .'URL included. Each session goes through SessionWriter::delete(), the same path as deleting a session in '
            .'the session list: its subscriptions, its tracking and the content created inside the session go with it, '
            .'while the courses, their base content and the user accounts are kept. A session that a sequence '
            .'(prerequisites) depends on is reported and skipped. This cannot be undone.'
        );
        $this->addKeepUrlOption();
        $this->addApplyOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $apply = $this->isApply($input);
            if ($apply) {
                $this->requireExpectedCountOption($input);
            }

            $params = ['urlId' => $this->resolveKeepUrlId($input, $this->connection)];

            $count = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM session s WHERE '.self::WHERE, $params);

            $io->writeln($apply ? '<info>Apply mode.</info>' : '<comment>Dry-run: nothing will be changed.</comment>');
            $io->writeln(\sprintf('Kept access URL: #%d.', $params['urlId']));
            $io->writeln(\sprintf('Sessions to delete: %d', $count));

            $sample = $this->connection->fetchAllAssociative(
                'SELECT s.id, s.title, s.access_start_date, s.access_end_date FROM session s WHERE '.self::WHERE
                .' ORDER BY s.id LIMIT '.self::SAMPLE_SIZE,
                $params
            );
            if ([] !== $sample) {
                $io->table(['id', 'title', 'access_start_date', 'access_end_date'], $sample);
            }

            if (!$apply) {
                $io->note(\sprintf(
                    'To apply, re-run with: --apply --expected-count=%d (plus the same --url). This is irreversible.',
                    $count
                ));

                return Command::SUCCESS;
            }

            $this->assertExpectedCount($input, $count);

            Database::setManager($this->em);
            Container::setContainer($this->kernel->getContainer());
            // The legacy code reads the current user from the HTTP session, which the command line does not have.
            Container::setSession(new HttpSession(new MockArraySessionStorage()));

            $ids = array_map('intval', $this->connection->fetchFirstColumn(
                'SELECT s.id FROM session s WHERE '.self::WHERE.' ORDER BY s.id',
                $params
            ));

            $deleted = 0;
            $failed = [];
            $progress = $io->createProgressBar(\count($ids));
            foreach ($ids as $i => $id) {
                try {
                    $session = $this->em->find(Session::class, $id);
                    if (null !== $session) {
                        $this->sessionWriter->delete($session);
                    }
                    // The ORM can cancel the removal without any error (a cascade that persists the session again):
                    // only a session that is really gone counts as deleted.
                    if (null !== $session
                        && false === $this->connection->fetchOne('SELECT id FROM session WHERE id = :id', ['id' => $id])
                    ) {
                        ++$deleted;
                    } else {
                        $failed[] = $id;
                    }
                } catch (Throwable $e) {
                    $failed[] = $id;
                    $io->getErrorStyle()->writeln(\sprintf("\nSession #%d: %s", $id, $e->getMessage()));
                    if (!$this->em->isOpen()) {
                        throw new RuntimeException('The entity manager was closed by an error: stopping.', 0, $e);
                    }
                }
                if (0 === ($i + 1) % self::CLEAR_EVERY) {
                    $this->em->clear();
                }
                $progress->advance();
            }
            $progress->finish();
            $io->newLine(2);

            $io->success(\sprintf('%d session(s) deleted.', $deleted));
            if ([] !== $failed) {
                $io->warning(\sprintf(
                    '%d session(s) could not be deleted (required by a sequence, still present after the deletion, or an error): %s',
                    \count($failed),
                    implode(', ', \array_slice($failed, 0, 50)).(\count($failed) > 50 ? ', …' : '')
                ));

                return Command::FAILURE;
            }

            return Command::SUCCESS;
        } catch (DbalException|RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }
}
