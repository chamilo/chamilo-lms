<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Command;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorCredentials;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorPolicy;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'chamilo:2fa:reset', description: 'Reset two-factor authentication for one user')]
final class ResetTwoFactorCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly TwoFactorCredentials $credentials,
        private readonly TwoFactorPolicy $policy
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('username', InputArgument::REQUIRED)->addOption('yes', null, InputOption::VALUE_NONE, 'Confirm the reset')->addOption('force-reenrolment', null, InputOption::VALUE_NONE, 'Require verified enrolment on next access');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$input->getOption('yes')) {
            $output->writeln('<error>Use --yes to confirm the reset.</error>');

            return Command::INVALID;
        }
        $user = $this->users->findOneBy(['username' => $input->getArgument('username')]);
        if (!$user instanceof User) {
            $output->writeln('<error>User not found.</error>');

            return Command::FAILURE;
        }
        $force = (bool) $input->getOption('force-reenrolment');
        if ($force && !$this->policy->enabled()) {
            $output->writeln('<error>Enable 2FA before requiring re-enrolment.</error>');

            return Command::FAILURE;
        }
        $this->credentials->reset($user, $force, 0);
        $output->writeln('<info>Two-factor authentication has been reset.</info>');

        return Command::SUCCESS;
    }
}
