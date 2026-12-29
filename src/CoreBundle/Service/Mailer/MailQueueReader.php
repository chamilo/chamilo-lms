<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Mailer;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;

/**
 * Reads the e-mails that the mail server could not deliver.
 *
 * It needs a cron task that copies the queue of the mail server into the mail/ folder of the cache of Chamilo: the list
 * in the "mailq" file, and the log of each e-mail in a file with its code. With Exim, for example:
 * 0,30 * * * * root cp /var/log/exim4/mainlog /var/www/chamilo/var/cache/mail/mailq
 */
final readonly class MailQueueReader
{
    public function __construct(
        #[Autowire('%kernel.cache_dir%')]
        private string $cacheDir,
    ) {}

    /**
     * @return list<array{code?: string, reason?: string, time?: string, mail?: string}> the last ones first
     */
    public function getErrors(): array
    {
        $directory = $this->cacheDir.'/mail/';
        $errors = [];
        $error = [];
        foreach ($this->readLines($directory.'mailq') as $line) {
            // The code is something like 1WBumL-0002xg-FF.
            if (preg_match('/\s(\w+-\w+-\w+)\s</', $line, $matches)) {
                $error['code'] = $matches[1];
                $detail = $this->readLines($directory.$matches[1])[1] ?? '';
                if (preg_match('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\s(.*)/', $detail, $reason)) {
                    $error['reason'] = $reason[1];
                }
            }

            if (preg_match('/^\s?(\d+)(\D+)\s+(.*)$/', $line, $matches)) {
                $error['time'] = trim($matches[1].$matches[2]);
            } elseif (preg_match('/^\s+(\S+@\S+)\s*$/', $line, $matches)) {
                $error['mail'] = $matches[1];
                $errors[] = $error;
                $error = [];
            }
        }
        if ([] !== $error) {
            $errors[] = $error;
        }

        return array_reverse($errors);
    }

    /**
     * @return list<string>
     */
    private function readLines(string $path): array
    {
        return is_file($path) && is_readable($path)
            ? (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [])
            : [];
    }
}
