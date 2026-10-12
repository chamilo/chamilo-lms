<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CourseBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CBlog;
use Chamilo\CourseBundle\Entity\CBlogPost;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * An attachment goes to a post of the named blog, and only when the uploader may view that blog.
 */
final class CBlogAttachmentSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * Builds a private course with a blog and a post, and two students of that course.
     *
     * @return array{course: Course, student: User, classmate: User, blog: CBlog, post: CBlogPost}
     */
    private function bootstrapCourse(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Attachment Sec Course '.$suffix);
        $course->setVisibility(Course::REGISTERED);

        $teacher = $this->createUser('blog_att_teacher_'.$suffix);
        $student = $this->createUser('blog_att_student_'.$suffix);
        $classmate = $this->createUser('blog_att_classmate_'.$suffix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        $course->addUserAsStudent($classmate);
        $courseRepo->update($course);

        $em = $this->getEntityManager();
        $blog = (new CBlog())
            ->setTitle('Attachment Blog '.$suffix)
            ->setBlogSubtitle('subtitle')
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        $em->persist($blog);
        $em->flush();

        $post = (new CBlogPost())
            ->setTitle('Attachment Post '.$suffix)
            ->setFullText('Post body')
            ->setBlog($blog)
            ->setAuthor($teacher)
        ;
        $em->persist($post);
        $em->flush();

        return ['course' => $course, 'student' => $student, 'classmate' => $classmate, 'blog' => $blog, 'post' => $post];
    }

    private function upload(User $user, Course $course, CBlog $blog, CBlogPost $post): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'att');
        file_put_contents($path, 'attachment');

        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'POST',
            '/api/c_blog_attachments/upload?cid='.$course->getId(),
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => [
                    'parameters' => [
                        'blog' => '/api/c_blogs/'.$blog->getIid(),
                        'post' => '/api/c_blog_posts/'.$post->getIid(),
                    ],
                    'files' => ['uploadFile' => new UploadedFile($path, 'file.txt', 'text/plain', null, true)],
                ],
            ]
        );
    }

    public function testAttachmentCannotPointAtAPostOfAnotherBlog(): void
    {
        $own = $this->bootstrapCourse('att_own');
        $other = $this->bootstrapCourse('att_other');

        $this->upload($own['student'], $own['course'], $other['blog'], $own['post']);

        $this->assertResponseStatusCodeSame(400);
    }

    public function testAttachmentCannotBeAddedToABlogTheUserCannotView(): void
    {
        $own = $this->bootstrapCourse('att_view_own');
        $other = $this->bootstrapCourse('att_view_other');

        $this->upload($own['student'], $own['course'], $other['blog'], $other['post']);

        $this->assertResponseStatusCodeSame(403);
    }
}
