<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\MigrationMoodle\Loader;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Service\LearningPath\ScormPackageImporter;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\PluginBundle\MigrationMoodle\Interfaces\LoaderInterface;
use Chamilo\PluginBundle\MigrationMoodle\Traits\FileFinderTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Class CourseModulesScormLoader.
 *
 * Stores the package of a Moodle SCORM like an uploaded SCORM is stored: through ScormPackageImporter, which
 * validates the ZIP, creates the scorm Asset, extracts the files into it, creates the learning path and its items
 * from the manifest, and registers the ZIP as a document of the learning path.
 *
 * @package Chamilo\PluginBundle\MigrationMoodle\Loader
 */
class CourseModulesScormLoader implements LoaderInterface
{
    use FileFinderTrait;

    /**
     * {@inheritdoc}
     */
    public function load(array $incomingData)
    {
        $em = \Database::getManager();
        $course = $em->find(Course::class, (int) $incomingData['c_id']);

        if (!$course) {
            throw new \Exception("Course ({$incomingData['c_id']}) not found.");
        }

        if (empty($incomingData['contenthash'])) {
            throw new \Exception("The SCORM \"{$incomingData['name']}\" has no package file in Moodle.");
        }

        $moodleFilePath = $this->findFilePath($incomingData['contenthash']);

        $packageName = trim((string) ($incomingData['package_name'] ?? ''));
        if ('' === $packageName) {
            $packageName = $incomingData['name'];
        }
        if ('zip' !== strtolower(pathinfo($packageName, PATHINFO_EXTENSION))) {
            $packageName .= '.zip';
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'moodle_scorm_');
        if (false === $tempPath || !copy($moodleFilePath, $tempPath)) {
            throw new \Exception("The SCORM package of \"{$incomingData['name']}\" could not be copied.");
        }

        // The importer removes its own copies; this one is ours (test mode true: it was not uploaded by HTTP).
        $package = new UploadedFile($tempPath, $packageName, 'application/zip', null, true);

        // Registering the ZIP as a document reads the session (api_get_session_id()): the CLI has none.
        try {
            Container::getSession();
        } catch (\Throwable) {
            Container::setSession(new Session(new MockArraySessionStorage()));
        }

        $tokenStorage = Container::$container->get('security.token_storage');
        $previousToken = $tokenStorage->getToken();

        try {
            // The CLI has no logged in user and the importer takes the creator from the security token:
            // the admin (id 1) is the creator, like the former item_property rows.
            if (!$previousToken?->getUser() instanceof User) {
                $admin = $em->find(User::class, 1);
                $tokenStorage->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
            }

            $created = Container::$container->get(ScormPackageImporter::class)->import(
                $package,
                $course,
                null,
                null,
                100 == $incomingData['use_max_score'],
                'local',
                '',
                false,
                true
            );
        } finally {
            $tokenStorage->setToken($previousToken);

            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }

        if (empty($created)) {
            throw new \Exception("The SCORM package of \"{$incomingData['name']}\" has no organization to import.");
        }

        // A Moodle SCORM has one organization: the first learning path is the one the later lookups map to.
        $lpId = (int) $created[0]['id'];

        // Moodle side metadata that the importer does not know.
        $lp = $em->find(CLp::class, $lpId);
        $lp
            ->setTitle($incomingData['name'])
            ->setHideTocFrame((bool) ($incomingData['hide_toc_frame'] ?? false))
            ->setCreatedOn($incomingData['created_on'] ?: new \DateTime())
            ->setModifiedOn($incomingData['modified_on'] ?: new \DateTime())
            ->setPublishedOn($incomingData['publicated_on'] ?: null)
        ;
        Container::getLpRepository()->update($lp);

        return $lpId;
    }
}
