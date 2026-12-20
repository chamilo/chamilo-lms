<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Transformer\Property;

use Chamilo\CourseBundle\Entity\CLpItem;

/**
 * Class LoadedScormScoLookup.
 *
 * Finds the learning path item created by the SCORM importer for a Moodle sco: the importer builds the items
 * from the manifest, whose item identifier is the identifier of the Moodle sco (mdl_scorm_scoes.identifier)
 * and is stored as the ref of the item.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Transformer\Property
 */
class LoadedScormScoLookup extends LoadedScormLookup
{
    /**
     * @param array $data The Moodle scorm id, then the identifier of the sco
     *
     * @throws \Exception
     *
     * @return int
     */
    public function transform(array $data)
    {
        $data = array_values($data);
        $scormId = $data[0];
        $identifier = (string) $data[1];

        $lpId = $this->findLpId($scormId);

        if (empty($lpId)) {
            throw new \Exception("Learning path SCORM ($scormId) not found searching item $identifier");
        }

        $item = \Database::getManager()
            ->createQuery(
                'SELECT i.iid
                    FROM '.CLpItem::class.' i
                    WHERE i.lp = :lpId AND i.ref = :ref AND i.itemType != :root'
            )
            ->setParameter('lpId', (int) $lpId)
            ->setParameter('ref', $identifier)
            ->setParameter('root', 'root')
            ->setMaxResults(1)
            ->getOneOrNullResult()
        ;

        if (empty($item)) {
            throw new \Exception("Item $identifier of the SCORM $scormId not found in the learning path $lpId");
        }

        return (int) $item['iid'];
    }

    /**
     * @param int $scormId The id of the Moodle scorm
     *
     * @return int The id of the learning path the scorm was loaded as, 0 if it was not
     */
    protected function findLpId($scormId)
    {
        return parent::transform([$scormId]);
    }
}
