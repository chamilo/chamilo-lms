<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

/*
 * Build the official Chamilo release ZIP from a committed Git revision.
 * The working tree, including local configuration and untracked files, is never packaged.
 */

if ('cli' !== \PHP_SAPI) {
    exit(1);
}

function releaseRun(array $command, string $cwd, array $env = [], bool $capture = false): string
{
    $descriptors = [0 => \STDIN, 1 => $capture ? ['pipe', 'w'] : \STDOUT, 2 => \STDERR];
    $process = proc_open($command, $descriptors, $pipes, $cwd, [] === $env ? null : $env);

    if (!is_resource($process)) {
        throw new RuntimeException('Could not start '.$command[0]);
    }

    $output = '';
    if ($capture) {
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
    }

    $status = proc_close($process);
    if (0 !== $status) {
        throw new RuntimeException('Command failed ('.$status.'): '.$command[0].' '.($command[1] ?? ''));
    }

    return $output;
}

function releaseFiles(string $root, string $directory = ''): Generator
{
    $path = '' === $directory ? $root : $root.'/'.$directory;
    if (is_link($path)) {
        throw new RuntimeException('Symbolic links are not supported in release packages: '.$directory);
    }
    if (!is_dir($path)) {
        throw new RuntimeException('Missing directory: '.$directory);
    }

    $entries = scandir($path);
    if (false === $entries) {
        throw new RuntimeException('Could not read directory: '.$directory);
    }

    foreach ($entries as $entry) {
        if ('.' === $entry || '..' === $entry) {
            continue;
        }

        $relative = '' === $directory ? $entry : $directory.'/'.$entry;
        if ('node_modules' === $entry && is_dir($root.'/'.$relative)) {
            continue;
        }
        if (in_array($relative, ['tests', '.github', '.git', '.claude', '.agents'], true)) {
            continue;
        }

        $full = $root.'/'.$relative;
        if (is_link($full)) {
            throw new RuntimeException('Symbolic links are not supported in release packages: '.$relative);
        }
        if (is_dir($full)) {
            yield from releaseFiles($root, $relative);
        } elseif (is_file($full)) {
            yield $relative;
        } else {
            throw new RuntimeException('Unsupported file type: '.$relative);
        }
    }
}

function releaseRemove(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);

        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ('.' !== $entry && '..' !== $entry) {
            releaseRemove($path.'/'.$entry);
        }
    }
    rmdir($path);
}

function releaseJson(string $path): array
{
    $content = file_get_contents($path);
    if (false === $content) {
        throw new RuntimeException('Could not read '.basename($path));
    }

    return json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
}

$temporary = null;
$pendingOutput = null;

