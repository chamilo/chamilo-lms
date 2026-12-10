<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Update;

use Chamilo\CoreBundle\Service\Update\Dto\UpdateManifest;
use Chamilo\CoreBundle\Service\Update\Dto\UpdatePreflightResult;
use Composer\InstalledVersions;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const PATHINFO_EXTENSION;
use const PHP_VERSION;
use const PREG_SPLIT_NO_EMPTY;

final readonly class UpdatePreflightChecker
{
    private const int MINIMUM_FREE_SPACE_BYTES = 209715200;
    private const int PACKAGE_SPACE_MULTIPLIER = 3;

    private TranslatorInterface $translator;

    public function __construct(
        private KernelInterface $kernel,
        private InstalledChamiloVersionProvider $installedVersionProvider,
        ?TranslatorInterface $translator = null,
    ) {
        $this->translator = $translator ?? new IdentityTranslator();
    }

    public function check(UpdateManifest $manifest, ?string $packagePath = null): UpdatePreflightResult
    {
        $checks = [];
        $errors = [];
        $warnings = [];
        $projectDir = $this->getProjectDir();
        $updateDirectory = $projectDir.'/var/update/downloads';
        $details = [
            'project_dir' => $projectDir,
            'update_directory' => $updateDirectory,
            'installed_version' => $this->getInstalledVersion(),
            'target_version' => $manifest->getVersion(),
            'php_version' => PHP_VERSION,
        ];

        $this->checkUpdateDirectory($updateDirectory, $projectDir, $checks, $errors, $warnings);
        $this->checkDiskSpace($updateDirectory, $projectDir, $packagePath, $checks, $errors, $warnings);
        $this->checkPhpRequirement($manifest, $checks, $errors, $warnings);
        $this->checkPackagePath($packagePath, $checks, $errors, $warnings);
        $this->checkVersionDirection($manifest, $checks, $errors, $warnings);
        $this->checkGitWorkingTree($projectDir, $checks, $warnings);
        $this->checkProjectMetadata($projectDir, $checks, $warnings);

        return UpdatePreflightResult::create($checks, $errors, $warnings, $details);
    }

    /**
     * @param array<int, array{key: string, status: string, message: string, details?: array<string, mixed>}> $checks
     * @param string[]                                                                                        $errors
     * @param string[]                                                                                        $warnings
     */
    private function checkUpdateDirectory(
        string $updateDirectory,
        string $projectDir,
        array &$checks,
        array &$errors,
        array &$warnings
    ): void {
        if (is_dir($updateDirectory)) {
            if (is_writable($updateDirectory)) {
                $this->addCheck($checks, 'update_directory', 'passed', $this->translator->trans('Update directory exists and is writable.'), [
                    'path' => $updateDirectory,
                ]);

                return;
            }

            $message = \sprintf($this->translator->trans('Update directory exists but is not writable: %s'), $updateDirectory);
            $errors[] = $message;
            $this->addCheck($checks, 'update_directory', 'failed', $message, [
                'path' => $updateDirectory,
            ]);

            return;
        }

        $parentDirectory = \dirname($updateDirectory);

        if (is_dir($parentDirectory) && is_writable($parentDirectory)) {
            $message = $this->translator->trans('Update directory does not exist yet, but its parent directory is writable.');
            $warnings[] = $message;
            $this->addCheck($checks, 'update_directory', 'warning', $message, [
                'path' => $updateDirectory,
                'parent' => $parentDirectory,
            ]);

            return;
        }

        $varDirectory = $projectDir.'/var';

        if (is_dir($varDirectory) && is_writable($varDirectory)) {
            $message = $this->translator->trans('Update directory does not exist yet, but it can be created under var/.');
            $warnings[] = $message;
            $this->addCheck($checks, 'update_directory', 'warning', $message, [
                'path' => $updateDirectory,
                'parent' => $varDirectory,
            ]);

            return;
        }

        $message = $this->translator->trans('Update directory does not exist and cannot be created with the current permissions.');
        $errors[] = $message;
        $this->addCheck($checks, 'update_directory', 'failed', $message, [
            'path' => $updateDirectory,
        ]);
    }

    /**
     * @param array<int, array{key: string, status: string, message: string, details?: array<string, mixed>}> $checks
     * @param string[]                                                                                        $errors
     * @param string[]                                                                                        $warnings
     */
    private function checkDiskSpace(
        string $updateDirectory,
        string $projectDir,
        ?string $packagePath,
        array &$checks,
        array &$errors,
        array &$warnings
    ): void {
        $diskPath = $this->findExistingDiskPath($updateDirectory, $projectDir);
        $freeSpace = \function_exists('disk_free_space') ? @disk_free_space(Container::getCacheDir()) : false;

        if (false === $freeSpace) {
            $message = $this->translator->trans('Unable to determine free disk space for update preflight.');
            $warnings[] = $message;
            $this->addCheck($checks, 'disk_space', 'warning', $message, [
                'path' => $diskPath,
            ]);

            return;
        }

        $requiredSpace = self::MINIMUM_FREE_SPACE_BYTES;
        $packageSize = null;

        if (null !== $packagePath && is_file($packagePath)) {
            $size = filesize($packagePath);

            if (false !== $size) {
                $packageSize = $size;
                $requiredSpace = max($requiredSpace, $size * self::PACKAGE_SPACE_MULTIPLIER);
            }
        }

        $details = [
            'path' => $diskPath,
            'free_bytes' => (int) $freeSpace,
            'required_bytes' => $requiredSpace,
            'package_size_bytes' => $packageSize,
        ];

        if ($freeSpace < $requiredSpace) {
            $message = $this->translator->trans('Not enough free disk space for a safe update staging operation.');
            $errors[] = $message;
            $this->addCheck($checks, 'disk_space', 'failed', $message, $details);

            return;
        }

        $message = $this->translator->trans('Free disk space is sufficient for this verification-stage update flow.');
        $this->addCheck($checks, 'disk_space', 'passed', $message, $details);
    }

    /**
     * @param array<int, array{key: string, status: string, message: string, details?: array<string, mixed>}> $checks
     * @param string[]                                                                                        $errors
     * @param string[]                                                                                        $warnings
     */
    private function checkPhpRequirement(UpdateManifest $manifest, array &$checks, array &$errors, array &$warnings): void
    {
        $requirements = $manifest->getRequirements();
        $phpRequirement = $requirements['php'] ?? null;

        if (!\is_string($phpRequirement) || '' === trim($phpRequirement)) {
            $message = $this->translator->trans('Update manifest does not define a PHP version requirement.');
            $warnings[] = $message;
            $this->addCheck($checks, 'php_requirement', 'warning', $message, [
                'php_version' => PHP_VERSION,
            ]);

            return;
        }

        $matchResult = $this->matchesVersionRequirement(PHP_VERSION, $phpRequirement);

        if (null === $matchResult) {
            $message = \sprintf($this->translator->trans('Unable to fully evaluate PHP requirement: %s'), $phpRequirement);
            $warnings[] = $message;
            $this->addCheck($checks, 'php_requirement', 'warning', $message, [
                'php_version' => PHP_VERSION,
                'requirement' => $phpRequirement,
            ]);

            return;
        }

        if (!$matchResult) {
            $message = \sprintf($this->translator->trans('Current PHP version does not satisfy update requirement: %s'), $phpRequirement);
            $errors[] = $message;
            $this->addCheck($checks, 'php_requirement', 'failed', $message, [
                'php_version' => PHP_VERSION,
                'requirement' => $phpRequirement,
            ]);

            return;
        }

        $this->addCheck($checks, 'php_requirement', 'passed', $this->translator->trans('Current PHP version satisfies the update requirement.'), [
            'php_version' => PHP_VERSION,
            'requirement' => $phpRequirement,
        ]);
    }

    /**
     * @param array<int, array{key: string, status: string, message: string, details?: array<string, mixed>}> $checks
     * @param string[]                                                                                        $errors
     * @param string[]                                                                                        $warnings
     */
    private function checkPackagePath(?string $packagePath, array &$checks, array &$errors, array &$warnings): void
    {
        if (null === $packagePath || '' === trim($packagePath)) {
            $message = $this->translator->trans('No local package path was provided. Downloaded packages can only be checked after download.');
            $warnings[] = $message;
            $this->addCheck($checks, 'package_path', 'warning', $message);

            return;
        }

        if (!is_file($packagePath) || !is_readable($packagePath)) {
            $message = \sprintf($this->translator->trans('Local update package is not readable: %s'), $packagePath);
            $errors[] = $message;
            $this->addCheck($checks, 'package_path', 'failed', $message, [
                'path' => $packagePath,
            ]);

            return;
        }

        if ('zip' !== strtolower(pathinfo($packagePath, PATHINFO_EXTENSION))) {
            $message = $this->translator->trans('Local update package must be a ZIP archive.');
            $errors[] = $message;
            $this->addCheck($checks, 'package_path', 'failed', $message, [
                'path' => $packagePath,
            ]);

            return;
        }

        $this->addCheck($checks, 'package_path', 'passed', $this->translator->trans('Local update package is readable.'), [
            'path' => $packagePath,
            'size_bytes' => filesize($packagePath) ?: null,
        ]);
    }

    /**
     * @param array<int, array{key: string, status: string, message: string, details?: array<string, mixed>}> $checks
     * @param string[]                                                                                        $errors
     * @param string[]                                                                                        $warnings
     */
    private function checkVersionDirection(UpdateManifest $manifest, array &$checks, array &$errors, array &$warnings): void
    {
        $installedVersion = $this->getInstalledVersion();
        $targetVersion = $manifest->getVersion();

        if ('unknown' === $installedVersion) {
            $message = $this->translator->trans('Installed Chamilo version could not be detected automatically. Version direction cannot be checked.');
            $warnings[] = $message;
            $this->addCheck($checks, 'version_direction', 'warning', $message, [
                'installed_version' => $installedVersion,
                'target_version' => $targetVersion,
            ]);

            return;
        }

        if (!$this->isComparableVersion($installedVersion) || !$this->isComparableVersion($targetVersion)) {
            $message = $this->translator->trans('Installed or target version is not in a comparable semantic version format.');
            $warnings[] = $message;
            $this->addCheck($checks, 'version_direction', 'warning', $message, [
                'installed_version' => $installedVersion,
                'target_version' => $targetVersion,
            ]);

            return;
        }

        $compare = version_compare($targetVersion, $installedVersion);

        if ($compare < 0) {
            $message = $this->translator->trans('Target version is lower than the installed version. Downgrades are not allowed by default.');
            $errors[] = $message;
            $this->addCheck($checks, 'version_direction', 'failed', $message, [
                'installed_version' => $installedVersion,
                'target_version' => $targetVersion,
            ]);

            return;
        }

        if (0 === $compare) {
            $message = $this->translator->trans('Target version matches the installed version.');
            $warnings[] = $message;
            $this->addCheck($checks, 'version_direction', 'warning', $message, [
                'installed_version' => $installedVersion,
                'target_version' => $targetVersion,
            ]);

            return;
        }

        $this->addCheck($checks, 'version_direction', 'passed', $this->translator->trans('Target version is newer than the installed version.'), [
            'installed_version' => $installedVersion,
            'target_version' => $targetVersion,
        ]);
    }

    /**
     * @param array<int, array{key: string, status: string, message: string, details?: array<string, mixed>}> $checks
     * @param string[]                                                                                        $warnings
     */
    private function checkGitWorkingTree(string $projectDir, array &$checks, array &$warnings): void
    {
        if (!$this->hasGitMetadata($projectDir)) {
            $this->addCheck($checks, 'git_working_tree', 'passed', $this->translator->trans('Project is not a Git checkout or .git is not present.'));

            return;
        }

        $gitInstallationWarning = $this->translator->trans('This update system is meant for installations without Git support. We have detected that the local system uses Git. Proceeding with the update might result in broken Git history. For systems with Git support, we recommend using the Git procedure detailed in CONTRIBUTING.md in the web root.');
        $warnings[] = $gitInstallationWarning;

        if (!\function_exists('exec')) {
            $this->addCheck($checks, 'git_working_tree', 'warning', $gitInstallationWarning, [
                'inspection_status' => 'unavailable',
                'reason' => 'exec_disabled',
            ]);

            return;
        }

        $output = [];
        $exitCode = 0;
        exec('git -C '.escapeshellarg($projectDir).' status --porcelain 2>&1', $output, $exitCode);

        if (0 !== $exitCode) {
            $this->addCheck($checks, 'git_working_tree', 'warning', $gitInstallationWarning, [
                'inspection_status' => 'unavailable',
                'exit_code' => $exitCode,
                'output' => $output,
            ]);

            return;
        }

        if ([] !== $output) {
            $this->addCheck(
                $checks,
                'git_working_tree',
                'warning',
                $gitInstallationWarning.' '.$this->translator->trans('Local Git changes were also detected.'),
                [
                    'inspection_status' => 'completed',
                    'working_tree_clean' => false,
                    'changed_entries' => \count($output),
                ]
            );

            return;
        }

        $this->addCheck($checks, 'git_working_tree', 'warning', $gitInstallationWarning, [
            'inspection_status' => 'completed',
            'working_tree_clean' => true,
        ]);
    }

    /**
     * @param array<int, array{key: string, status: string, message: string, details?: array<string, mixed>}> $checks
     * @param string[]                                                                                        $warnings
     */
    private function checkProjectMetadata(string $projectDir, array &$checks, array &$warnings): void
    {
        $missing = [];

        foreach (['composer.json', 'composer.lock', 'package.json', 'yarn.lock'] as $fileName) {
            if (!is_file($projectDir.'/'.$fileName)) {
                $missing[] = $fileName;
            }
        }

        if ([] !== $missing) {
            $message = $this->translator->trans('Some project metadata files are missing. Later update stages may require manual dependency checks.');
            $warnings[] = $message;
            $this->addCheck($checks, 'project_metadata', 'warning', $message, [
                'missing' => $missing,
            ]);

            return;
        }

        $this->addCheck($checks, 'project_metadata', 'passed', $this->translator->trans('Composer and Yarn metadata files are present.'));
    }

    private function findExistingDiskPath(string $updateDirectory, string $projectDir): string
    {
        foreach ([$updateDirectory, \dirname($updateDirectory), $projectDir.'/var', $projectDir] as $path) {
            if (is_dir($path)) {
                return $path;
            }
        }

        return $projectDir;
    }

    private function getProjectDir(): string
    {
        return rtrim($this->kernel->getProjectDir(), '/');
    }

    private function getInstalledVersion(): string
    {
        return $this->installedVersionProvider->getInstalledVersion();
    }

    private function getInstalledVersionFromLegacyConfiguration(): ?string
    {
        if (!\function_exists('api_get_version')) {
            return null;
        }

        try {
            $version = api_get_version();

            if (\is_string($version) && '' !== trim($version)) {
                return $version;
            }
        } catch (Throwable) {
        }

        return null;
    }

    private function getInstalledVersionFromComposerMetadata(): ?string
    {
        try {
            $version = InstalledVersions::getPrettyVersion('chamilo/chamilo-lms');

            if (\is_string($version) && '' !== trim($version)) {
                return $version;
            }
        } catch (Throwable) {
        }

        $composerJsonPath = $this->getProjectDir().'/composer.json';

        if (!is_file($composerJsonPath) || !is_readable($composerJsonPath)) {
            return null;
        }

        $composerJson = file_get_contents($composerJsonPath);

        if (false === $composerJson) {
            return null;
        }

        $decoded = json_decode($composerJson, true);

        if (!\is_array($decoded) || !isset($decoded['version']) || !\is_string($decoded['version'])) {
            return null;
        }

        return $decoded['version'];
    }

    private function getInstalledVersionFromGitTag(string $projectDir): ?string
    {
        if (!$this->hasGitMetadata($projectDir) || !\function_exists('exec')) {
            return null;
        }

        $output = [];
        $exitCode = 0;
        exec('git -C '.escapeshellarg($projectDir).' describe --tags --abbrev=0 2>&1', $output, $exitCode);

        if (0 !== $exitCode || [] === $output) {
            return null;
        }

        return trim((string) $output[0]);
    }

    private function hasGitMetadata(string $projectDir): bool
    {
        $gitMetadataPath = rtrim($projectDir, '/').'/.git';

        return is_dir($gitMetadataPath) || is_file($gitMetadataPath);
    }

    private function normalizeVersion(string $version): ?string
    {
        $version = trim($version);

        if ('' === $version) {
            return null;
        }

        if (1 === preg_match('/v?(\d+(?:\.\d+){1,3}(?:[-+][A-Za-z0-9.-]+)?)/', $version, $matches)) {
            return $matches[1];
        }

        return null;
    }

    private function isComparableVersion(string $version): bool
    {
        return $this->installedVersionProvider->isComparableVersion($version);
    }

    private function matchesVersionRequirement(string $version, string $requirement): ?bool
    {
        $tokens = preg_split('/[\s,]+/', trim($requirement), -1, PREG_SPLIT_NO_EMPTY);

        if (false === $tokens || [] === $tokens) {
            return null;
        }

        foreach ($tokens as $token) {
            $matches = $this->matchesVersionConstraint($version, $token);

            if (null === $matches) {
                return null;
            }

            if (!$matches) {
                return false;
            }
        }

        return true;
    }

    private function matchesVersionConstraint(string $version, string $constraint): ?bool
    {
        if (1 === preg_match('/^(>=|>|<=|<|==|=)([0-9][A-Za-z0-9.+-]*)$/', $constraint, $matches)) {
            $operator = '=' === $matches[1] ? '==' : $matches[1];

            return version_compare($version, $matches[2], $operator);
        }

        if (1 === preg_match('/^\^([0-9]+)(?:\.([0-9]+))?(?:\.([0-9]+))?$/', $constraint, $matches)) {
            $major = (int) $matches[1];
            $minor = isset($matches[2]) ? (int) $matches[2] : 0;
            $patch = isset($matches[3]) ? (int) $matches[3] : 0;
            $lowerBound = $major.'.'.$minor.'.'.$patch;
            $upperBound = ($major + 1).'.0.0';

            return version_compare($version, $lowerBound, '>=') && version_compare($version, $upperBound, '<');
        }

        if (1 === preg_match('/^[0-9][A-Za-z0-9.+-]*$/', $constraint)) {
            return version_compare($version, $constraint, '==');
        }

        return null;
    }

    /**
     * @param array<int, array{key: string, status: string, message: string, details?: array<string, mixed>}> $checks
     * @param array<string, mixed>                                                                            $details
     */
    private function addCheck(array &$checks, string $key, string $status, string $message, array $details = []): void
    {
        $check = [
            'key' => $key,
            'status' => $status,
            'message' => $message,
        ];

        if ([] !== $details) {
            $check['details'] = $details;
        }

        $checks[] = $check;
    }
}
