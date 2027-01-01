<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const UPLOAD_ERR_OK;

/**
 * The general coach of a session imports its learners from a file.
 */
class SessionUserImportTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private User $coach;
    private Session $session;
    private Course $course;
    private string $suffix;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->suffix = substr(uniqid(), -6);
        $this->setting('session.add_users_by_coach', 'true');
        $this->coach = $this->createUser('coach'.$this->suffix, role: 'ROLE_TEACHER');
        $this->course = $this->createCourse('Import '.$this->suffix);
        $this->session = $this->createSession('Import '.$this->suffix);
        $this->session->addGeneralCoach($this->coach)->addCourse($this->course);
        $this->em()->flush();
        $this->client->loginUser($this->coach);
    }

    public function testCreatesTheLearnersAndSubscribesThemToTheSession(): void
    {
        $result = $this->import(
            'csv',
            "LastName,FirstName,Email,UserName,Password,OfficialCode,PhoneNumber,Status,Courses\n"
            ."One,Ana,ana@example.com,ana{$this->suffix},Secret12345,A1,123,teacher,NOPE\n"
            ."Two,Luis,luis@example.com,,,,,,\n"
        );

        $this->assertResponseIsSuccessful();
        $this->assertSame([true, true], array_column($result['users'], 'added'));
        $ana = $this->user('ana'.$this->suffix);
        $this->assertSame(['A1', '123', 5], [$ana->getOfficialCode(), $ana->getPhone(), $ana->getStatus()], 'Always a learner.');
        $this->assertSame($this->coach->getId(), $ana->getCreatorId());
        $this->assertLearner($ana);
        $this->assertLearner($this->user($result['users'][1]['username']));
    }

    public function testReadsXml(): void
    {
        $this->import('xml', '<?xml version="1.0" encoding="UTF-8"?><Contacts><Contact><LastName>Xml</LastName><FirstName>Eva</FirstName>'
            ."<Email>eva@example.com</Email><UserName>eva{$this->suffix}</UserName></Contact></Contacts>");

        $this->assertResponseIsSuccessful();
        $this->assertLearner($this->user('eva'.$this->suffix));
    }

    public function testSubscribesAnAccountOfTheCoachButNotTheOneOfAnotherTutor(): void
    {
        $own = $this->createUser('own'.$this->suffix);
        $own->setCreatorId((int) $this->coach->getId());
        $other = $this->createUser('other'.$this->suffix);
        $other->setCreatorId((int) $this->getAdmin()->getId());
        $this->em()->flush();

        $header = "LastName,FirstName,Email,UserName\n";
        $row = "A,B,b@example.com,%s\n";
        $result = $this->import('csv', $header.\sprintf($row, 'own'.$this->suffix).\sprintf($row, 'other'.$this->suffix));
        $this->assertResponseStatusCodeSame(422);
        $this->assertCount(1, $result['errors']);
        $this->assertFalse($this->isLearner($own), 'With an error nothing is imported.');

        $this->import('csv', $header.\sprintf($row, 'own'.$this->suffix));
        $this->assertResponseIsSuccessful();
        $this->assertLearner($own);
        $count = $this->em()->getRepository(User::class)->count(['username' => 'own'.$this->suffix]);
        $this->assertSame(1, $count);
    }

    public function testRenamesARepeatedUsername(): void
    {
        $row = "A,B,b@example.com,twin{$this->suffix}\n";
        $result = $this->import('csv', "LastName,FirstName,Email,UserName\n".$row.$row);

        $this->assertSame(["twin{$this->suffix}", "twin{$this->suffix}1"], array_column($result['users'], 'username'));
        $this->assertLearner($this->user("twin{$this->suffix}1"));
    }

    public function testRefusesARowWithoutTheMandatoryFields(): void
    {
        $result = $this->import('csv', "LastName,FirstName,Email,UserName\nA,,a@example.com,nofirst{$this->suffix}\n");

        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('FirstName', $result['errors'][0]['message']);
        $this->assertNull($this->findUser('nofirst'.$this->suffix));
    }

    public function testRefusesAFileOfAnotherFormat(): void
    {
        $this->import('csv', 'anything', 'users.xml');

        $this->assertResponseStatusCodeSame(422);
    }

    public function testTheLimitOfUsersOfTheCourseCountsTheNewAccounts(): void
    {
        $this->setting('platform.hosting_limit_users_per_course', '1');

        $this->import('csv', "LastName,FirstName,Email,UserName\nA,B,a@example.com,lim1{$this->suffix}\nC,D,c@example.com,lim2{$this->suffix}\n");

        $this->assertResponseStatusCodeSame(422);
        $this->assertNull($this->findUser('lim1'.$this->suffix));
    }

    public function testOnlyTheCoachAndTheAdministratorsImport(): void
    {
        $url = $this->url();
        $this->client->request('GET', $url);
        $this->assertResponseIsSuccessful();

        $this->client->loginUser($this->getAdmin());
        $this->client->request('GET', $url);
        $this->assertResponseIsSuccessful();

        $this->client->loginUser($this->createUser('teacher'.$this->suffix, role: 'ROLE_TEACHER'));
        $this->client->request('GET', $url);
        $this->assertResponseStatusCodeSame(403);

        $this->setting('session.add_users_by_coach', 'false');
        $this->client->loginUser($this->coach);
        $this->client->request('GET', $url);
        $this->assertResponseStatusCodeSame(403);
        $this->import('csv', "LastName,FirstName,Email,UserName\nA,B,a@example.com,off{$this->suffix}\n");
        $this->assertResponseStatusCodeSame(403);
    }

    private function import(string $format, string $content, ?string $name = null): array
    {
        $path = tempnam(sys_get_temp_dir(), 'import');
        file_put_contents($path, $content);

        try {
            $this->client->request(
                'POST',
                $this->url(),
                ['file_type' => $format, 'sendMail' => '0'],
                ['import_file' => new UploadedFile($path, $name ?? 'users.'.$format, 'text/plain', UPLOAD_ERR_OK, true)],
                ['HTTP_SEC_FETCH_SITE' => 'same-origin']
            );
        } finally {
            @unlink($path);
        }

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function url(): string
    {
        return '/api/global-reporting/sessions/'.$this->session->getId().'/user-import';
    }

    private function assertLearner(User $user): void
    {
        $this->assertTrue($this->isLearner($user));
    }

    private function isLearner(User $user): bool
    {
        $connection = $this->em()->getConnection();
        $parameters = [$this->session->getId(), $user->getId()];

        return 1 === (int) $connection->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE relation_type = 0 AND session_id = ? AND user_id = ?', $parameters)
            && 1 === (int) $connection->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE status = 0 AND session_id = ? AND user_id = ?', $parameters);
    }

    private function user(string $username): User
    {
        $user = $this->findUser($username);
        $this->assertNotNull($user);

        return $user;
    }

    private function findUser(string $username): ?User
    {
        return self::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
    }

    private function setting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }
}
