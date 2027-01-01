<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;

/**
 * The extra fields in the form of a skill, of any type.
 */
final class SkillExtraFieldsTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string ENDPOINT = '/admin/skill-definition-data';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->setUrl($this->getAccessUrl());
        $settings->updateSetting('skill.allow_skills_tool', 'true');
        $this->client->loginUser($this->getAdmin());
    }

    public function testEveryTypeOfFieldIsSavedWithTheSkill(): void
    {
        $this->field('sef_text', ExtraField::FIELD_TYPE_TEXT, 'by default');
        $this->field('sef_day', ExtraField::FIELD_TYPE_DATE);
        $this->field('sef_tags', ExtraField::FIELD_TYPE_TAG);
        $this->field('sef_switch', ExtraField::FIELD_TYPE_CHECKBOX);
        $this->field('sef_guide', ExtraField::FIELD_TYPE_FILE);
        $this->field('sef_frozen', ExtraField::FIELD_TYPE_TEXT, changeable: false);
        $this->field('sef_hidden', ExtraField::FIELD_TYPE_TEXT, visible: false);
        $level = $this->field('sef_level', ExtraField::FIELD_TYPE_SELECT);
        $em = $this->getEntityManager();
        $em->persist((new ExtraFieldOptions())->setField($level)->setValue('b')->setDisplayText('Basic')->setOptionOrder(1));
        $em->flush();
        $em->clear();

        $new = $this->detail(0);
        $this->assertSame('by default', $new['fields']['sef_text']['initialValue']);
        $this->assertArrayNotHasKey('sef_hidden', $new['fields']);
        $this->assertTrue($new['fields']['sef_frozen']['readOnly']);

        $values = [
            'extra_sef_text' => 'Hello <b>all</b>',
            'extra_sef_day' => '2027-02-03',
            'extra_sef_tags' => ['one', 'two'],
            'extra_sef_switch' => '1',
            'extra_sef_level' => 'b',
            'extra_sef_frozen' => 'changed',
        ];
        $id = $this->save(0, $new['item'], $values, ['extra_sef_guide' => $this->upload('guide.txt')]);

        $saved = $this->detail($id);
        $stored = array_column($saved['fields'], 'initialValue', 'variable');
        $this->assertSame('Hello all', $stored['sef_text']);
        $this->assertSame('2027-02-03', $stored['sef_day']);
        $this->assertSame(['one', 'two'], $stored['sef_tags']);
        $this->assertSame('1', $stored['sef_switch']);
        $this->assertSame('b', $stored['sef_level']);
        $this->assertSame('', $stored['sef_frozen']);
        $this->assertSame('guide.txt', $saved['fields']['sef_guide']['fileName']);

        // Without files the form is plain JSON, and the stored file stays.
        $this->save($id, $saved['item'], ['extra_sef_text' => 'Bye', 'extra_sef_tags' => ['two']]);
        $saved = $this->detail($id);
        $stored = array_column($saved['fields'], 'initialValue', 'variable');
        $this->assertSame(['Bye', '', ['two'], ''], [$stored['sef_text'], $stored['sef_day'], $stored['sef_tags'], $stored['sef_level']]);
        $this->assertSame('guide.txt', $saved['fields']['sef_guide']['fileName']);

        $this->save($id, $saved['item'], [], parameters: ['extra_sef_guide_remove' => '1']);
        $this->assertSame('', $this->detail($id)['fields']['sef_guide']['initialValue']);
    }

    public function testARefusedValueOrFileSavesNothing(): void
    {
        $this->field('sef_letters', ExtraField::FIELD_TYPE_LETTERS_ONLY);
        $this->field('sef_guide', ExtraField::FIELD_TYPE_FILE);
        $new = $this->detail(0)['item'];
        $count = fn (): int => (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM skill');
        $before = $count();

        $this->save(0, $new, ['extra_sef_letters' => '123'], status: 422);
        $this->save(0, $new, [], ['extra_sef_guide' => $this->upload('guide.php')], status: 422);
        $this->assertSame($before, $count());
    }

    /**
     * @return array{item: array<string, mixed>, fields: array<string, array<string, mixed>>}
     */
    private function detail(int $id): array
    {
        $this->client->request('GET', self::ENDPOINT.'/'.$id);
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return ['item' => $data['item'], 'fields' => array_column($data['fields'], null, 'variable')];
    }

    /**
     * @param array<string, mixed>        $item
     * @param array<string, mixed>        $extra
     * @param array<string, UploadedFile> $files
     * @param array<string, string>       $parameters
     */
    private function save(int $id, array $item, array $extra, array $files = [], array $parameters = [], int $status = 200): int
    {
        $payload = ['title' => $item['title'] ?: 'SEF skill', 'extra' => $extra] + array_intersect_key(
            $item,
            array_flip(['shortCode', 'description', 'criteria', 'acquirable', 'parentIds', 'gradebookIds', 'revision'])
        );
        $server = ['HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if ([] === $files && [] === $parameters) {
            $this->client->jsonRequest('POST', self::ENDPOINT.'/'.$id, $payload, $server);
        } else {
            $this->client->request('POST', self::ENDPOINT.'/'.$id, $parameters + ['data' => json_encode($payload, JSON_THROW_ON_ERROR)], $files, $server);
        }
        self::assertResponseStatusCodeSame($status, (string) $this->client->getResponse()->getContent());

        return (int) (json_decode((string) $this->client->getResponse()->getContent(), true)['id'] ?? 0);
    }

    private function upload(string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'sef');
        file_put_contents($path, 'Plain text of the guide');

        return new UploadedFile($path, $name, 'text/plain', null, true);
    }

    private function field(string $variable, int $type, string $default = '', bool $visible = true, bool $changeable = true): ExtraField
    {
        $field = (new ExtraField())
            ->setItemType(ExtraField::SKILL_FIELD_TYPE)
            ->setValueType($type)
            ->setVariable($variable)
            ->setDisplayText($variable)
            ->setDefaultValue($default)
            ->setVisibleToSelf($visible)
            ->setVisibleToOthers($visible)
            ->setChangeable($changeable)
            ->setFilter(false)
        ;
        $this->getEntityManager()->persist($field);
        $this->getEntityManager()->flush();

        return $field;
    }
}
