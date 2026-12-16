<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Admin\UserExportService;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DateTimeZone;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class UserExportScopeTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAllScopesKeepUsersInsideTheSelectedPortal(): void
    {
        $main = $this->getAccessUrl();
        self::assertInstanceOf(AccessUrl::class, $main);
        $other = $this->otherPortal($main);
        $mainId = (int) $main->getId();
        $otherId = (int) $other->getId();
        $course = $this->createCourse('Shared user export course');
        self::assertInstanceOf(Course::class, $course);
        $course->addAccessUrl($other);
        $local = $this->createUser('user_export_local');
        $foreign = $this->createUser('user_export_foreign');
        $hr = $this->createUser('user_export_hr_relation');
        self::assertInstanceOf(User::class, $local);
        self::assertInstanceOf(User::class, $foreign);
        self::assertInstanceOf(User::class, $hr);
        $foreign->getPortals()->clear();
        $foreign->setCurrentUrl($other);
        $course->addSubscriptionForUser($local, 0, '', CourseRelUser::STUDENT);
        $course->addSubscriptionForUser($foreign, 0, '', CourseRelUser::STUDENT);
        $course->addSubscriptionForUser($hr, 1, '', CourseRelUser::STUDENT);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $session = $this->createSession('Shared user export session');
        self::assertInstanceOf(Session::class, $session);
        $session->addCourse($course)->addAccessUrl($other);
        foreach ([$local, $foreign] as $user) {
            $session->addUserInSession(Session::STUDENT, $user);
            $session->addUserInCourse(Session::STUDENT, $user, $course);
        }
        self::getContainer()->get(SessionRepository::class)->update($session);
        $this->getEntityManager()->flush();

        $service = new UserExportService($this->getEntityManager());
        $courseId = (int) $course->getId();
        $sessionId = (int) $session->getId();
        $localId = (int) $local->getId();
        $foreignId = (int) $foreign->getId();
        $allIds = $this->ids($service, $main, $mainId, 0, 0);
        self::assertContains($localId, $allIds);
        self::assertNotContains($foreignId, $allIds);
        self::assertSame([$localId], $this->ids($service, $main, $mainId, $courseId, 0));
        self::assertSame([$foreignId], $this->ids($service, $other, $otherId, $courseId, 0));
        self::assertSame([$localId], $this->ids($service, $main, $mainId, $courseId, $sessionId));
        self::assertSame([$foreignId], $this->ids($service, $other, $otherId, $courseId, $sessionId));
        self::assertContains($courseId, array_column($service->options($mainId)['courses'], 'id'));
        self::assertContains($sessionId, array_column($service->options($otherId)['sessionCourses'], 'sessionId'));
        $service->assertScope($mainId, $courseId, $sessionId);

        $privateCourse = $this->createCourse('Main portal only export');
        self::assertInstanceOf(Course::class, $privateCourse);
        self::assertNotContains($privateCourse->getId(), array_column($service->options($otherId)['courses'], 'id'));
        $this->expectException(NotFoundHttpException::class);
        $service->assertScope($otherId, (int) $privateCourse->getId(), 0);
    }

    public function testVisibleExtraFieldsDefaultsAndPhoneAreExportedWithoutPassword(): void
    {
        $url = $this->getAccessUrl();
        self::assertInstanceOf(AccessUrl::class, $url);
        $user = $this->createUser('user_export_fields');
        self::assertInstanceOf(User::class, $user);
        $user->setPhone('+123456');
        $user->setActive(User::INACTIVE);
        $user->setExpirationDate(new DateTime('2026-11-01 10:11:12', new DateTimeZone('UTC')));
        $user->setLastLogin(new DateTime('2026-10-01 09:08:07', new DateTimeZone('UTC')));
        $course = $this->createCourse('User export fields course');
        self::assertInstanceOf(Course::class, $course);
        $course->addSubscriptionForUser($user, 0, '', CourseRelUser::STUDENT);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $em = $this->getEntityManager();
        $visible = (new ExtraField())->setVariable('qa_export_visible')->setDisplayText('QA export visible')
            ->setItemType(ExtraField::USER_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_SELECT_MULTIPLE)
            ->setVisibleToSelf(true)->setDefaultValue('default')
        ;
        $default = (new ExtraField())->setVariable('qa_export_default')->setDisplayText('QA export default')
            ->setItemType(ExtraField::USER_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_TEXT)
            ->setVisibleToSelf(true)->setDefaultValue('default')
        ;
        $hidden = (new ExtraField())->setVariable('qa_export_hidden')->setDisplayText('QA export hidden')
            ->setItemType(ExtraField::USER_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_TEXT)->setVisibleToSelf(false)
        ;
        foreach ([$visible, $default, $hidden] as $field) {
            $em->persist($field);
        }
        $em->flush();
        $em->persist((new ExtraFieldValues())->setField($visible)->setItemId((int) $user->getId())->setFieldValue('one;two'));
        $em->flush();
        $courseId = (int) $course->getId();
        $urlId = (int) $url->getId();
        // Force ORM hydration, including the encrypted private phone field listener.
        $em->clear();
        $url = $em->find(AccessUrl::class, $urlId);
        self::assertInstanceOf(AccessUrl::class, $url);
        $service = new UserExportService($em);
        $fields = $service->fields();
        $columns = $service->columns($fields);
        self::assertNotContains('Password', $columns);
        self::assertNotContains('qa_export_hidden', $columns);
        $rows = iterator_to_array($service->rows($url, $urlId, $courseId, 0, $fields), false);
        self::assertCount(1, $rows);
        $row = array_combine($columns, $rows[0]);
        self::assertSame('+123456', $row['PhoneNumber']);
        self::assertSame('one;two', $row['qa_export_visible']);
        self::assertSame('default', $row['qa_export_default']);
        self::assertSame(User::INACTIVE, $row['Active']);
        self::assertSame('2026-11-01 10:11:12', $row['ExpiryDate']);
        self::assertArrayNotHasKey('LastLogin', $row);
        $columnsWithLogin = $service->columns($fields, true);
        $rowsWithLogin = iterator_to_array($service->rows($url, $urlId, $courseId, 0, $fields, true), false);
        self::assertCount(1, $rowsWithLogin);
        $rowWithLogin = array_combine($columnsWithLogin, $rowsWithLogin[0]);
        self::assertSame('2026-10-01 09:08:07', $rowWithLogin['LastLogin']);
        self::assertSame('one;two', $rowWithLogin['qa_export_visible']);
    }

    private function otherPortal(AccessUrl $main): AccessUrl
    {
        $url = (new AccessUrl())->setUrl('https://user-export-'.uniqid().'.example.org/')
            ->setActive(1)->setCreator($this->getAdmin())->setSuperior($main)
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($url);

        return $url;
    }

    /**
     * @return list<int>
     */
    private function ids(UserExportService $service, AccessUrl $url, int $portalId, int $courseId, int $sessionId): array
    {
        return array_map(static fn (array $row): int => (int) $row[0], iterator_to_array($service->rows($url, $portalId, $courseId, $sessionId, []), false));
    }
}
