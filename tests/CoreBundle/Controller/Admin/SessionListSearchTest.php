<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

/**
 * The advanced search of the session list: conditions on the columns and on the extra fields, and the course filter.
 */
final class SessionListSearchTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private string $suffix;

    public function testTheSessionsAreSearchedByColumnsExtraFieldsAndCourse(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->suffix = 'srch'.bin2hex(random_bytes(4));
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('platform.timezone', 'America/Lima');
        $settings->updateSetting('session.hide_search_form_in_session_list', 'false');
        $em = $this->getEntityManager();

        $course = $this->createCourse($this->suffix.' course');
        $one = $this->createSession($this->suffix.' one');
        $one->setStatus(Session::STATUS_PROGRESS)->setDisplayStartDate(new DateTime('2026-03-10 15:00', new DateTimeZone('UTC')))->addCourse($course);
        $two = $this->createSession($this->suffix.' two');
        $two->setStatus(Session::STATUS_FINISHED)->setDisplayStartDate(new DateTime('2026-05-01 15:00', new DateTimeZone('UTC')));
        $three = $this->createSession($this->suffix.' three');
        $three->setStatus(Session::STATUS_PLANNED)->setDisplayStartDate(new DateTime('2026-01-01 15:00', new DateTimeZone('UTC')));

        $place = $this->createField('place', ExtraField::FIELD_TYPE_TEXT);
        $level = $this->createField('level', ExtraField::FIELD_TYPE_SELECT);
        $em->persist((new ExtraFieldOptions())->setField($level)->setValue('b2')->setDisplayText('Upper')->setOptionOrder(1));
        $hidden = $this->createField('hidden', ExtraField::FIELD_TYPE_TEXT, false);
        foreach ([[$one, $place, 'Lima centro'], [$two, $place, 'Cusco'], [$two, $level, 'b2'], [$one, $hidden, 'x']] as [$session, $field, $value]) {
            $em->persist((new ExtraFieldValues())->setField($field)->setItemId((int) $session->getId())->setFieldValue($value));
        }
        $em->flush();
        $em->clear();
        $this->client->loginUser($this->getAdmin());

        $this->assertFound(['one', 'three', 'two'], []);
        $this->assertFound(['one'], [['field' => 'title', 'op' => 'nc', 'data' => 't']]);
        $this->assertFound(['two'], [['field' => 'status', 'op' => 'eq', 'data' => '3']]);
        $this->assertFound(['one'], [['field' => 'extra_'.$this->suffix.'place', 'op' => 'cn', 'data' => 'lima']]);
        // 10:00 in Lima is 15:00 UTC
        $this->assertFound(['one', 'two'], [['field' => 'display_start_date', 'op' => 'ge', 'data' => '2026-03-10 10:00']]);
        $this->assertFound(['two'], [['field' => 'display_start_date', 'op' => 'gt', 'data' => '2026-03-10 10:00']]);

        $rules = [
            ['field' => 'extra_'.$this->suffix.'level', 'op' => 'eq', 'data' => 'b2'],
            ['field' => 'status', 'op' => 'eq', 'data' => '1'],
        ];
        $this->assertFound([], $rules);
        $data = $this->assertFound(['three', 'two'], $rules, 'OR');
        $this->assertSame(['level'], array_column($data['extraFieldColumns'], 'label'));
        $this->assertSame('Upper', $data['items'][1]['extraFields']['extra_'.$this->suffix.'level']);
        $fields = array_column($data['searchFields'], 'field');
        $this->assertContains('extra_'.$this->suffix.'place', $fields);
        $this->assertNotContains('extra_'.$this->suffix.'hidden', $fields);

        $this->assertFound(['one'], [], 'AND', '&course='.$course->getId());

        foreach ([
            ['field' => 'extra_'.$this->suffix.'hidden', 'op' => 'cn', 'data' => 'x'],
            ['field' => 's.id', 'op' => 'eq', 'data' => '1'],
            ['field' => 'title', 'op' => 'zz', 'data' => 'x'],
            ['field' => 'display_end_date', 'op' => 'gt', 'data' => 'tomorrow'],
        ] as $rule) {
            $this->search([$rule]);
            self::assertResponseStatusCodeSame(400);
        }
    }

    private function createField(string $name, int $type, bool $searchable = true): ExtraField
    {
        $field = (new ExtraField())
            ->setItemType(ExtraField::SESSION_FIELD_TYPE)
            ->setValueType($type)
            ->setVariable($this->suffix.$name)
            ->setDisplayText($name)
            ->setVisibleToSelf(true)
            ->setFilter($searchable)
        ;
        $this->getEntityManager()->persist($field);

        return $field;
    }

    /**
     * @param list<string>                $expected
     * @param list<array<string, string>> $rules
     *
     * @return array<string, mixed>
     */
    private function assertFound(array $expected, array $rules, string $groupOp = 'AND', string $extra = ''): array
    {
        $this->search($rules, $groupOp, $extra);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(
            array_map(fn (string $name): string => $this->suffix.' '.$name, $expected),
            array_column($data['items'], 'title'),
        );
        $this->assertSame(\count($expected), $data['total']);

        return $data;
    }

    /**
     * @param list<array<string, string>> $rules
     */
    private function search(array $rules, string $groupOp = 'AND', string $extra = ''): void
    {
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        $url = $this->getAccessUrl()->getUrl();
        if (parse_url($url, PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($url, PHP_URL_HOST);
            if ('https' === parse_url($url, PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $filters = [] === $rules ? '' : '&filters='.urlencode((string) json_encode(['groupOp' => $groupOp, 'rules' => $rules]));
        $this->client->request('GET', '/admin/session-list-data?listType=all&limit=50&keyword='.$this->suffix.$filters.$extra, [], [], $server);
    }
}
