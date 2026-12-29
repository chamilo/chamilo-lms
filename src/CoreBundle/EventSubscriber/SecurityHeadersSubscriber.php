<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\EventSubscriber;

use Chamilo\CoreBundle\Helpers\SettingsManagerHelper;
use Chamilo\CoreBundle\Security\ContentSecurityPolicy;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Throwable;

/**
 * Sends the response headers configured in the security settings. Content-Security-Policy has its own
 * subscriber. Legacy pages get the same headers from global.inc.php.
 */
final readonly class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    private const array HEADERS = [
        'security_x_frame_options' => 'X-Frame-Options',
        'security_x_content_type_options' => 'X-Content-Type-Options',
        'security_referrer_policy' => 'Referrer-Policy',
        'security_xss_protection' => 'X-XSS-Protection',
        'security_strict_transport' => 'Strict-Transport-Security',
    ];

    private const string SHIPPED_STRICT_TRANSPORT = 'max-age=31536000; includeSubDomains';

    public function __construct(
        private SettingsManager $settingsManager,
        private SettingsManagerHelper $settingsManagerHelper,
    ) {}

    public static function getSubscribedEvents(): array
    {
        // Before the intrusion detection subscriber, which only fills in the headers still missing.
        return [KernelEvents::RESPONSE => ['onResponse', 10]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $headers = $event->getResponse()->headers;
        foreach ($this->getHeaders($event->getRequest()) as $name => $value) {
            if (!$headers->has($name)) {
                $headers->set($name, $value);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(Request $request): array
    {
        try {
            $settings = $this->settingsManager->load('security');
            $values = [];
            foreach (array_keys(self::HEADERS) as $variable) {
                $values[$variable] = $this->settingsManagerHelper->getOverride('security.'.$variable)
                    ?? ($settings->has($variable) ? $settings->get($variable) : null);
            }
        } catch (Throwable) {
            // Not installed or no database: the page itself must still be answered.
            return [];
        }

        $headers = [];
        foreach (self::HEADERS as $variable => $name) {
            // The shipped Strict-Transport-Security value starts with the header name.
            $value = trim((string) preg_replace('/^\s*'.$name.'\s*:/i', '', (string) $values[$variable]));
            if ('' === $value || !ContentSecurityPolicy::isValidHeaderValue($value)) {
                continue;
            }

            if ('Strict-Transport-Security' === $name) {
                if (!$request->isSecure()) {
                    continue;
                }
                // The untouched default must not bind other subdomains nobody chose to cover.
                if (self::SHIPPED_STRICT_TRANSPORT === $value) {
                    $value = 'max-age=31536000';
                }
            }

            $headers[$name] = $value;
        }

        return $headers;
    }
}
