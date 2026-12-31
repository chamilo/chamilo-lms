<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V200;

use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Chamilo\CoreBundle\Repository\Node\PersonalFileRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Doctrine\DBAL\Schema\Schema;

use const PREG_SET_ORDER;

final class Version20240506165900 extends AbstractMigrationChamilo
{
    private const int CONTENT_BATCH_SIZE = 500;

    public function getDescription(): string
    {
        return 'Update HTML content blocks to replace old file paths with resource links to personal documents (images, videos, audio) in course tools';
    }

    public function up(Schema $schema): void
    {
        $this->entityManager->clear();

        $updateConfigurations = [
            ['table' => 'c_tool_intro', 'field' => 'intro_text'],
            ['table' => 'c_course_description', 'field' => 'content'],
            ['table' => 'c_quiz', 'fields' => ['description', 'text_when_finished']],
            ['table' => 'c_quiz_question', 'fields' => ['description', 'question']],
            ['table' => 'c_quiz_answer', 'fields' => ['answer', 'comment']],
            ['table' => 'c_student_publication', 'field' => 'description'],
            ['table' => 'c_student_publication_comment', 'field' => 'comment'],
            ['table' => 'c_forum_category', 'field' => 'cat_comment'],
            ['table' => 'c_forum_forum', 'field' => 'forum_comment'],
            ['table' => 'c_forum_post', 'field' => 'post_text'],
            ['table' => 'c_glossary', 'field' => 'description'],
            ['table' => 'c_survey', 'fields' => ['title', 'subtitle']],
            ['table' => 'c_survey_question', 'fields' => ['survey_question', 'survey_question_comment']],
            ['table' => 'c_survey_question_option', 'field' => 'option_text'],
        ];

        foreach ($updateConfigurations as $config) {
            // Run again by hand after V310/Version20261222180000, the assignment tables have their new name
            $table = $this->getCurrentLegacyTableName($config['table']);
            if (null === $table) {
                continue;
            }
            $config['table'] = $table;
            $this->updateContent($config);
        }
    }

    private function updateContent(array $config): void
    {
        $fields = isset($config['field']) ? [$config['field']] : $config['fields'] ?? [];

        foreach ($fields as $field) {
            $lastIid = 0;

            while (true) {
                $sql = \sprintf(
                    'SELECT iid, %s
                       FROM %s
                      WHERE iid > :lastIid
                      ORDER BY iid
                      LIMIT %d',
                    $field,
                    $config['table'],
                    self::CONTENT_BATCH_SIZE
                );

                $items = $this->connection->fetchAllAssociative(
                    $sql,
                    ['lastIid' => $lastIid]
                );

                if ([] === $items) {
                    break;
                }

                foreach ($items as $item) {
                    $iid = (int) $item['iid'];
                    $lastIid = $iid;

                    $originalText = $item[$field];

                    if (empty($originalText)) {
                        continue;
                    }

                    $updatedText = $this->replaceOldURLsWithNew($originalText);

                    if ($originalText === $updatedText) {
                        continue;
                    }

                    $updateSql = \sprintf(
                        'UPDATE %s SET %s = :newText WHERE iid = :id',
                        $config['table'],
                        $field
                    );

                    $this->connection->executeStatement(
                        $updateSql,
                        [
                            'newText' => $updatedText,
                            'id' => $iid,
                        ]
                    );
                }

                unset($items);

                // Personal-file lookups use ORM repositories. Release managed
                // users/resources after every DBAL content batch so very large
                // legacy tables cannot grow the Doctrine identity map.
                $this->entityManager->clear();
                gc_collect_cycles();
            }
        }
    }

    private function replaceOldURLsWithNew(string $content): string
    {
        $personalRepo = $this->container->get(PersonalFileRepository::class);
        $userRepo = $this->container->get(UserRepository::class);

        // Also a file of a subfolder of my_files ("my_files/lms/devoirs.png"), see getLegacyPersonalFileTitle()
        $pattern = '/(src|href)=["\']?(https?:\/\/[^\/]+)?(\/app\/upload\/users\/(?:(\d+)\/)?(\d+)\/my_files\/([^"\'<>]+))["\']?/i';

        preg_match_all($pattern, $content, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $attribute = $match[1];
            $baseUrlWithApp = $match[2] ? $match[2].$match[3] : $match[3];
            $folderId = (int) $match[4];
            $userId = (int) $match[5];
            $filename = $match[6];

            // Decode the filename to handle special characters
            $decodedFilename = $this->getLegacyPersonalFileTitle(urldecode($filename));
            $user = $userRepo->find($userId);
            if (null !== $user) {
                $personalFile = $personalRepo->getResourceByCreatorFromTitle($decodedFilename, $user, $user->getResourceNode());
                if ($personalFile) {
                    $newUrl = $personalRepo->getResourceFileUrl($personalFile);
                    if ($newUrl) {
                        $content = str_replace($baseUrlWithApp, $newUrl, $content);
                        error_log("Replaced old URL: {$baseUrlWithApp} with new URL: {$newUrl}");
                    }
                }
            }
        }

        return $content;
    }
}
