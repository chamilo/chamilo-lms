<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Course;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use DateTime;
use DateTimeZone;
use DirectoryIterator;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class CourseExampleCreator
{
    public function __construct(
        private EntityManagerInterface $em,
        private CDocumentRepository $documents,
        private TranslatorInterface $translator,
        private AccessUrlHelper $urls,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {}

    public function create(Course $course, GradebookCategory $gradebook): void
    {
        if ($gradebook->getCourse() !== $course || null !== $gradebook->getSession() || null !== $gradebook->getParent()) {
            throw new LogicException('Examples require the new course gradebook root.');
        }

        $actor = $gradebook->getUser();
        $this->em->wrapInTransaction(function () use ($course, $actor, $gradebook): void {
            $now = new DateTime('now', new DateTimeZone('UTC'));
            $event = (new CCalendarEvent())
                ->setTitle($this->translator->trans('Course creation'))
                ->setContent($this->translator->trans('This course was created at this time'))
                ->setStartDate($now)
                ->setEndDate(clone $now)
                ->setAllDay(false)
            ;
            $this->publish($event, $course, $actor);

            foreach ([
                'https://www.google.com' => 'Quick and powerful search engine',
                'https://www.wikipedia.org' => 'Free online encyclopedia',
            ] as $url => $title) {
                $link = (new CLink())
                    ->setTitle($title)
                    ->setUrl($url)
                    ->setDescription($this->translator->trans($title))
                    ->setTarget('_self')
                ;
                $this->publish($link, $course, $actor);
            }

            $announcement = (new CAnnouncement())
                ->setTitle($this->translator->trans('This is an announcement example'))
                ->setContent($this->translator->trans('This is an announcement example. Only trainers are allowed to publish announcements.'))
                ->setEndDate(clone $now)
                ->setEmailSent(false)
            ;
            $this->publish($announcement, $course, $actor);
            $this->quiz($course, $actor, $gradebook);
            $this->forum($course, $actor, $now);
            $this->documents($course, $actor);
        });
    }

    private function publish(AbstractResource $resource, Course $course, User $actor, ?AbstractResource $parent = null): void
    {
        $resource->setParent($parent ?? $course)->setCreator($actor)->addCourseLink($course);
        $this->em->persist($resource);

        // A request-derived link (including a global calendar link) must never widen the audience.
        $links = $resource->getResourceNode()->getResourceLinks();
        if (1 !== $links->count()) {
            throw new LogicException('Unexpected example resource audience.');
        }
        $this->courseLink($resource, $course);
    }

    private function courseLink(AbstractResource $resource, Course $course): ResourceLink
    {
        foreach ($resource->getResourceNode()->getResourceLinks() as $link) {
            if ($course === $link->getCourse() && null === $link->getSession() && null === $link->getGroup()
                && null === $link->getUser() && null === $link->getUserGroup() && null === $link->getDeletedAt()
            ) {
                return $link;
            }
        }

        throw new LogicException('Missing course link for example resource.');
    }

    private function documents(Course $course, User $actor): void
    {
        $root = $this->projectDir.'/public/img/document';
        foreach (['audio' => 'Audio', 'images' => 'Images', 'video' => 'Video'] as $directory => $label) {
            $folder = $this->document($course, $actor, $course, $this->translator->trans($label));
            if ('images' === $directory) {
                $this->document($course, $actor, $folder, $this->translator->trans('Gallery'));
            }
            if (!is_link($root) && is_dir($root.'/'.$directory)) {
                $this->copyFolder($course, $actor, $folder, $root.'/'.$directory);
            }
        }
    }

    private function copyFolder(Course $course, User $actor, CDocument $folder, string $path): void
    {
        if (is_link($path)) {
            return;
        }

        foreach (new DirectoryIterator($path) as $entry) {
            $name = $entry->getFilename();
            if (str_starts_with($name, '.') || $entry->isLink()) {
                continue;
            }
            if ($entry->isDir()) {
                $child = $this->document($course, $actor, $folder, $name);
                $this->copyFolder($course, $actor, $child, $entry->getPathname());
            } elseif ($entry->isFile()) {
                $this->document($course, $actor, $folder, $name, $entry->getPathname());
            }
        }
    }

    private function document(Course $course, User $actor, CDocument|Course $parent, string $name, ?string $source = null): CDocument
    {
        $type = null === $source ? 'folder' : 'file';
        $existing = $this->documents->findCourseResourceByTitle($name, $parent->getResourceNode(), $course);
        if (null !== $existing) {
            if (!$existing instanceof CDocument || $type !== $existing->getFiletype()) {
                throw new LogicException('Conflicting example document.');
            }
            $this->courseLink($existing, $course);

            return $existing;
        }

        $document = (new CDocument())->setTitle($name)->setFiletype($type);
        $this->publish($document, $course, $actor, $parent);
        if ($parent instanceof CDocument) {
            $this->courseLink($document, $course)->setParent($this->courseLink($parent, $course));
        }
        $this->em->flush();

        if (null !== $source) {
            $content = file_get_contents($source);
            $mime = mime_content_type($source) ?: 'application/octet-stream';
            if (false === $content || null === $this->documents->addFileFromString($document, $name, $mime, $content)) {
                throw new RuntimeException('Could not import example document '.$name);
            }
        }

        return $document;
    }

    private function quiz(Course $course, User $actor, GradebookCategory $gradebook): void
    {
        $image = $this->urls->getCurrentBaseUrl().'img/document/images/mr_chamilo/doubts.png';
        $description = '<table width="100%" border="0" cellpadding="0" cellspacing="0"><tr>'
            .'<td width="220" valign="top" align="left"><img src="'.htmlspecialchars($image).'" alt=""></td>'
            .'<td valign="top" align="left">'.htmlspecialchars($this->translator->trans('Irony')).'</td></tr></table>';
        $quiz = (new CQuiz())
            ->setTitle($this->translator->trans('Sample test'))
            ->setDescription($description)
            ->setType(CQuiz::ALL_ON_ONE_PAGE)
            ->setSound('')
            ->setAccessCondition('')
            ->setTextWhenFinished('')
            ->setTextWhenFinishedFailure('')
            ->setNotifications('')
            ->setPassPercentage(0)
            ->setQuestionSelectionType(1)
            ->setResultsDisabled(0)
            ->setRandomAnswers(false)
        ;
        $this->publish($quiz, $course, $actor);

        $question = (new CQuizQuestion())
            ->setQuestion($this->translator->trans('Socratic irony is...'))
            ->setDescription($this->translator->trans('(more than one answer can be true)'))
            ->setPonderation(10)
            ->setPosition(1)
            ->setType(2)
            ->setLevel(1)
        ;
        $this->publish($question, $course, $actor);
        foreach ([
            [$this->translator->trans("Ridiculise one's interlocutor in order to have him concede he is wrong."), 0, $this->translator->trans('No. Socratic irony is not a matter of psychology, it concerns argumentation.'), -5, 1],
            [$this->translator->trans("Admit one's own errors to invite one's interlocutor to do the same."), 0, $this->translator->trans('No. Socratic irony is not a seduction strategy or a method based on the example.'), -5, 2],
            [$this->translator->trans("Compell one's interlocutor, by a series of questions and sub-questions, to admit he doesn't know what he claims to know."), 1, $this->translator->trans('Indeed. Socratic irony is an interrogative method. The Greek "eirotao" means "ask questions"'), 5, 3],
            [$this->translator->trans("Use the Principle of Non Contradiction to force one's interlocutor into a dead end."), 1, $this->translator->trans("This answer is not false. It is true that the revelation of the interlocutor's ignorance means showing the contradictory conclusions where lead his premisses."), 5, 4],
        ] as [$text, $correct, $comment, $score, $position]) {
            $answer = (new CQuizAnswer())
                ->setQuestion($question)
                ->setAnswer($text)
                ->setCorrect($correct)
                ->setComment($comment)
                ->setPonderation($score)
                ->setPosition($position)
            ;
            $this->em->persist($answer);
        }
        $this->em->persist((new CQuizRelQuestion())->setQuiz($quiz)->setQuestion($question)->setQuestionOrder(1));
        $this->em->flush();

        $childGradebookCategory = new GradebookCategory();
        $childGradebookCategory->setTitle($course->getCode());
        $childGradebookCategory->setLocked(0);
        $childGradebookCategory->setGenerateCertificates(false);
        $childGradebookCategory->setDescription('');
        $childGradebookCategory->setCourse($course);
        $childGradebookCategory->setWeight(100);
        $childGradebookCategory->setVisible(true);
        $childGradebookCategory->setCertifMinScore(75);
        $childGradebookCategory->setParent($gradebook);
        $childGradebookCategory->setUser($actor);

        $this->em->persist($childGradebookCategory);
        $this->em->flush();

        $gradebookLink = new GradebookLink();
        $gradebookLink->setType(1);
        $gradebookLink->setResourceNode($quiz->getResourceNode());
        $gradebookLink->setUserScoreList([]);
        $gradebookLink->setCourse($course);
        $gradebookLink->setCategory($childGradebookCategory);
        $gradebookLink->setCreatedAt(new DateTime());
        $gradebookLink->setWeight(100);
        $gradebookLink->setVisible(1);
        $gradebookLink->setLocked(0);

        $this->em->persist($gradebookLink);
        $this->em->flush();
    }

    private function forum(Course $course, User $actor, DateTime $now): void
    {
        $category = (new CForumCategory())
            ->setTitle($this->translator->trans('Example Forum Category'))
            ->setCatComment('')
        ;
        $this->publish($category, $course, $actor);
        $forum = (new CForum())
            ->setTitle($this->translator->trans('Example Forum'))
            ->setForumCategory($category)
            ->setForumComment('')
            ->setAllowAnonymous(0)
            ->setAllowEdit(1)
            ->setApprovalDirectPost('0')
            ->setAllowAttachments(1)
            ->setAllowNewThreads(1)
            ->setDefaultView('flat')
        ;
        $this->publish($forum, $course, $actor);
        $this->em->flush();

        $thread = (new CForumThread())
            ->setTitle($this->translator->trans('Example Thread'))
            ->setForum($forum)
            ->setUser($actor)
            ->setThreadDate(clone $now)
            ->setThreadSticky(false)
            ->setThreadTitleQualify('')
            ->setThreadQualifyMax(0)
            ->setThreadWeight(0)
            ->setThreadPeerQualify(false)
        ;
        $this->publish($thread, $course, $actor, $forum);
        $this->em->flush();

        $post = (new CForumPost())
            ->setTitle($thread->getTitle())
            ->setPostText($this->translator->trans('Example content'))
            ->setThread($thread)
            ->setForum($forum)
            ->setUser($actor)
            ->setPostDate(clone $now)
            ->setPostNotification(false)
            ->setVisible(true)
            ->setStatus(CForumPost::STATUS_VALIDATED)
        ;
        $this->publish($post, $course, $actor, $thread);
        $this->em->flush();

        $thread->setThreadLastPost($post);
        $forum->setForumLastPost($post)->setForumThreads(1)->setForumPosts(1);
        $this->em->flush();
    }
}
