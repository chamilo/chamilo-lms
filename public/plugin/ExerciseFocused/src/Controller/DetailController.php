<?php

/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\ExerciseFocused\Controller;

use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Security\Authorization\Voter\TrackEExerciseVoter;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\PluginBundle\ExerciseFocused\Entity\Log;
use Chamilo\PluginBundle\ExerciseFocused\Repository\LogRepository;
use Chamilo\PluginBundle\ExerciseFocused\Traits\DetailControllerTrait;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\TransactionRequiredException;
use Exception;
use Exercise;
use ExerciseFocusedPlugin;
use HTML_Table;
use Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

class DetailController extends BaseController
{
    use DetailControllerTrait;

    public function __construct(
        ExerciseFocusedPlugin $plugin,
        Request $request,
        EntityManager $em,
        LogRepository $logRepository,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
    ) {
        parent::__construct($plugin, $request, $em, $logRepository);
    }

    /**
     * @throws OptimisticLockException
     * @throws TransactionRequiredException
     * @throws Exception
     */
    public function __invoke(): Response
    {
        parent::__invoke();

        $exeId = $this->request->query->getInt('id');
        $exe = $this->em->find(TrackEExercise::class, $exeId);

        if (!$exe) {
            throw new NotFoundHttpException(
                Response::$statusTexts[Response::HTTP_NOT_FOUND]
            );
        }

        if (!$this->authorizationChecker->isGranted(TrackEExerciseVoter::MANAGE, $exe)) {
            throw new AccessDeniedHttpException(
                Response::$statusTexts[Response::HTTP_FORBIDDEN]
            );
        }

        $objExercise = new Exercise($exe->getCourse()->getId());
        $objExercise->read($exe->getQuiz()->getIid());

        $logs = $this->logRepository->findBy(['exe' => $exe], ['updatedAt' => 'ASC']);
        $table = $this->getTable($objExercise, $logs);

        $content = $this->generateHeader($objExercise, $exe->getUser(), $exe)
            .'<hr>'
            .$table->toHtml();

        return new Response($content);
    }

    /**
     * @param array<int, Log> $logs
     */
    private function getTable(Exercise $objExercise, array $logs): HTML_Table
    {
        $table = new HTML_Table(['class' => 'table table-hover table-striped data_table']);
        $table->setHeaderContents(0, 0, get_lang('Action'));
        $table->setHeaderContents(0, 1, get_lang('DateTime'));
        $table->setHeaderContents(0, 2, $this->plugin->get_lang('LevelReached'));

        $row = 1;

        foreach ($logs as $log) {
            $strLevel = '';

            if (ONE_PER_PAGE == $objExercise->selectType()) {
                try {
                    $strLevel = $this->em
                        ->find(CQuizQuestion::class, $log->getLevel())
                        ?->getQuestion()
                    ;
                } catch (Exception) {
                }
            }

            $table->setCellContents(
                $row,
                0,
                $this->plugin->getActionTitle($log->getAction())
            );
            $table->setCellContents(
                $row,
                1,
                api_get_local_time($log->getCreatedAt(), null, null, true, true, true)
            );
            $table->setCellContents($row, 2, Security::remove_XSS((string) $strLevel));

            $row++;
        }

        return $table;
    }
}
