<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3IssuerService;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3ManagedKeyStore;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3OperationService;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3SelfServicePolicy;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use const FILTER_VALIDATE_INT;

#[AsCommand(name: 'chamilo:open-badges3:work', description: 'Provision opted-in Open Badges 3 issuers and process managed issuers across the installation.')]
final class OpenBadge3ManagedWorkerCommand extends Command
{
    private const int MAX_OPERATIONS_PER_PORTAL = 10;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SettingsManager $settings,
        private readonly OpenBadge3IssuerService $issuerService,
        private readonly OpenBadge3OperationService $operations,
        private readonly OpenBadge3SelfServicePolicy $policy,
        private readonly OpenBadge3ManagedKeyStore $keys,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Explicitly allow provisioning, signing and processing.')
            ->addOption('portal-id', null, InputOption::VALUE_REQUIRED, 'Optionally restrict the run to one portal.')
            ->addOption('adopt-key', null, InputOption::VALUE_REQUIRED, 'Copy an existing issuer private key into managed storage; requires --portal-id. The original is not changed.')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawPortal = $input->getOption('portal-id');
        $portalId = null === $rawPortal ? null : filter_var($rawPortal, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $adopt = $input->getOption('adopt-key');
        if (!$input->getOption('apply') || false === $portalId || (null !== $adopt && null === $portalId)) {
            $output->writeln('<error>Use --apply, a valid optional --portal-id, and --portal-id for --adopt-key. No records changed.</error>');

            return Command::INVALID;
        }

        try {
            $result = $this->keys->synchronized(fn (): int => $this->runManaged($output, $portalId, $adopt));
            if (null === $result) {
                $output->writeln('A managed worker is already running.');

                return null === $adopt ? Command::SUCCESS : Command::FAILURE;
            }

            return $result;
        } catch (Throwable) {
            $output->writeln('<error>Managed worker unavailable. Check operator home, key permissions and database availability. No keys are printed.</error>');

            return Command::FAILURE;
        }
    }

    private function runManaged(OutputInterface $output, ?int $portalId, ?string $adopt): int
    {
        $ids = $this->em->createQuery('SELECT a.id FROM '.AccessUrl::class.' a WHERE a.active = 1 ORDER BY a.id')->getSingleColumnResult();
        $ids = array_map('intval', $ids);
        if (null !== $portalId) {
            if (!\in_array($portalId, $ids, true)) {
                $output->writeln('<error>Active portal not found.</error>');

                return Command::FAILURE;
            }
            $ids = [$portalId];
        }
        $failed = false;
        foreach ($ids as $id) {
            $stage = 'issuer lookup';

            try {
                $issuer = $this->em->find(OpenBadge3Issuer::class, $id);
                // Existing managed issuers remain maintained even when learner issuance is disabled.
                // A new issuer is created only for an explicitly opted-in portal.
                if (!$issuer instanceof OpenBadge3Issuer && !$this->policy->enabled($id) && null === $adopt) {
                    if (null !== $portalId) {
                        $output->writeln('Portal '.$id.': learner issuance is disabled; no issuer created.');
                    }

                    continue;
                }
                $stage = 'portal validation';
                $portal = $this->issuerService->portal($id);
                $origin = rtrim($portal->getUrl(), '/');
                $matches = $this->em->getRepository(AccessUrl::class)->findBy(['url' => [$origin, $origin.'/']]);
                if (1 !== \count($matches) || $matches[0]->getId() !== $id) {
                    throw new RuntimeException('The registered portal origin must be unique.');
                }
                if (null !== $adopt) {
                    $stage = 'existing key adoption';
                    if (!$issuer instanceof OpenBadge3Issuer || $issuer->getOrigin() !== $origin) {
                        throw new RuntimeException('An existing issuer for this portal is required.');
                    }
                    $this->keys->adopt($id, $this->issuerService->readKey($adopt), OpenBadge3Issuer::fingerprint($issuer->getPublicJwk()));
                    $output->writeln('Portal '.$id.': existing issuer key selected for managed processing.');
                    $output->writeln('Managed key directory: '.$this->keys->directory());
                }
                if (!$issuer instanceof OpenBadge3Issuer) {
                    $stage = 'institution settings';
                    $this->settings->setUrl($portal);
                    $name = trim((string) $this->settings->getSetting('platform.institution', true));
                    if ('' === $name) {
                        $name = trim((string) $this->settings->getSetting('platform.site_name', true));
                    }
                    if ('' === $name || \strlen($name) > 255 || $name !== strip_tags($name)) {
                        throw new RuntimeException('A valid institution name is required.');
                    }
                    $stage = 'key provisioning';
                    $path = $this->keys->generate($id);
                    $key = $this->issuerService->readKey($path);
                    $stage = 'issuer initialization';
                    $this->issuerService->initialize($id, $name, $key);
                    $output->writeln('Portal '.$id.': issuer initialized. Back up the managed key directory.');
                    $output->writeln('Managed key directory: '.$this->keys->directory());
                } else {
                    $stage = 'managed key lookup';
                    if ($issuer->getOrigin() !== $origin) {
                        throw new RuntimeException('The issuer origin has changed.');
                    }
                    $path = $this->keys->matchingPath($id, OpenBadge3Issuer::fingerprint($issuer->getPublicJwk()));
                    if (null === $path) {
                        $output->writeln('Portal '.$id.': existing issuer has no matching managed key; left unchanged. Use its existing worker or adopt the matching key.');
                        $failed = $failed || null !== $portalId;

                        continue;
                    }
                    $key = $this->issuerService->readKey($path);
                }
                $stage = 'operation processing or status refresh';
                $count = 0;
                // process() also refreshes the public status list before expiry, even with an empty queue.
                while ($count < self::MAX_OPERATIONS_PER_PORTAL && $this->operations->process($id, $key)) {
                    ++$count;
                    $this->em->clear();
                }
                if ($count > 0 || null !== $portalId) {
                    $output->writeln('Portal '.$id.': '.$count.' operation(s) completed; status checked.');
                }
            } catch (Throwable) {
                $failed = true;
                $output->writeln('<error>Portal '.$id.': managed operation failed during '.$stage.'. Verify the operator configuration and pending operations. No issuer identity was replaced.</error>');
                if (!$this->em->isOpen()) {
                    $output->writeln('<error>Database unit of work closed; remaining portals will be handled on a subsequent run.</error>');

                    break;
                }
            } finally {
                // Do not reuse potentially stale entities across portals or operations.
                if ($this->em->isOpen()) {
                    $this->em->clear();
                }
                unset($key);
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
