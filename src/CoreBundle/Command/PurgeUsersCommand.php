<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Service\User\UserDeleter;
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
use Symfony\Component\HttpKernel\KernelInterface;
use Throwable;

#[AsCommand(
    name: 'chamilo:purge-users',
    description: 'Permanently delete learner accounts that are already soft-deleted and whose first name contains a term.'
)]
final class PurgeUsersCommand extends Command
{
    use DryRunByDefaultTrait;
    use UserNameFilterTrait;

    private const int SAMPLE_SIZE = 20;
    private const int CLEAR_EVERY = 200;

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManager $em,
        private readonly KernelInterface $kernel,
        private readonly UserDeleter $userDeleter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(
            'Only accounts that are ALREADY soft-deleted (see chamilo:soft-delete-users) are considered, so the '
            .'removal is always a second, deliberate step. Each account goes through UserDeleter::delete($id, true), '
            .'the same path as "Delete permanently" in the admin "Deleted users" tab: accounts that cannot be '
            .'removed (e.g. the only teacher of a course) are reported and skipped. This cannot be undone.'
        );
        $this->addUserNameFilterOptions();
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

            [$where, $params, $types] = $this->buildUserNameFilter($input, [User::SOFT_DELETED]);

            $count = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM user u WHERE '.$where, $params, $types);

            $io->writeln($apply ? '<info>Apply mode.</info>' : '<comment>Dry-run: nothing will be changed.</comment>');
            $io->writeln(\sprintf('Soft-deleted learner accounts matching: %d', $count));

            $sample = $this->connection->fetchAllAssociative(
                'SELECT u.id, u.username, u.firstname, u.email, u.created_at FROM user u WHERE '.$where
                .' ORDER BY u.id LIMIT '.self::SAMPLE_SIZE,
                $params,
                $types
            );
            if ([] !== $sample) {
                $io->table(['id', 'username', 'firstname', 'email', 'created_at'], $sample);
            }

            if (!$apply) {
                $io->note(\sprintf(
                    'To apply, re-run with: --apply --expected-count=%d (plus the same filters). This is irreversible.',
                    $count
                ));

                return Command::SUCCESS;
            }

            $this->assertExpectedCount($input, $count);

            Database::setManager($this->em);
            Container::setContainer($this->kernel->getContainer());

            $ids = array_map('intval', $this->connection->fetchFirstColumn(
                'SELECT u.id FROM user u WHERE '.$where.' ORDER BY u.id',
                $params,
                $types
            ));

            $deleted = 0;
            $failed = [];
            $progress = $io->createProgressBar(\count($ids));
            foreach ($ids as $i => $id) {
                try {
                    if ($this->userDeleter->delete($id, true)) {
                        ++$deleted;
                    } else {
                        $failed[] = $id;
                    }
                } catch (Throwable $e) {
                    $failed[] = $id;
                    $io->getErrorStyle()->writeln(\sprintf("\nUser #%d: %s", $id, $e->getMessage()));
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

            $io->success(\sprintf('%d account(s) permanently deleted.', $deleted));
            if ([] !== $failed) {
                $io->warning(\sprintf(
                    '%d account(s) could not be deleted (only teacher of a course, deletion disabled, or an error): %s',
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
