<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\SettingsCurrent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class SettingsCurrentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SettingsCurrent::class);
    }

    public function update(SettingsCurrent $setting): void
    {
        $this->getEntityManager()->persist($setting);
        $this->getEntityManager()->flush();
    }

    /**
     * Switches off the checkbox and radio rows of a setting for one URL, before the submitted values switch the
     * checked ones back on (admin/settings.php).
     */
    public function resetCheckboxAndRadioValues(string $variable, int $accessUrlId): void
    {
        $key = \Database::escape_string($variable);
        $sql = "UPDATE settings
                    SET selected_value = 'false'
                    WHERE
                        variable = '".$key."' AND
                        access_url = ".$accessUrlId." AND
                        type IN ('checkbox', 'radio')";
        \Database::query($sql);
    }

    /**
     * Subkeys of every row of a setting, all URLs together (admin/settings.php).
     *
     * @return array<int, string|null>
     */
    public function findSubkeysByVariable(string $variable): array
    {
        $sql = "SELECT subkey FROM settings
                        WHERE variable = '$variable'";
        $res = \Database::query($sql);
        $subkeys = [];
        while ($row = \Database::fetch_array($res)) {
            $subkeys[] = $row['subkey'];
        }

        return $subkeys;
    }
}