try {
    $usage = "Usage: php tests/scripts/packaging/build-release-zip.php [git-ref [output-directory]]\n"
        ."Builds the committed revision (default: HEAD). The ZIP is written to the parent of the repository by default.\n";

    if (in_array($argv[1] ?? '', ['-h', '--help'], true)) {
        echo $usage;

        exit(0);
    }
    if (count($argv) > 3) {
        fwrite(\STDERR, $usage);

        exit(1);
    }

    foreach (['git', 'tar', 'composer', 'node', 'mktemp'] as $tool) {
        $found = false;
        foreach (explode(\PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if (is_file($dir.'/'.$tool) && is_executable($dir.'/'.$tool)) {
                $found = true;

                break;
            }
        }
        if (!$found) {
            throw new RuntimeException('Required command not found: '.$tool);
        }
    }
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('The PHP zip extension is required.');
    }

    umask(0022);
    $repository = realpath(__DIR__.'/../../..');
    $ref = $argv[1] ?? 'HEAD';
    $outputDirectory = realpath($argv[2] ?? dirname($repository));
    if (false === $outputDirectory || !is_dir($outputDirectory) || !is_writable($outputDirectory)) {
        throw new RuntimeException('The output directory must exist and be writable.');
    }

    $commit = trim(releaseRun(['git', 'rev-parse', '--verify', '--end-of-options', $ref.'^{commit}'], $repository, [], true));
    if ('' !== trim(releaseRun(['git', 'status', '--porcelain', '--untracked-files=no'], $repository, [], true))) {
        fwrite(\STDERR, "Note: local changes to tracked files are ignored; building committed revision {$commit}.\n");
    }

    $temporary = trim(releaseRun(['mktemp', '-d', '-t', 'chamilo-release-XXXXXXXXXX'], $repository, [], true));
    $source = $temporary.'/source';
    mkdir($source, 0755);
    mkdir($temporary.'/archive', 0755);

    echo "Building Chamilo from commit {$commit}\n";
    releaseRun(['git', 'archive', '--format=tar', '--output='.$temporary.'/source.tar', $commit], $repository);
    releaseRun(['tar', '-xf', $temporary.'/source.tar', '-C', $source], $repository);
    unlink($temporary.'/source.tar');

    $version = (require $source.'/version.php')['new_version'] ?? '';
    if (!is_string($version) || 1 !== preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[A-Za-z0-9]+(?:[.-][A-Za-z0-9]+)*)?\z/', $version)) {
        throw new RuntimeException('Invalid release version in version.php.');
    }

    $output = $outputDirectory.'/chamilo-'.$version.'.zip';
    if (file_exists($output) || is_link($output)) {
        throw new RuntimeException('Refusing to overwrite existing file: '.$output);
    }

    // Only exported source files and known build outputs enter the ZIP.
    // Generated environment files, caches and logs therefore stay out.
    $files = [];
    foreach (releaseFiles($source) as $file) {
        $files[$file] = true;
    }

    $env = getenv();
    $env['APP_ENV'] = 'prod';
    $env['APP_DEBUG'] = '0';
    unset($env['COMPOSER_NO_DEV'], $env['NODE_ENV']);
    $env['COMPOSER'] = 'composer.json';

    $locks = [];
    foreach (['composer.json', 'composer.lock', 'yarn.lock'] as $file) {
        $locks[$file] = hash_file('sha256', $source.'/'.$file);
    }

    releaseRun([
        'composer', 'install', '--no-dev', '--optimize-autoloader', '--no-interaction', '--prefer-dist',
    ], $source, $env);

    $yarnConfig = (string) file_get_contents($source.'/.yarnrc.yml');
    if (1 !== preg_match('/^yarnPath:\s*(\.yarn\/releases\/yarn-[A-Za-z0-9.-]+\.cjs)\s*$/m', $yarnConfig, $match)) {
        throw new RuntimeException('Could not find the pinned Yarn release in .yarnrc.yml.');
    }
    $yarn = ['node', $source.'/'.$match[1]];
    releaseRun([...$yarn, 'install', '--immutable'], $source, $env);

    $frontendEnv = $env;
    $frontendEnv['NODE_ENV'] = 'production';
    if (!str_contains($frontendEnv['NODE_OPTIONS'] ?? '', '--max-old-space-size')) {
        $frontendEnv['NODE_OPTIONS'] = trim(($frontendEnv['NODE_OPTIONS'] ?? '').' --max-old-space-size=4096');
    }
    releaseRun([...$yarn, 'run', 'encore', 'production'], $source, $frontendEnv);

    releaseRun([\PHP_BINARY, '-d', 'memory_limit=-1', 'bin/console', 'cache:clear', '--env=prod', '--no-interaction'], $source, $env);

    foreach ($locks as $file => $hash) {
        if ($hash !== hash_file('sha256', $source.'/'.$file)) {
            throw new RuntimeException('The build modified '.$file);
        }
    }

    foreach (['vendor/autoload.php', 'public/build/entrypoints.json', 'public/build/manifest.json'] as $required) {
        if (!is_file($source.'/'.$required)) {
            throw new RuntimeException('Missing build output: '.$required);
        }
    }

    $installed = releaseJson($source.'/vendor/composer/installed.json');
    if (false !== ($installed['dev'] ?? null)) {
        throw new RuntimeException('Composer did not install a production-only dependency set.');
    }
    $installedNames = array_column($installed['packages'] ?? [], 'name');
    $lock = releaseJson($source.'/composer.lock');
    $devNames = array_column($lock['packages-dev'] ?? [], 'name');
    $unexpected = array_intersect($installedNames, $devNames);
    foreach ($devNames as $name) {
        if (file_exists($source.'/vendor/'.$name) || is_link($source.'/vendor/'.$name)) {
            $unexpected[] = $name;
        }
    }
    if ([] !== $unexpected) {
        throw new RuntimeException('Development dependencies remain: '.implode(', ', array_unique($unexpected)));
    }

    foreach (['vendor', 'public/build', 'public/bundles'] as $directory) {
        foreach (releaseFiles($source, $directory) as $file) {
            $files[$file] = true;
        }
    }
    ksort($files, \SORT_STRING);

    $zip = new ZipArchive();
    $temporaryZip = $temporary.'/archive/release.zip';
    if (true !== $zip->open($temporaryZip, ZipArchive::CREATE | ZipArchive::EXCL)) {
        throw new RuntimeException('Could not create the ZIP archive.');
    }

    $directories = [];
    $timestamp = (int) trim(releaseRun(['git', 'show', '-s', '--format=%ct', $commit], $repository, [], true));
    foreach (array_keys($files) as $file) {
        // Composer pre-install scripts may remove obsolete tracked files.
        if (!file_exists($source.'/'.$file) && !is_link($source.'/'.$file)) {
            continue;
        }
        if (is_link($source.'/'.$file)) {
            throw new RuntimeException('Symbolic links are not supported in release packages: '.$file);
        }

        $parts = explode('/', $file);
        array_pop($parts);
        $directory = '';
        foreach ($parts as $part) {
            $directory .= $part.'/';
            if (!isset($directories[$directory])) {
                if (!$zip->addEmptyDir(rtrim($directory, '/'))) {
                    throw new RuntimeException('Could not add directory: '.$directory);
                }
                $zip->setExternalAttributesName($directory, ZipArchive::OPSYS_UNIX, 0040755 << 16);
                $zip->setMtimeName($directory, $timestamp);
                $directories[$directory] = true;
            }
        }

        if (!$zip->addFile($source.'/'.$file, $file)) {
            throw new RuntimeException('Could not add file: '.$file);
        }
        $mode = (fileperms($source.'/'.$file) & 0111) ? 0100755 : 0100644;
        $zip->setExternalAttributesName($file, ZipArchive::OPSYS_UNIX, $mode << 16);
        $zip->setMtimeName($file, $timestamp);
    }

    if (!$zip->close()) {
        throw new RuntimeException('Could not finish writing the ZIP archive.');
    }

    $pendingOutput = tempnam($outputDirectory, '.chamilo-release-');
    if (false === $pendingOutput || !copy($temporaryZip, $pendingOutput) || !chmod($pendingOutput, 0644)) {
        throw new RuntimeException('Could not write to the output directory.');
    }
    // A hard link publishes the completed archive without replacing an existing file.
    if (!link($pendingOutput, $output)) {
        throw new RuntimeException('Could not publish the release archive: '.$output);
    }

    echo "Release package: {$output}\n";
    echo 'SHA-256: '.hash_file('sha256', $output)."\n";
    $exitCode = 0;
} catch (Throwable $e) {
    fwrite(\STDERR, 'Error: '.$e->getMessage()."\n");
    $exitCode = 1;
} finally {
    if (is_string($pendingOutput) && file_exists($pendingOutput)) {
        unlink($pendingOutput);
    }
    if (is_string($temporary) && '' !== $temporary) {
        releaseRemove($temporary);
    }
}

exit($exitCode);
