<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The AI tools act on the course named in the body, so the teacher role must be held in that course.
 */
class AiDocumentEndpointsAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testATeacherOfAnotherCourseIsRefused(): void
    {
        // Without this header the CSRF check would answer the 403 of this test.
        $client = self::createClient([], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $course = $this->createCourse('AI access');
        $teacher = $this->createUser('ai_foreign_teacher', '', '', 'ROLE_TEACHER');
        $client->loginUser($teacher);

        $body = ['cid' => $course->getId(), 'resource_file_id' => 1, 'nro_questions' => 1, 'prompt' => 'x', 'n' => 1, 'language' => 'en'];

        foreach (['generate_glossary_terms', 'generate_aiken_from_document', 'document_feedback'] as $endpoint) {
            $client->request('POST', '/ai/'.$endpoint, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
            $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $endpoint);
        }
    }
}
