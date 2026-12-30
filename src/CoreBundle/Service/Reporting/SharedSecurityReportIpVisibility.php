<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Reporting;

use Chamilo\CoreBundle\Helpers\SettingsManagerHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;

/** Historical security records cannot be attributed to a single access URL. */
final readonly class SharedSecurityReportIpVisibility
{
    public function __construct(
        private SettingsManager $settingsManager,
        private AccessUrlRepository $urls,
        private SettingsManagerHelper $overrides,
    ) {}

    public function isHidden(): bool
    {
        $urls = $this->urls->findAll();
        if ([] === $urls) {
            return true;
        }
        // Do not change the request's current settings context. Read each portal's effective
        // settings (including inherited and locked values) on a separate manager instance.
        foreach ($urls as $url) {
            $settings = clone $this->settingsManager;
            $settings->setUrl($url);
            $value = $this->overrides->getOverride('tracking.hide_ip_address', $url);
            if (null === $value) {
                $tracking = $settings->load('tracking', 'hide_ip_address');
                $value = $tracking->has('hide_ip_address') ? $tracking->get('hide_ip_address') : null;
            }
            if ('false' !== $value && false !== $value) {
                return true;
            }
        }

        return false;
    }
}
