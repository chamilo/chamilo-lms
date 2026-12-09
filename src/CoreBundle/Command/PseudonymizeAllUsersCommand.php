<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\UserAnonymizationHelper;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Generator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'user:pseudonymize-all',
    description: 'Pseudonymize every user account except administrators and technical accounts, e.g. to refresh a validation copy of a production database.'
)]
final class PseudonymizeAllUsersCommand extends Command
{
    public const string SKIP_ADMIN = 'platform administrators';
    public const string SKIP_TECHNICAL = 'technical accounts (anonymous and fallback users)';
    public const string SKIP_ALREADY_PSEUDONYMIZED = 'already pseudonymized';

    private const int DEFAULT_BATCH_SIZE = 100;

    /**
     * Shape of the username/email pair written by UserAnonymizationHelper::anonymize(), which pseudonymizes the account: the username is
     * uniqid('anon', true) and the email is that same value followed by @example.com.
     */
    private const string PSEUDONYMIZED_USERNAME_PATTERN = '/^anon[0-9a-f]{13}[0-9]\.[0-9]{8}$/';

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserAnonymizationHelper $pseudonymizationHelper,
    ) {
        parent::__construct();
    }

    /**
     * Why a user row must be left alone, or null when it has to be pseudonymized.
     *
     * @param array{id: int|string, username: string, email: string, status: int|string, roles: string|null} $row
     */
    public static function getSkipReason(array $row): ?string
    {
        if (self::isAdmin($row)) {
            return self::SKIP_ADMIN;
        }

        if (self::isTechnical($row)) {
            return self::SKIP_TECHNICAL;
        }

        if (self::isPseudonymized($row)) {
            return self::SKIP_ALREADY_PSEUDONYMIZED;
        }

        return null;
    }

    /**
     * Platform administrator (ROLE_ADMIN or ROLE_GLOBAL_ADMIN).
     *
     * @param array{roles: string|null} $row
     */
    public static function isAdmin(array $row): bool
    {
        return 1 === preg_match('/"ROLE_(GLOBAL_)?ADMIN"/', (string) ($row['roles'] ?? ''));
    }

    /**
     * Technical account: the anonymous user, the fallback user or any ROLE_ANONYMOUS account.
     *
     * @param array{status: int|string, roles: string|null} $row
     */
    public static function isTechnical(array $row): bool
    {
        return \in_array((int) $row['status'], [User::ANONYMOUS, User::ROLE_FALLBACK], true)
            || str_contains((string) ($row['roles'] ?? ''), '"ROLE_ANONYMOUS"');
    }

    /**
     * Whether the account already carries the username/email pair written by the pseudonymization service.
     *
     * @param array{username: string, email: string} $row
     */
    public static function isPseudonymized(array $row): bool
    {
        $username = (string) $row['username'];

        return 1 === preg_match(self::PSEUDONYMIZED_USERNAME_PATTERN, $username)
            && (string) $row['email'] === $username.'@example.com';
    }

    protected function configure(): void
    {
        $this
            ->setHelp(
                <<<'HELP'
                    Replaces the personal data of <info>every user</info> by random placeholders (pseudonymization), using the same
                    service as the "Anonymise users list" admin tool (UserAnonymizationHelper): name, username, email,
                    phone, address, biography, date of birth, profile picture, consent records and, unless
                    <info>--keep-ip</info> is given, the IP addresses of the main tracking tables.

                    Never touched: platform administrators (ROLE_ADMIN, ROLE_GLOBAL_ADMIN), the technical anonymous
                    and fallback accounts, and accounts that were already pseudonymized (the command can be re-run).

                    <comment>This is irreversible. Only run it on a copy of the database</comment> (typically a
                    validation copy of a production portal), never on the production database itself.
                    It does not change password hashes, API tokens or multi-factor settings, and it does not erase
                    message bodies, forum posts, tickets, documents, custom (extra field) values that are not flagged
                    "auto remove", or the IPs stored in tables not covered by the pseudonymization service.

                    Examples:
                      <info>php bin/console user:pseudonymize-all --dry-run</info>
                      <info>php bin/console user:pseudonymize-all</info>      (asks for confirmation)
                      <info>php bin/console user:pseudonymize-all --force --batch-size=500</info>
                    HELP
            )
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count and list what would be done, change nothing.')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation (required in non-interactive mode).')
            ->addOption('keep-ip', null, InputOption::VALUE_NONE, 'Keep the IP addresses stored in the tracking tables (they are replaced by 127.0.0.1 by default).')
            ->addOption(
                'batch-size',
                null,
                InputOption::VALUE_REQUIRED,
                'Number of users read per batch; the entity manager is cleared between batches.',
                (string) self::DEFAULT_BATCH_SIZE
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $rawBatchSize = (string) $input->getOption('batch-size');
        if (!ctype_digit($rawBatchSize) || (int) $rawBatchSize < 1) {
            $io->error('--batch-size must be a positive integer.');

            return Command::INVALID;
        }
        $batchSize = (int) $rawBatchSize;
        $dryRun = (bool) $input->getOption('dry-run');
        $wipeIp = !$input->getOption('keep-ip');

        // First, read-only pass: classify every account.
        $toPseudonymize = 0;
        $skipped = [];
        $sample = [];
        foreach ($this->iterateUserRowBatches($batchSize) as $rows) {
            foreach ($rows as $row) {
                $reason = self::getSkipReason($row);
                if (null === $reason) {
                    ++$toPseudonymize;
                    if ($dryRun && $io->isVerbose()) {
                        $sample[] = [$row['id'], $row['username'], $row['email']];
                    }

                    continue;
                }
                $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
            }
        }

        if ($dryRun) {
            $io->writeln('<comment>Dry-run: nothing will be changed.</comment>');
        }
        $io->writeln(\sprintf('Users to pseudonymize: %d', $toPseudonymize));
        foreach ($skipped as $reason => $count) {
            $io->writeln(\sprintf('Skipped, %s: %d', $reason, $count));
        }
        if ([] !== $sample) {
            $io->table(['id', 'username', 'email'], $sample);
        }

        if ($dryRun) {
            return Command::SUCCESS;
        }

        if (0 === $toPseudonymize) {
            $io->success('Nothing to pseudonymize.');

            return Command::SUCCESS;
        }

        if (!$input->getOption('force')) {
            if (!$input->isInteractive()) {
                $io->error('Pseudonymization is irreversible: use --force to run it without confirmation.');

                return Command::FAILURE;
            }
            $io->warning('This irreversibly erases personal data. Only continue on a copy of the database, never on production.');
            if (!$io->confirm(\sprintf('Pseudonymize %d user(s)?', $toPseudonymize), false)) {
                $io->writeln('Aborted, nothing was changed.');

                return Command::FAILURE;
            }
        }

        // Second pass: pseudonymize. Rows are read again, so accounts changed since the first pass are re-checked.
        $processed = 0;
        $errors = [];
        $progress = $io->createProgressBar($toPseudonymize);
        $progress->start();
        foreach ($this->iterateUserRowBatches($batchSize) as $rows) {
            foreach ($rows as $row) {
                if (null !== self::getSkipReason($row)) {
                    continue;
                }

                $userId = (int) $row['id'];

                try {
                    $user = $this->entityManager->find(User::class, $userId);
                    if (!$user instanceof User) {
                        $errors[$userId] = 'user not found';
                    } else {
                        $this->pseudonymizationHelper->anonymize($user, $wipeIp);
                        ++$processed;
                    }
                } catch (Throwable $e) {
                    // Only the class: the message of a database error could quote the new values.
                    $errors[$userId] = $e::class;
                    if (!$this->entityManager->isOpen()) {
                        $progress->finish();
                        $io->newLine(2);
                        $io->error('The entity manager was closed by an error: stopping.');

                        return $this->report($io, $processed, $skipped, $errors, false);
                    }
                }
                $progress->advance();
            }
            $this->entityManager->clear();
        }
        $progress->finish();
        $io->newLine(2);

        return $this->report($io, $processed, $skipped, $errors, true);
    }

    /**
     * @param array<string, int> $skipped
     * @param array<int, string> $errors
     */
    private function report(SymfonyStyle $io, int $processed, array $skipped, array $errors, bool $completed): int
    {
        $io->writeln(\sprintf('Pseudonymized: %d', $processed));
        foreach ($skipped as $reason => $count) {
            $io->writeln(\sprintf('Skipped, %s: %d', $reason, $count));
        }
        $io->writeln(\sprintf('Errors: %d', \count($errors)));
        foreach ($errors as $userId => $message) {
            $io->getErrorStyle()->writeln(\sprintf('  User #%d: %s', $userId, $message));
        }

        if ([] !== $errors || !$completed) {
            return Command::FAILURE;
        }

        $io->success(\sprintf('%d user(s) pseudonymized.', $processed));

        return Command::SUCCESS;
    }

    /**
     * Reads the minimal columns of every user, one batch at a time by increasing id (keyset pagination: memory-safe and
     * not disturbed by the updates done while iterating).
     *
     * @return Generator<int, list<array{id: int|string, username: string, email: string, status: int|string, roles: string|null}>>
     */
    private function iterateUserRowBatches(int $batchSize): Generator
    {
        $lastId = 0;
        do {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id, username, email, status, roles FROM user WHERE id > :lastId ORDER BY id LIMIT '.$batchSize,
                ['lastId' => $lastId],
                ['lastId' => ParameterType::INTEGER]
            );

            if ([] === $rows) {
                return;
            }
            $lastId = (int) $rows[array_key_last($rows)]['id'];

            yield $rows;
        } while (\count($rows) === $batchSize);
    }
}
