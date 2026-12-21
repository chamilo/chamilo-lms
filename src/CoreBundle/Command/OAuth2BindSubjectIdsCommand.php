<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Helpers\FederatedIdentityHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authenticator\OAuth2\GenericAuthenticator;
use Exception;
use SplFileObject;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Accounts linked to Keycloak, Facebook or a generic OAuth2 provider before the subject id
 * became the decisive match have none stored. An administrator binds them here from a CSV
 * file exported from the provider, with one "username,subject id" row per account.
 */
#[AsCommand(
    name: 'chamilo:oauth2:bind-subject-ids',
    description: 'Store the provider subject id of existing accounts from a CSV file (username,subject_id)',
)]
class OAuth2BindSubjectIdsCommand extends Command
{
    private const array FIELD_BY_PROVIDER = [
        'keycloak' => FederatedIdentityHelper::FIELD_KEYCLOAK_ID,
        'facebook' => FederatedIdentityHelper::FIELD_FACEBOOK_ID,
        'generic' => GenericAuthenticator::EXTRA_FIELD_OAUTH2_ID,
    ];

    public function __construct(
        private readonly FederatedIdentityHelper $federatedIdentityHelper,
        private readonly UserRepository $userRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('provider', InputArgument::REQUIRED, implode(', ', array_keys(self::FIELD_BY_PROVIDER)))
            ->addArgument('file', InputArgument::REQUIRED, 'CSV file with the columns username and subject id, without a header')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report what would change and write nothing')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $provider = (string) $input->getArgument('provider');
        $dryRun = (bool) $input->getOption('dry-run');

        $fieldVariable = self::FIELD_BY_PROVIDER[$provider] ?? null;

        if (null === $fieldVariable) {
            $io->error(\sprintf('Unknown provider "%s". Use one of: %s.', $provider, implode(', ', array_keys(self::FIELD_BY_PROVIDER))));

            return Command::INVALID;
        }

        if ($dryRun) {
            $io->note('Dry run. Nothing is written.');
        }

        $stored = 0;
        $alreadyStored = 0;
        $conflicts = [];

        try {
            $file = new SplFileObject((string) $input->getArgument('file'));
            $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD);

            foreach ($file as $lineIndex => $row) {
                $line = (int) $lineIndex + 1;
                $username = trim((string) ($row[0] ?? ''));
                $subject = trim((string) ($row[1] ?? ''));

                if ('' === $username || '' === $subject) {
                    $conflicts[] = \sprintf('Line %d: the username or the subject id is empty.', $line);

                    continue;
                }

                $user = $this->userRepository->findOneBy(['username' => $username]);

                if (null === $user) {
                    $conflicts[] = \sprintf('Line %d: no account with the username "%s".', $line, $username);

                    continue;
                }

                $storedSubject = $this->federatedIdentityHelper->getStoredSubject($user, $fieldVariable);

                if (null !== $storedSubject) {
                    if ($storedSubject === $subject) {
                        ++$alreadyStored;
                    } else {
                        $conflicts[] = \sprintf('Line %d: "%s" holds the subject id %s. Left untouched.', $line, $username, $storedSubject);
                    }

                    continue;
                }

                // Any holder counts, a soft-deleted one included: two rows with the same
                // subject would make it ambiguous.
                $holderIds = $this->federatedIdentityHelper->findHolderIds($fieldVariable, $subject);

                if ([] !== $holderIds) {
                    $conflicts[] = \sprintf('Line %d: the subject id %s belongs to the user %s. Left untouched.', $line, $subject, implode(', ', $holderIds));

                    continue;
                }

                ++$stored;

                if (!$dryRun) {
                    $this->federatedIdentityHelper->bind($user, $fieldVariable, $subject);
                }

                $io->text(\sprintf('"%s" takes the subject id %s.', $username, $subject));
            }
        } catch (Exception $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        $io->table(
            ['Result', 'Accounts'],
            [
                [$dryRun ? 'Subject id to store' : 'Subject id stored', $stored],
                ['Subject id already stored', $alreadyStored],
                ['Needs a manual decision', \count($conflicts)],
            ]
        );

        if ([] !== $conflicts) {
            $io->warning('Some rows need a manual decision. This command changed none of them.');
            $io->listing($conflicts);

            return Command::FAILURE;
        }

        $io->success('Every row is bound to its account.');

        return Command::SUCCESS;
    }
}
