<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\UserAnonymizationHelper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Pseudonymizes one user. By design, nothing derived from the new pseudonym is ever printed or logged, not even in
 * verbose mode and not in error messages: the point of pseudonymization is that the person cannot be recognized
 * afterwards, including by the person who ran the command.
 */
#[AsCommand(
    name: 'user:pseudonymize',
    description: 'Pseudonymize one user account, given its username (default) or its user ID (--by-id). The pseudonym is never displayed.'
)]
final class PseudonymizeUserCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserAnonymizationHelper $pseudonymizationHelper,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setHelp(
                <<<'HELP'
                    Replaces the personal data of <info>one user</info> by random placeholders, using the same service as
                    the "Anonymise users list" admin tool (UserAnonymizationHelper): name, username, email, phone,
                    address, biography, date of birth, profile picture, consent records and, unless
                    <info>--keep-ip</info> is given, the IP addresses of the main tracking tables.

                    The user is identified by its <info>username</info>, or by its numeric <info>user ID</info> when
                    <info>--by-id</info> is given. The new pseudonym is deliberately <comment>never displayed or
                    logged</comment>: the user must not be recognizable afterwards.

                    Refused: the technical anonymous and fallback accounts, and accounts that were already
                    pseudonymized. Platform administrators are allowed, after an explicit warning.

                    <comment>This is irreversible.</comment> It does not change the password hash, API token or
                    multi-factor settings, and it does not erase message bodies, forum posts, tickets, documents,
                    custom (extra field) values that are not flagged "auto remove", or the IPs stored in tables not
                    covered by the pseudonymization service.

                    Examples:
                      <info>php bin/console user:pseudonymize jdoe</info>
                      <info>php bin/console user:pseudonymize 1234 --by-id</info>
                      <info>php bin/console user:pseudonymize jdoe --force --keep-ip</info>
                    HELP
            )
            ->addArgument('identifier', InputArgument::REQUIRED, 'The username of the user, or its user ID with --by-id.')
            ->addOption('by-id', null, InputOption::VALUE_NONE, 'Interpret the argument as a numeric user ID instead of a username.')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation (required in non-interactive mode).')
            ->addOption('keep-ip', null, InputOption::VALUE_NONE, 'Keep the IP addresses stored in the tracking tables (they are replaced by 127.0.0.1 by default).')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $identifier = trim((string) $input->getArgument('identifier'));
        $byId = (bool) $input->getOption('by-id');

        if ($byId && (!ctype_digit($identifier) || (int) $identifier < 1)) {
            $io->error('With --by-id the argument must be a positive integer user ID.');

            return Command::INVALID;
        }
        if (!$byId && '' === $identifier) {
            $io->error('The username must not be empty.');

            return Command::INVALID;
        }

        $row = $byId
            ? $this->connection->fetchAssociative(
                'SELECT id, username, email, status, roles FROM user WHERE id = :id',
                ['id' => (int) $identifier],
                ['id' => ParameterType::INTEGER]
            )
            : $this->connection->fetchAssociative(
                'SELECT id, username, email, status, roles FROM user WHERE username = :username',
                ['username' => $identifier]
            );

        if (false === $row) {
            $io->error($byId ? 'No user found with this ID.' : 'No user found with this username.');

            return Command::FAILURE;
        }

        $userId = (int) $row['id'];

        if (PseudonymizeAllUsersCommand::isTechnical($row)) {
            $io->error(\sprintf('User #%d is a technical account (anonymous or fallback user) and cannot be pseudonymized.', $userId));

            return Command::FAILURE;
        }
        if (PseudonymizeAllUsersCommand::isPseudonymized($row)) {
            $io->error(\sprintf('User #%d is already pseudonymized.', $userId));

            return Command::FAILURE;
        }

        $isAdmin = PseudonymizeAllUsersCommand::isAdmin($row);

        if (!$input->getOption('force')) {
            if (!$input->isInteractive()) {
                $io->error('Pseudonymization is irreversible: use --force to run it without confirmation.');

                return Command::FAILURE;
            }
            if ($isAdmin) {
                $io->warning(\sprintf(
                    'User #%d is a platform administrator. Once pseudonymized, nobody will know which username and email this account has any more.',
                    $userId
                ));
            }
            $io->warning('This irreversibly erases personal data.');
            if (!$io->confirm(\sprintf('Pseudonymize user #%d?', $userId), false)) {
                $io->writeln('Aborted, nothing was changed.');

                return Command::FAILURE;
            }
        } elseif ($isAdmin) {
            $io->warning(\sprintf('User #%d is a platform administrator.', $userId));
        }

        try {
            $user = $this->entityManager->find(User::class, $userId);
            if (!$user instanceof User) {
                $io->error(\sprintf('User #%d could not be loaded.', $userId));

                return Command::FAILURE;
            }
            $this->pseudonymizationHelper->anonymize($user, !$input->getOption('keep-ip'));
        } catch (Throwable $e) {
            // Only the class: the message of a database error could quote the new values.
            $io->error(\sprintf('Pseudonymization of user #%d failed (%s).', $userId, $e::class));

            return Command::FAILURE;
        }

        $io->success(\sprintf('User #%d pseudonymized.', $userId));

        return Command::SUCCESS;
    }
}
