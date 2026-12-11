<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Service\Badge\OpenBadge3IssuerService;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3OperationService;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use const FILTER_VALIDATE_INT;

#[AsCommand(name: 'chamilo:open-badges3:issuer', description: 'Operate an explicitly configured Open Badges 3 issuer pilot.')]
final class OpenBadge3IssuerCommand extends Command
{
    public function __construct(
        private readonly OpenBadge3IssuerService $issuer,
        private readonly OpenBadge3OperationService $operations
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::REQUIRED, 'initialize, issue, revoke, refresh, process, rotate or maintain')
            ->addOption('portal-id', null, InputOption::VALUE_REQUIRED, 'Explicit Access URL ID')
            ->addOption('key-file', null, InputOption::VALUE_REQUIRED, 'Absolute path to the dedicated RSA private key')
            ->addOption('new-key-file', null, InputOption::VALUE_REQUIRED, 'Dedicated replacement RSA private key for rotation')
            ->addOption('issuer-name', null, InputOption::VALUE_REQUIRED, 'Institution name for initialization')
            ->addOption('assignment-id', null, InputOption::VALUE_REQUIRED, 'Acquired SkillRelUser ID')
            ->addOption('credential-token', null, InputOption::VALUE_REQUIRED, 'Credential token for revocation')
            ->addOption('recipient-approved', null, InputOption::VALUE_NONE, 'Confirm that recipient approval and publication of achievement metadata have been checked')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Explicitly authorize the requested write')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = (string) $input->getArgument('action');
        $portalId = filter_var($input->getOption('portal-id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!\in_array($action, ['initialize', 'issue', 'revoke', 'refresh', 'process', 'rotate', 'maintain'], true) || false === $portalId || !$input->getOption('apply')) {
            $output->writeln('<error>A supported action, explicit --portal-id and --apply are required. No records changed.</error>');

            return Command::INVALID;
        }
        $assignmentId = filter_var($input->getOption('assignment-id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $token = (string) $input->getOption('credential-token');
        $name = trim((string) $input->getOption('issuer-name'));
        if (('issue' === $action && (false === $assignmentId || !$input->getOption('recipient-approved')))
            || ('revoke' === $action && !preg_match('/\A[a-f0-9]{64}\z/D', $token))
            || ('initialize' === $action && '' === $name)) {
            $output->writeln('<error>Missing required action-specific options. No records changed.</error>');

            return Command::INVALID;
        }

        try {
            $key = $this->issuer->readKey((string) $input->getOption('key-file'));

            switch ($action) {
                case 'initialize':
                    $this->issuer->initialize($portalId, $name, $key);
                    $output->writeln('<info>Issuer initialized with a signed status list.</info>');

                    break;

                case 'issue':
                    $record = $this->issuer->issue($portalId, $assignmentId, $key);
                    $output->writeln('Credential token: '.$record->getToken());
                    $output->writeln('Owner download: '.$record->getIssuer()->getOrigin().'/open-badges/credentials/'.$record->getToken().'.jwt');
                    $output->writeln('Owner PNG: '.$record->getIssuer()->getOrigin().'/open-badges/credentials/'.$record->getToken().'.png');

                    break;

                case 'revoke':
                    $this->issuer->refresh($portalId, $key, $token);
                    $output->writeln('<info>Credential permanently revoked and signed status list updated.</info>');

                    break;

                case 'process':
                    $processed = $this->operations->process($portalId, $key);
                    $output->writeln($processed ? '<info>Pending operation completed.</info>' : '<info>No pending operation.</info>');

                    break;

                case 'rotate':
                    $replacement = $this->issuer->readKey((string) $input->getOption('new-key-file'));
                    $this->issuer->rotate($portalId, $key, $replacement);
                    $output->writeln('<info>Signing key rotated. Historical public keys retained.</info>');

                    break;

                case 'maintain':
                    $reviewCount = $this->issuer->maintain($portalId, $key);
                    $output->writeln('<info>Signed status list refreshed. Academic sources requiring review: '.$reviewCount.'. No credentials were revoked.</info>');

                    break;

                case 'refresh':
                    $this->issuer->refresh($portalId, $key);
                    $output->writeln('<info>Signed status list refreshed.</info>');

                    break;
            }
        } catch (Throwable $exception) {
            // Never print SQL parameters, JWTs or key material from unexpected exceptions.
            $message = RuntimeException::class === $exception::class || InvalidArgumentException::class === $exception::class
                ? $exception->getMessage()
                : 'Operation failed; inspect the exception type and local logs without exposing credential or key data.';
            $output->writeln('<error>'.OutputFormatter::escape($message).'</error>');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
