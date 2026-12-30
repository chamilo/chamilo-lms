<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * A CStudio project belongs to the course of its learning path: only the teachers of that course, and the coaches
 * of the session it is linked to, may write in its published pages.
 */
final class CStudioPageEditAccessTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new HttpSession(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/plugin/CStudio/ajax/ajax.upltorender.php');
        $request->setSession($session);
        Container::setRequest($request);

        require_once api_get_path(SYS_PLUGIN_PATH).'CStudio/0_dal/dal.vdatabase.php';

        require_once api_get_path(SYS_PLUGIN_PATH).'CStudio/0_dal/dal.save.php';

        // The plugin creates its table when it is installed. A temporary one does not commit the test transaction.
        $this->getEntityManager()->getConnection()->executeStatement(
            'CREATE TEMPORARY TABLE plugin_oel_tools_teachdoc (id INT PRIMARY KEY, id_parent INT, lp_id INT)'
        );
    }

    protected function tearDown(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DROP TEMPORARY TABLE IF EXISTS plugin_oel_tools_teachdoc'
        );

        parent::tearDown();
    }

    public function testOnlyTheTeachersOfTheCourseOfTheProjectMayEditItsPages(): void
    {
        $suffix = uniqid();
        $teacher = $this->createUser('cs_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $otherTeacher = $this->createUser('cs_other_'.$suffix, '', '', 'ROLE_TEACHER');
        $learner = $this->createUser('cs_learner_'.$suffix);

        $course = $this->createCourse('CStudio own '.$suffix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        $this->createCourse('CStudio other '.$suffix)->addUserAsTeacher($otherTeacher);
        $this->getEntityManager()->flush();

        $lp = (new CLp())
            ->setLpType(CLp::LP_TYPE)
            ->setTitle('CStudio project')
            ->setCreator($this->getUser('admin'))
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $this->createProject($lp);

        // 1 is the project, 2 is one of its pages, 3 does not exist.
        $this->assertSame([true, true, false], $this->editablePages($teacher));
        $this->assertSame([false, false, false], $this->editablePages($otherTeacher));
        $this->assertSame([false, false, false], $this->editablePages($learner));
    }

    public function testTheCoachesOfTheSessionOfTheProjectMayEditItsPages(): void
    {
        $suffix = uniqid();
        $coach = $this->createUser('cs_coach_'.$suffix, '', '', 'ROLE_TEACHER');
        $otherCoach = $this->createUser('cs_other_coach_'.$suffix, '', '', 'ROLE_TEACHER');

        $course = $this->createCourse('CStudio session '.$suffix);
        $session = $this->createSession('CStudio session '.$suffix);
        $otherSession = $this->createSession('CStudio other session '.$suffix);
        $session->addCourse($course);
        $otherSession->addCourse($course);
        $session->addUserInCourse(Session::COURSE_COACH, $coach, $course);
        $otherSession->addUserInCourse(Session::COURSE_COACH, $otherCoach, $course);
        $this->getEntityManager()->flush();

        $lp = (new CLp())
            ->setLpType(CLp::LP_TYPE)
            ->setTitle('CStudio session project')
            ->setCreator($this->getUser('admin'))
            ->setParent($course)
            ->addCourseLink($course, $session)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $this->createProject($lp);

        $this->assertSame([true, true, false], $this->editablePages($coach));
        $this->assertSame([false, false, false], $this->editablePages($otherCoach));
    }

    private function createProject(CLp $lp): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO plugin_oel_tools_teachdoc (id, id_parent, lp_id) VALUES (1, 0, :lp), (2, 1, 0)',
            ['lp' => $lp->getIid()]
        );
    }

    /**
     * @return bool[]
     *
     * @psalm-suppress UndefinedFunction The function is defined in the plugin, which Psalm does not scan.
     */
    private function editablePages(User $user): array
    {
        ChamiloSession::write('_user', ['user_id' => $user->getId(), 'id' => $user->getId()]);

        return array_map(oel_can_edit_page_project(...), [1, 2, 3]);
    }
}
