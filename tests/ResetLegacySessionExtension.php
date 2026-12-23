<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests;

use Chamilo\CoreBundle\Framework\Container;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Undoes the global state that a test leaves changed for the later ones.
 *
 * Container::getSession() prefers the static session over the one of the request, so a session
 * set by a test would leak into every later test.
 *
 * mPDF leaves the internal encoding of mbstring in Windows-1252, which breaks mb_strtolower() on accents in later tests.
 *
 * global.inc.php loads .env again without .env.test. In CI, where .env is a copy of .env.dist, APP_INSTALLED is then the
 * "{{APP_INSTALLED}}" placeholder and the listeners take the platform as not installed.
 */
final class ResetLegacySessionExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $names = array_flip(explode(',', (string) ($_SERVER['SYMFONY_DOTENV_VARS'] ?? '')));

        $facade->registerSubscriber(new class(array_intersect_key($_ENV, $names), array_intersect_key($_SERVER, $names)) implements FinishedSubscriber {
            public function __construct(
                private readonly array $env,
                private readonly array $server,
            ) {}

            public function notify(Finished $event): void
            {
                Container::$session = null;
                mb_internal_encoding('UTF-8');
                $_ENV = array_replace($_ENV, $this->env);
                $_SERVER = array_replace($_SERVER, $this->server);
            }
        });
    }
}
