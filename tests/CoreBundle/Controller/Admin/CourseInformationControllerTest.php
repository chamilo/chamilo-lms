<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

final class CourseInformationControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testInformationOnlyIncludesCourseMembersAndSessionsFromCurrentPortal(): void
    {
        $client = self::createClient();
        $suffix = bin2hex(random_bytes(4));
        $admin = $this->getAdmin();
        $url = $this->getAccessUrl();
        self::assertNotNull($url);
        $other = (new AccessUrl())->setUrl('https://qa-course-info-'.$suffix.'.example.org/')->setActive(1)->setCreator($admin)->setSuperior($url);
        self::getContainer()->get(AccessUrlRepository::class)->create($other);
        $course = $this->createCourse('QA course information '.$suffix);
        $foreignCourse = $this->createCourse('QA foreign course information '.$suffix);
        $student = $this->createUser('qa_info_student_'.$suffix, '', '', 'ROLE_STUDENT');
        $teacher = $this->createUser('qa_info_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $hr = $this->createUser('qa_info_hr_'.$suffix);
        $foreign = $this->createUser('qa_info_foreign_'.$suffix);
        $sessionOnly = $this->createUser('qa_info_session_'.$suffix);
        self::assertNotNull($student);
        self::assertNotNull($teacher);
        self::assertNotNull($hr);
        self::assertNotNull($foreign);
        self::assertNotNull($sessionOnly);
        $student->setOfficialCode('QA-'.$suffix);
        $course->addUserAsStudent($student);
        $course->addUserAsTeacher($teacher);
        $course->addSubscriptionForUser($hr, COURSE_RELATION_TYPE_RRHH, null, CourseRelUser::TEACHER);
        $course->addUserAsStudent($foreign);
        $foreignCourse->addAccessUrl($other);
        $localSession = (new Session())->setTitle('QA local '.$suffix)->addAccessUrl($url)->addCourse($course);
        $localSession->addUserInSession(Session::STUDENT, $sessionOnly);
        $localSession->addUserInCourse(Session::STUDENT, $sessionOnly, $course);
        $foreignSession = (new Session())->setTitle('QA foreign '.$suffix)->addAccessUrl($other)->addCourse($course);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($localSession);
        $em->persist($foreignSession);
        $em->flush();
        $connection = $em->getConnection();
        $id = (int) $course->getId();
        $foreignCourseId = (int) $foreignCourse->getId();
        $studentId = (int) $student->getId();
        $teacherId = (int) $teacher->getId();
        $localSessionId = (int) $localSession->getId();
        $code = $course->getCode();
        $title = $course->getTitle();
        $email = $student->getEmail();
        $connection->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$foreign->getId()]);
        $connection->executeStatement('DELETE FROM access_url_rel_course WHERE c_id = ? AND access_url_id = ?', [$foreignCourseId, $url->getId()]);
        $membersBefore = $connection->fetchAllAssociative('SELECT * FROM course_rel_user WHERE c_id = ? ORDER BY id', [$id]);

        $client->loginUser($admin);
        $client->request('GET', '/admin/course-information-data/'.$id.'?cid=0&sid=0&gid=0');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($id, $data['id']);
        self::assertSame($code, $data['code']);
        self::assertSame($title, $data['title']);
        self::assertNotEmpty($data['pictureUrl']);
        self::assertIsBool($data['westernNameOrder']);
        self::assertSame([$studentId, $teacherId], array_column($data['users'], 'user_id'));
        self::assertSame('QA-'.$suffix, $data['users'][0]['officialCode']);
        self::assertSame($email, $data['users'][0]['email']);
        self::assertSame([CourseRelUser::STUDENT, CourseRelUser::TEACHER], array_column($data['users'], 'course_status'));
        self::assertSame([['id' => $localSessionId, 'title' => 'QA local '.$suffix]], $data['sessions']);
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame($membersBefore, self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchAllAssociative('SELECT * FROM course_rel_user WHERE c_id = ? ORDER BY id', [$id]));

        $client->request('GET', '/admin/course-information-data/'.$foreignCourseId);
        self::assertResponseStatusCodeSame(403);
        $client->loginUser($student);
        $client->request('GET', '/admin/course-information-data/'.$id);
        self::assertResponseStatusCodeSame(403);
    }

    public function testEmptyCourseInformation(): void
    {
        $client = self::createClient();
        $course = $this->createCourse('QA empty information '.bin2hex(random_bytes(4)));
        $client->loginUser($this->getAdmin());
        $client->request('GET', '/admin/course-information-data/'.$course->getId());
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $data['users']);
        self::assertSame([], $data['sessions']);
    }
}
