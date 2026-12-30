<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Service\User\UserDeleter;
use Database;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManager;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\KernelInterface;
use Throwable;

#[AsCommand(
    name: 'chamilo:delete-users-outside-access-url',
    description: 'Permanently delete every user account that is not subscribed to a given access URL, except the usernames to keep.'
)]
final class DeleteUsersOutsideAccessUrlCommand extends Command
{
    use DryRunByDefaultTrait;
    use KeepAccessUrlOptionTrait;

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
            'Deletes the accounts that have no subscription to the access URL given with --url, whatever their status '
            .'(active, inactive or already soft-deleted) and their role, administrators included. The accounts given '
            .'with --keep-username, the anonymous user and the fallback user are always kept. Each account goes through '
            .'UserDeleter::delete($id, true), the same path as "Delete permanently" in the admin "Deleted users" '
            .'tab: its resources are handed over to the fallback user, so no course is deleted, and an account that is '
            .'the only teacher of a course is reported and skipped. This cannot be undone.'
        );
        $this->addKeepUrlOption();
        $this->addOption(
            'keep-username',
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Username of an account to keep even if it is not subscribed to the URL. Repeat the option for each account.'
        );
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

            $urlId = $this->resolveKeepUrlId($input, $this->connection);
            $keepUsernames = $this->resolveKeepUsernames($input);

            [$where, $params, $types] = $this->buildFilter($urlId, $keepUsernames);

            $count = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM user u WHERE '.$where, $params, $types);

            $io->writeln($apply ? '<info>Apply mode.</info>' : '<comment>Dry-run: nothing will be changed.</comment>');
            $io->writeln(\sprintf('Kept access URL: #%d. Kept usernames: %s.', $urlId, [] === $keepUsernames ? 'none' : implode(', ', $keepUsernames)));
            $io->writeln(\sprintf('User accounts to delete: %d', $count));

            $sample = $this->connection->fetchAllAssociative(
                'SELECT u.id, u.username, u.firstname, u.lastname, u.active FROM user u WHERE '.$where
                .' ORDER BY u.id LIMIT '.self::SAMPLE_SIZE,
                $params,
                $types
            );
            if ([] !== $sample) {
                $io->table(['id', 'username', 'firstname', 'lastname', 'active'], $sample);
            }

            // Administrators are listed in full: deleting one of them is rarely intended.
            $admins = $this->connection->fetchAllAssociative(
                'SELECT u.id, u.username, u.roles FROM user u WHERE '.$where.' AND u.roles LIKE :admin ORDER BY u.id',
                $params + ['admin' => '%ADMIN%'],
                $types
            );
            if ([] !== $admins) {
                $io->warning(\sprintf('%d administrator account(s) would be deleted: add --keep-username for those to keep.', \count($admins)));
                $io->table(['id', 'username', 'roles'], $admins);
            }

            if (!$apply) {
                $io->note(\sprintf(
                    'To apply, re-run with: --apply --expected-count=%d (plus the same --url and --keep-username). This is irreversible.',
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

    /**
     * A mistyped username would not protect the account meant to be kept, so every one of them must exist.
     *
     * @return string[]
     *
     * @throws RuntimeException when a username to keep matches no account
     */
    private function resolveKeepUsernames(InputInterface $input): array
    {
        $usernames = array_values(array_unique(array_filter(array_map(
            static fn ($username): string => trim((string) $username),
            (array) $input->getOption('keep-username')
        ), static fn (string $username): bool => '' !== $username)));

        if ([] === $usernames) {
            return [];
        }

        $found = $this->connection->fetchFirstColumn(
            'SELECT username FROM user WHERE username IN (:usernames)',
            ['usernames' => $usernames],
            ['usernames' => ArrayParameterType::STRING]
        );
        $missing = array_diff($usernames, $found);
        if ([] !== $missing) {
            throw new RuntimeException(\sprintf('No account has the username(s) to keep: %s.', implode(', ', $missing)));
        }

        return $usernames;
    }

    /**
     * @param string[] $keepUsernames
     *
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function buildFilter(int $urlId, array $keepUsernames): array
    {
        $where = 'u.status NOT IN (:systemStatuses)'
            .' AND NOT EXISTS (SELECT 1 FROM access_url_rel_user aru WHERE aru.user_id = u.id AND aru.access_url_id = :urlId)';
        $params = [
            'systemStatuses' => [User::ANONYMOUS, User::ROLE_FALLBACK],
            'urlId' => $urlId,
        ];
        $types = ['systemStatuses' => ArrayParameterType::INTEGER];

        if ([] !== $keepUsernames) {
            $where .= ' AND u.username NOT IN (:keepUsernames)';
            $params['keepUsernames'] = $keepUsernames;
            $types['keepUsernames'] = ArrayParameterType::STRING;
        }

        return [$where, $params, $types];
    }
}
