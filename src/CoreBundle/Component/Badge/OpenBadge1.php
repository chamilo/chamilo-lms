<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Component\Badge;

use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelUser;

/**
 * Open Badges 1.1 hosted documents. The existing v2 URLs remain authoritative for v2.
 */
final class OpenBadge1
{
    private const string CONTEXT = 'https://w3id.org/openbadges/v1';

    public static function assertionUrl(SkillRelUser $issue): string
    {
        return OpenBadge2::assertionUrl($issue).'&version=1';
    }

    public static function issuer(): array
    {
        $issuer = OpenBadge2::issuer();
        $issuer['@context'] = self::CONTEXT;
        $issuer['id'] .= '?version=1';
        $issuer['type'] = 'Issuer';

        return $issuer;
    }

    public static function badge(Skill $skill): array
    {
        $badge = OpenBadge2::badge($skill);
        $badge['@context'] = self::CONTEXT;
        $badge['id'] .= '&version=1';
        $badge['criteria'] = $badge['id'].'&criteria=1';
        $badge['issuer'] = self::issuer()['id'];

        return $badge;
    }

    public static function assertion(SkillRelUser $issue): array
    {
        $assertion = OpenBadge2::assertion($issue);
        if (!empty($assertion['revoked'])) {
            return ['revoked' => true];
        }
        $url = self::assertionUrl($issue);

        return [
            '@context' => self::CONTEXT,
            'id' => $url,
            'type' => 'Assertion',
            'uid' => (string) $issue->getId(),
            'recipient' => $assertion['recipient'],
            'badge' => self::badge($issue->getSkill())['id'],
            'verify' => ['type' => 'hosted', 'url' => $url],
            'issuedOn' => $assertion['issuedOn'],
        ];
    }
}
