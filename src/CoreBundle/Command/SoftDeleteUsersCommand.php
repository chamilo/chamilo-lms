<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'chamilo:soft-delete-users',
    description: 'Soft-delete learner accounts whose first name contains a term (e.g. after a bot registration wave).'
)]
final class SoftDeleteUsersCommand extends Command
{
    use DryRunByDefaultTrait;
    use UserNameFilterTrait;

    private const int SAMPLE_SIZE = 20;

    public function __construct(
        private readonly Connection $connection,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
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

            [$where, $params, $types] = $this->buildUserNameFilter($input, [User::ACTIVE, User::INACTIVE]);

            $count = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM user u WHERE '.$where, $params, $types);

            $io->writeln($apply ? '<info>Apply mode.</info>' : '<comment>Dry-run: nothing will be changed.</comment>');
            $io->writeln(\sprintf('Matching learner accounts: %d', $count));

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
                    'To apply, re-run with: --apply --expected-count=%d (plus the same filters).',
                    $count
                ));

                return Command::SUCCESS;
            }

            $this->assertExpectedCount($input, $count);

            $affected = (int) $this->connection->executeStatement(
                'UPDATE user SET active = :deleted, confirmation_token = CASE WHEN confirmation_token LIKE \'emailconfirm%\' THEN NULL ELSE confirmation_token END WHERE '.str_replace('u.', '', $where),
                ['deleted' => User::SOFT_DELETED] + $params,
                $types
            );
            $io->success(\sprintf('%d account(s) soft-deleted.', $affected));

            return Command::SUCCESS;
        } catch (DbalException|RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }
}
