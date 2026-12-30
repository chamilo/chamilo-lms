<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\Course as CourseEntity;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEAttemptQualify;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\TrackEHotspot;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AiHelper;
use Chamilo\CoreBundle\Helpers\ChamiloHelper;
use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\CoreBundle\Helpers\GridFilterApplier;
use Chamilo\CoreBundle\Helpers\GridOrder;
use Chamilo\CoreBundle\Helpers\SessionConditionHelper;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use ChamiloSession as Session;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Query\QueryBuilder as DbalQueryBuilder;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\QueryBuilder;

/**
 * Class ExerciseLib
 * shows a question and its answers.
 *
 * @author Olivier Brouckaert <oli.brouckaert@skynet.be>
 * @author Hubert Borderiou 2011-10-21
 * @author ivantcholakov2009-07-20
 * @author Julio Montoya
 */
class ExerciseLib
{
    /**
     * Shows a question.
     *
     * @param Exercise $exercise
     * @param int      $questionId     $questionId question id
     * @param bool     $only_questions if true only show the questions, no exercise title
     * @param bool     $origin         i.e = learnpath
     * @param string   $current_item   current item from the list of questions
     * @param bool     $show_title
     * @param bool     $freeze
     * @param array    $user_choice
     * @param bool     $show_comment
     * @param bool     $show_answers
     *
     * @throws \Exception
     *
     * @return bool|int
     */
    public static function showQuestion(
        $exercise,
        $questionId,
        $only_questions = false,
        $origin = false,
        $current_item = '',
        $show_title = true,
        $freeze = false,
        $user_choice = [],
        $show_comment = false,
        $show_answers = false,
        $show_icon = false
    ) {
        $course_id = $exercise->course_id;
        $exerciseId = $exercise->iId;

        if (empty($course_id)) {
            return '';
        }
        $course = $exercise->course;

        // Change false to true in the following line to enable answer hinting
        $debug_mark_answer = $show_answers;
        // Reads question information
        if (!$objQuestionTmp = Question::read($questionId, $course)) {
            // Question not found
            return false;
        }

        if (EXERCISE_FEEDBACK_TYPE_END != $exercise->getFeedbackType()) {
            $show_comment = false;
        }

        $answerType = $objQuestionTmp->selectType();

        if (MEDIA_QUESTION === $answerType) {
            $mediaHtml = $objQuestionTmp->selectDescription();
            if (!empty($mediaHtml)) {
                echo '<div class="media-content tiny-content">'. $mediaHtml .'</div>';
            }
            return 0;
        }

        if (PAGE_BREAK === $answerType) {
            $description = $objQuestionTmp->selectDescription();
            if (!$only_questions && !empty($description)) {
                echo '<div class="page-break-content tiny-content">'
                    . $description .
                    '</div>';
            }
            return 0;
        }

        $s = '';
        if (HOT_SPOT != $answerType &&
            HOT_SPOT_DELINEATION != $answerType &&
             HOT_SPOT_COMBINATION != $answerType &&
            ANNOTATION != $answerType
        ) {
            // Question is not a hotspot
            if (!$only_questions) {
                $questionDescription = $objQuestionTmp->selectDescription();
                if ($show_title) {
                    if ($exercise->display_category_name) {
                        TestCategory::displayCategoryAndTitle($objQuestionTmp->id);
                    }
                    $titleToDisplay = $objQuestionTmp->getTitleToDisplay($exercise, $current_item);
                    if (READING_COMPREHENSION == $answerType) {
                        // In READING_COMPREHENSION, the title of the question
                        // contains the question itself, which can only be
                        // shown at the end of the given time, so hide for now
                        $readingTitle = get_lang('Reading comprehension');

                        if (1 !== (int) $exercise->getHideQuestionNumber()) {
                            $readingTitle = $current_item.'. '.$readingTitle;
                        }

                        $titleToDisplay = Display::div(
                            $readingTitle,
                            ['class' => 'question_title']
                        );
                    }
                    echo $titleToDisplay;
                }

                if (!empty($questionDescription) && READING_COMPREHENSION != $answerType) {
                    echo Display::div(
                        $questionDescription,
                        ['class' => 'question_description tiny-content']
                    );
                }
            }

            if (in_array($answerType, [FREE_ANSWER, ORAL_EXPRESSION, UPLOAD_ANSWER]) && $freeze) {
                return '';
            }

            echo '<div class="question_options type-'.$answerType.'">';
            // construction of the Answer object (also gets all answers details)
            $objAnswerTmp = new Answer($questionId, $course_id, $exercise);
            $nbrAnswers = $objAnswerTmp->selectNbrAnswers();
            $quizQuestionOptions = Question::readQuestionOption($questionId, $course_id);
            $selectableOptions = [];

            for ($i = 1; $i <= $objAnswerTmp->nbrAnswers; $i++) {
                $selectableOptions[$objAnswerTmp->iid[$i]] = $objAnswerTmp->answer[$i];
            }

            // For "matching" type here, we need something a little bit special
            // because the match between the suggestions and the answers cannot be
            // done easily (suggestions and answers are in the same table), so we
            // have to go through answers first (elems with "correct" value to 0).
            $select_items = [];
            //This will contain the number of answers on the left side. We call them
            // suggestions here, for the sake of comprehensions, while the ones
            // on the right side are called answers
            $num_suggestions = 0;
            switch ($answerType) {
                case MATCHING:
                case MATCHING_COMBINATION:
                case DRAGGABLE:
                case MATCHING_DRAGGABLE:
                case MATCHING_DRAGGABLE_COMBINATION:
                    if (DRAGGABLE == $answerType) {
                        $isVertical = 'v' === $objQuestionTmp->extra;
                        $s .= '<p class="small">'
                            .get_lang('Sort the following options from the list as you see fit by dragging them to the lower areas. You can put them back in this area to modify your answer.')
                            .'</p>
                            <div class="w-full ui-widget ui-helper-clearfix">
                                <div class="clearfix">
                                    <ul class="exercise-draggable-answer '.($isVertical ? 'vertical' : 'list-inline w-full').'"
                                        id="question-'.$questionId.'" data-question="'.$questionId.'">
                            ';
                    } else {
                        $s .= '<div id="drag'.$questionId.'_question" class="drag_question">
                               <table class="table table-hover table-striped data_table">';
                    }

                    // Iterate through answers.
                    $x = 1;
                    // Mark letters for each answer.
                    $letter = 'A';
                    $answer_matching = [];
                    $cpt1 = [];
                    for ($answerId = 1; $answerId <= $nbrAnswers; $answerId++) {
                        $answerCorrect = $objAnswerTmp->isCorrect($answerId);
                        $numAnswer = $objAnswerTmp->selectAutoId($answerId);
                        if (0 == $answerCorrect) {
                            // options (A, B, C, ...) that will be put into the list-box
                            // have the "correct" field set to 0 because they are answer
                            $cpt1[$x] = $letter;
                            $answer_matching[$x] = $objAnswerTmp->selectAnswerByAutoId($numAnswer);
                            $x++;
                            $letter++;
                        }
                    }

                    $i = 1;
                    $select_items[0]['id'] = 0;
                    $select_items[0]['letter'] = '--';
                    $select_items[0]['answer'] = '';
                    foreach ($answer_matching as $id => $value) {
                        $select_items[$i]['id'] = $value['iid'];
                        $select_items[$i]['letter'] = $cpt1[$id];
                        $select_items[$i]['answer'] = $value['answer'];
                        $i++;
                    }

                    $user_choice_array_position = [];
                    if (!empty($user_choice)) {
                        foreach ($user_choice as $item) {
                            $user_choice_array_position[$item['position']] = $item['answer'];
                        }
                    }
                    $num_suggestions = ($nbrAnswers - $x) + 1;
                    break;
                case FREE_ANSWER:
                    $fck_content = isset($user_choice[0]) && !empty($user_choice[0]['answer']) ? $user_choice[0]['answer'] : null;
                    $form = new FormValidator('free_choice_'.$questionId);
                    $config = [
                        'ToolbarSet' => 'TestFreeAnswer',
                    ];
                    $form->addHtmlEditor(
                        'choice['.$questionId.']',
                        null,
                        false,
                        false,
                        $config
                    );
                    $form->setDefaults(["choice[".$questionId."]" => $fck_content]);
                    $s .= $form->returnForm();
                    break;
                case UPLOAD_ANSWER:
                    $url = api_get_path(WEB_AJAX_PATH).'exercise.ajax.php?'.api_get_cidreq().'&a=upload_answer&question_id='.$questionId;
                    $multipleForm = new FormValidator(
                        'drag_drop',
                        'post',
                        '#',
                        '',
                        ['enctype' => 'multipart/form-data', 'id' => 'drag_drop']
                    );

                    $iconDelete = Display::return_icon('delete.png', get_lang('Delete'), [], ICON_SIZE_SMALL);
                    $multipleForm->addMultipleUpload($url);

                    $s .= '<script>
                        function setRemoveLink(dataContext) {
                            var removeLink = $("<a>", {
                                html: "&nbsp;'.addslashes($iconDelete).'",
                                href: "#",
                                click: function(e) {
                                  e.preventDefault();
                                  dataContext.parent().remove();
                                }
                            });
                            dataContext.append(removeLink);
                        }

                        $(function() {
                            $("#input_file_upload").bind("fileuploaddone", function (e, data) {
                                $.each(data.result.files, function (index, file) {
                                    // El backend ahora devuelve asset_id y url
                                    if (file.asset_id) {
                                        var input = $("<input>", {
                                            type: "hidden",
                                            name: "uploadAsset['.$questionId.'][]",
                                            value: file.asset_id
                                        });
                                        $(data.context.children()[index]).parent().append(input);
                                        // set the remove link
                                        setRemoveLink($(data.context.children()[index]).parent());
                                    }
                                });
                            });
                        });
                    </script>';
                    $sessionKey = 'upload_answer_assets_'.$questionId;
                    $assetIds = (array) ChamiloSession::read($sessionKey);

                    if (!empty($assetIds)) {
                        $icon = Display::return_icon('file_txt.gif');
                        $default = "";
                        $assetRepo = Container::getAssetRepository();
                        $basePath = rtrim(api_get_path(WEB_PATH), "/");

                        foreach ($assetIds as $id) {
                            try {
                                $asset = $assetRepo->find(\Symfony\Component\Uid\Uuid::fromRfc4122((string)$id));
                            } catch (\Throwable $e) {
                                $asset = null;
                            }
                            if (!$asset) { continue; }

                            $title = Security::remove_XSS($asset->getTitle());
                            $urlAsset = $basePath.$assetRepo->getAssetUrl($asset);

                            $default .= Display::tag(
                                "a",
                                Display::div(
                                    Display::div($icon, ['class' => 'col-sm-4'])
                                    . Display::div($title, ['class' => 'col-sm-5 file_name'])
                                    . Display::tag("input", "", [
                                        "type" => "hidden",
                                        "name" => "uploadAsset['.$questionId.'][]",
                                        "value" => (string)$id
                                    ])
                                    . Display::div("", ["class" => "col-sm-3"]),
                                    ["class" => "row"]
                                ),
                                ["target" => "_blank", "class" => "panel-image", "href" => $urlAsset]
                            );
                        }

                        $s .= '<script>
                            $(function() {
                                if ($("#files").length > 0) {
                                    $("#files").html("'.addslashes($default).'");
                                    var links = $("#files").children();
                                    links.each(function(index) {
                                        var dataContext = $(links[index]).find(".row");
                                        setRemoveLink(dataContext);
                                    });
                                }
                            });
                        </script>';
                    }

                    $s .= $multipleForm->returnForm();
                    break;
                case ORAL_EXPRESSION:
                    // Add nanog
                    //@todo pass this as a parameter
                    global $exercise_stat_info;
                    if (!empty($exercise_stat_info)) {
                        echo $objQuestionTmp->returnRecorder((int) $exercise_stat_info['exe_id']);
                        $generatedFile = self::getOralFileAudio($exercise_stat_info['exe_id'], $questionId);
                        if (!empty($generatedFile)) {
                            echo $generatedFile;
                        }
                    }

                    $form = new FormValidator('free_choice_'.$questionId);
                    $config = ['ToolbarSet' => 'TestFreeAnswer'];

                    $form->addHtml('<div id="'.'hide_description_'.$questionId.'_options" style="display: none;">');
                    $form->addHtmlEditor(
                        "choice[$questionId]",
                        null,
                        false,
                        false,
                        $config
                    );
                    $form->addHtml('</div>');
                    $s .= $form->returnForm();
                    break;
                case MULTIPLE_ANSWER_DROPDOWN:
                case MULTIPLE_ANSWER_DROPDOWN_COMBINATION:
                    if ($debug_mark_answer) {
                        $s .= '<p><strong>'
                            .(
                                MULTIPLE_ANSWER_DROPDOWN == $answerType
                                    ? '<span class="pull-right">'.get_lang('Score').'</span>'
                                    : ''
                            )
                            .get_lang('Correct answer').'</strong></p>';
                    }
                    break;
            }

            // Now navigate through the possible answers, using the max number of
            // answers for the question as a limiter
            $lines_count = 1; // a counter for matching-type answers
            if (MULTIPLE_ANSWER_TRUE_FALSE == $answerType ||
                MULTIPLE_ANSWER_COMBINATION_TRUE_FALSE == $answerType
            ) {
                $header = Display::tag('th', get_lang('Options'));
                foreach ($objQuestionTmp->options as $item) {
                    if (MULTIPLE_ANSWER_TRUE_FALSE == $answerType) {
                        if (in_array($item, $objQuestionTmp->options)) {
                            $header .= Display::tag('th', get_lang($item));
                        } else {
                            $header .= Display::tag('th', $item);
                        }
                    } else {
                        $header .= Display::tag('th', $item);
                    }
                }
                if ($show_comment) {
                    $header .= Display::tag('th', get_lang('Feedback'));
                }
                $s .= '<table class="table table-hover table-striped">';
                $s .= Display::tag(
                    'tr',
                    $header,
                    ['style' => 'text-align:start;']
                );
            } elseif (MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY == $answerType) {
                $header = Display::tag('th', get_lang('Options'), ['width' => '50%']);
                echo "
                <script>
                    function RadioValidator(question_id, answer_id)
                    {
                        var ShowAlert = '';
                        var typeRadioB = '';
                        var AllFormElements = window.document.getElementById('exercise_form').elements;

                        for (i = 0; i < AllFormElements.length; i++) {
                            if (AllFormElements[i].type == 'radio') {
                                var ThisRadio = AllFormElements[i].name;
                                var ThisChecked = 'No';
                                var AllRadioOptions = document.getElementsByName(ThisRadio);

                                for (x = 0; x < AllRadioOptions.length; x++) {
                                     if (AllRadioOptions[x].checked && ThisChecked == 'No') {
                                         ThisChecked = 'Yes';
                                         break;
                                     }
                                }

                                var AlreadySearched = ShowAlert.indexOf(ThisRadio);
                                if (ThisChecked == 'No' && AlreadySearched == -1) {
                                    ShowAlert = ShowAlert + ThisRadio;
                                }
                            }
                        }
                        if (ShowAlert != '') {

                        } else {
                            $('.question-validate-btn').removeAttr('disabled');
                        }
                    }

                    function handleRadioRow(event, question_id, answer_id) {
                        var t = event.target;
                        if (t && t.tagName == 'INPUT')
                            return;
                        while (t && t.tagName != 'TD') {
                            t = t.parentElement;
                        }
                        var r = t.getElementsByTagName('INPUT')[0];
                        r.click();
                        RadioValidator(question_id, answer_id);
                    }

                    $(function() {
                        var ShowAlert = '';
                        var typeRadioB = '';
                        var question_id = $('input[name=question_id]').val();
                        var AllFormElements = window.document.getElementById('exercise_form').elements;

                        for (i = 0; i < AllFormElements.length; i++) {
                            if (AllFormElements[i].type == 'radio') {
                                var ThisRadio = AllFormElements[i].name;
                                var ThisChecked = 'No';
                                var AllRadioOptions = document.getElementsByName(ThisRadio);

                                for (x = 0; x < AllRadioOptions.length; x++) {
                                    if (AllRadioOptions[x].checked && ThisChecked == 'No') {
                                        ThisChecked = \"Yes\";
                                        break;
                                    }
                                }

                                var AlreadySearched = ShowAlert.indexOf(ThisRadio);
                                if (ThisChecked == 'No' && AlreadySearched == -1) {
                                    ShowAlert = ShowAlert + ThisRadio;
                                }
                            }
                        }

                        if (ShowAlert != '') {
                             $('.question-validate-btn').attr('disabled', 'disabled');
                        } else {
                            $('.question-validate-btn').removeAttr('disabled');
                        }
                    });
                </script>";

                foreach ($objQuestionTmp->optionsTitle as $item) {
                    if (in_array($item, $objQuestionTmp->optionsTitle)) {
                        $properties = [];
                        if ('Answers' === $item) {
                            $properties['colspan'] = 2;
                            $properties['style'] = 'background-color: #F56B2A; color: #ffffff;';
                        } elseif ('DegreeOfCertaintyThatMyAnswerIsCorrect' === $item) {
                            $properties['colspan'] = 6;
                            $properties['style'] = 'background-color: #330066; color: #ffffff;';
                        }
                        $header .= Display::tag('th', get_lang($item), $properties);
                    } else {
                        $header .= Display::tag('th', $item);
                    }
                }

                if ($show_comment) {
                    $header .= Display::tag('th', get_lang('Feedback'));
                }

                $s .= '<table class="table table-hover table-striped data_table">';
                $s .= Display::tag('tr', $header, ['style' => 'text-align:start;']);

                // ajout de la 2eme ligne d'entête pour true/falss et les pourcentages de certitude
                $header1 = Display::tag('th', '&nbsp;');
                $cpt1 = 0;
                foreach ($objQuestionTmp->options as $item) {
                    $colorBorder1 = ($cpt1 == (count($objQuestionTmp->options) - 1))
                        ? '' : 'border-inline-end: solid #FFFFFF 1px;';
                    if ('True' === $item || 'False' === $item) {
                        $header1 .= Display::tag(
                            'th',
                            get_lang($item),
                            ['style' => 'background-color: #F7C9B4; color: black;'.$colorBorder1]
                        );
                    } else {
                        $header1 .= Display::tag(
                            'th',
                            $item,
                            ['style' => 'background-color: #e6e6ff; color: black;padding:5px; '.$colorBorder1]
                        );
                    }
                    $cpt1++;
                }
                if ($show_comment) {
                    $header1 .= Display::tag('th', '&nbsp;');
                }

                $s .= Display::tag('tr', $header1);

                // add explanation
                $header2 = Display::tag('th', '&nbsp;');
                $descriptionList = [
                    get_lang('I don\'t know the answer and I\'ve picked at random'),
                    get_lang('I am very unsure'),
                    get_lang('I am unsure'),
                    get_lang('I am pretty sure'),
                    get_lang('I am almost 100% sure'),
                    get_lang('I am totally sure'),
                ];
                $counter2 = 0;
                foreach ($objQuestionTmp->options as $item) {
                    if ('True' === $item || 'False' === $item) {
                        $header2 .= Display::tag('td',
                            '&nbsp;',
                            ['style' => 'background-color: #F7E1D7; color: black;border-inline-end: solid #FFFFFF 1px;']);
                    } else {
                        $color_border2 = ($counter2 == (count($objQuestionTmp->options) - 1)) ?
                            '' : 'border-inline-end: solid #FFFFFF 1px;font-size:11px;';
                        $header2 .= Display::tag(
                            'td',
                            nl2br($descriptionList[$counter2]),
                            ['style' => 'background-color: #EFEFFC; color: black; width: 110px; text-align:center;
                                vertical-align: top; padding:5px; '.$color_border2]);
                        $counter2++;
                    }
                }
                if ($show_comment) {
                    $header2 .= Display::tag('th', '&nbsp;');
                }
                $s .= Display::tag('tr', $header2);
            }

            if ($show_comment) {
                if (in_array(
                    $answerType,
                    [
                        MULTIPLE_ANSWER,
                        MULTIPLE_ANSWER_COMBINATION,
                        UNIQUE_ANSWER,
                        UNIQUE_ANSWER_IMAGE,
                        UNIQUE_ANSWER_NO_OPTION,
                        GLOBAL_MULTIPLE_ANSWER,
                    ]
                )) {
                    $header = Display::tag('th', get_lang('Options'));
                    if (EXERCISE_FEEDBACK_TYPE_END == $exercise->getFeedbackType()) {
                        $header .= Display::tag('th', get_lang('Feedback'));
                    }
                    $s .= '<table class="table table-hover table-striped">';
                    $s .= Display::tag(
                        'tr',
                        $header,
                        ['style' => 'text-align:start;']
                    );
                }
            }

            $matching_correct_answer = 0;
            $userChoiceList = [];
            if (!empty($user_choice)) {
                foreach ($user_choice as $item) {
                    $userChoiceList[] = $item['answer'];
                }
            }

            $hidingClass = '';
            if (READING_COMPREHENSION == $answerType) {
                /** @var ReadingComprehension */
                $objQuestionTmp->setExerciseType($exercise->selectType());
                $objQuestionTmp->processText($objQuestionTmp->selectDescription());
                $hidingClass = 'hide-reading-answers';
                $s .= Display::div(
                    $objQuestionTmp->selectTitle(),
                    ['class' => 'question_title '.$hidingClass]
                );
            }

            for ($answerId = 1; $answerId <= $nbrAnswers; $answerId++) {
                $answer = $objAnswerTmp->selectAnswer($answerId);
                $answerCorrect = $objAnswerTmp->isCorrect($answerId);
                $numAnswer = $objAnswerTmp->selectAutoId($answerId);
                $comment = $objAnswerTmp->selectComment($answerId);
                $attributes = [];

                switch ($answerType) {
                    case UNIQUE_ANSWER:
                    case UNIQUE_ANSWER_NO_OPTION:
                    case UNIQUE_ANSWER_IMAGE:
                    case READING_COMPREHENSION:
                        $input_id = 'choice-'.$questionId.'-'.$answerId;
                        if (isset($user_choice[0]['answer']) && $user_choice[0]['answer'] == $numAnswer) {
                            $attributes = [
                                'id' => $input_id,
                                'checked' => 1,
                                'selected' => 1,
                            ];
                        } else {
                            $attributes = ['id' => $input_id];
                        }

                        if ($debug_mark_answer) {
                            if ($answerCorrect) {
                                $attributes['checked'] = 'checked';
                                $attributes['selected'] = 1;
                            }
                        }

                        if ($show_comment) {
                            $s .= '<tr><td>';
                        }

                        if (UNIQUE_ANSWER_IMAGE == $answerType) {
                            if ($show_comment) {
                                if (empty($comment)) {
                                    $s .= '<div id="answer'.$questionId.$numAnswer.'"
                                            class="exercise-unique-answer-image text-center">';
                                } else {
                                    $s .= '<div id="answer'.$questionId.$numAnswer.'"
                                            class="exercise-unique-answer-image col-xs-6 col-sm-12 text-center">';
                                }
                            } else {
                                $s .= '<div id="answer'.$questionId.$numAnswer.'"
                                        class="exercise-unique-answer-image col-xs-6 col-md-3 text-center">';
                            }
                        }

                        if (UNIQUE_ANSWER_IMAGE != $answerType) {
                            $userStatus = STUDENT;
                            // Allows to do a remove_XSS in question of exersice with user status COURSEMANAGER
                            // see BT#18242
                            if (api_get_configuration_value('question_exercise_html_strict_filtering')) {
                                $userStatus = COURSEMANAGERLOWSECURITY;
                            }
                            $answer = Security::remove_XSS($answer, $userStatus);
                        }
                        $s .= Display::input(
                            'hidden',
                            'choice2['.$questionId.']',
                            '0'
                        );

                        $answer_input = null;
                        if (UNIQUE_ANSWER_IMAGE == $answerType) {
                            $attributes['style'] = 'display: none;';
                            $answer = '<div class="thumbnail">'.$answer.'</div>';
                        }

                        $answer_input .= '<label class="flex gap-2 items-center '.$hidingClass.'">';
                        $answer_input .= Display::input(
                            'radio',
                            'choice['.$questionId.']',
                            $numAnswer,
                            $attributes
                        );
                        $answer_input .= $answer;
                        $answer_input .= '</label>';

                        if (UNIQUE_ANSWER_IMAGE == $answerType) {
                            $answer_input .= "</div>";
                        }

                        if ($show_comment) {
                            $s .= $answer_input;
                            $s .= '</td>';
                            $s .= '<td>';
                            $s .= $comment;
                            $s .= '</td>';
                            $s .= '</tr>';
                        } else {
                            $s .= $answer_input;
                        }
                        break;
                    case MULTIPLE_ANSWER:
                    case MULTIPLE_ANSWER_TRUE_FALSE:
                    case GLOBAL_MULTIPLE_ANSWER:
                    case MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY:
                        $input_id = 'choice-'.$questionId.'-'.$answerId;
                        $userStatus = STUDENT;
                        // Allows to do a remove_XSS in question of exersice with user status COURSEMANAGER
                        // see BT#18242
                        if (api_get_setting('exercise.question_exercise_html_strict_filtering')) {
                            $userStatus = COURSEMANAGERLOWSECURITY;
                        }
                        $answer = Security::remove_XSS($answer, $userStatus);

                        if (in_array($numAnswer, $userChoiceList)) {
                            $attributes = [
                                'id' => $input_id,
                                'checked' => 1,
                                'selected' => 1,
                            ];
                        } else {
                            $attributes = ['id' => $input_id];
                        }

                        if ($debug_mark_answer) {
                            if ($answerCorrect) {
                                $attributes['checked'] = 'checked';
                                $attributes['selected'] = 1;
                            }
                        }

                        if (MULTIPLE_ANSWER == $answerType || GLOBAL_MULTIPLE_ANSWER == $answerType) {
                            $s .= '<input type="hidden" name="choice2['.$questionId.']" value="0" />';
                            $answer_input = '<label class="flex gap-2 items-center">';
                            $answer_input .= Display::input(
                                'checkbox',
                                'choice['.$questionId.']['.$numAnswer.']',
                                $numAnswer,
                                $attributes
                            );
                            $answer_input .= $answer;
                            $answer_input .= '</label>';

                            if ($show_comment) {
                                $s .= '<tr><td>';
                                $s .= $answer_input;
                                $s .= '</td>';
                                $s .= '<td>';
                                $s .= $comment;
                                $s .= '</td>';
                                $s .= '</tr>';
                            } else {
                                $s .= $answer_input;
                            }
                        } elseif (MULTIPLE_ANSWER_TRUE_FALSE == $answerType) {
                            $myChoice = [];
                            if (!empty($userChoiceList)) {
                                foreach ($userChoiceList as $item) {
                                    $item = explode(':', $item);
                                    if (!empty($item)) {
                                        $myChoice[$item[0]] = isset($item[1]) ? $item[1] : '';
                                    }
                                }
                            }

                            $s .= '<tr>';
                            $s .= Display::tag('td', $answer);

                            if (!empty($quizQuestionOptions)) {
                                $j = 1;
                                foreach ($quizQuestionOptions as $id => $item) {
                                    if (isset($myChoice[$numAnswer]) && $item['iid'] == $myChoice[$numAnswer]) {
                                        $attributes = [
                                            'checked' => 1,
                                            'selected' => 1,
                                        ];
                                    } else {
                                        $attributes = [];
                                    }

                                    if ($debug_mark_answer) {
                                        if ($j == $answerCorrect) {
                                            $attributes['checked'] = 'checked';
                                            $attributes['selected'] = 1;
                                        }
                                    }
                                    $s .= Display::tag(
                                        'td',
                                        Display::input(
                                            'radio',
                                            'choice['.$questionId.']['.$numAnswer.']',
                                            $item['iid'],
                                            $attributes
                                        ),
                                        ['style' => '']
                                    );
                                    $j++;
                                }
                            }

                            if ($show_comment) {
                                $s .= '<td>';
                                $s .= $comment;
                                $s .= '</td>';
                            }
                            $s .= '</tr>';
                        } elseif (MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY == $answerType) {
                            $myChoice = [];
                            if (!empty($userChoiceList)) {
                                foreach ($userChoiceList as $item) {
                                    $item = explode(':', $item);
                                    $myChoice[$item[0]] = $item[1];
                                }
                            }
                            $myChoiceDegreeCertainty = [];
                            if (!empty($userChoiceList)) {
                                foreach ($userChoiceList as $item) {
                                    $item = explode(':', $item);
                                    $myChoiceDegreeCertainty[$item[0]] = $item[2];
                                }
                            }
                            $s .= '<tr>';
                            $s .= Display::tag('td', $answer);

                            if (!empty($quizQuestionOptions)) {
                                $j = 1;
                                foreach ($quizQuestionOptions as $id => $item) {
                                    if (isset($myChoice[$numAnswer]) && $id == $myChoice[$numAnswer]) {
                                        $attributes = ['checked' => 1, 'selected' => 1];
                                    } else {
                                        $attributes = [];
                                    }
                                    $attributes['onChange'] = 'RadioValidator('.$questionId.', '.$numAnswer.')';

                                    // radio button selection
                                    if (isset($myChoiceDegreeCertainty[$numAnswer]) &&
                                        $id == $myChoiceDegreeCertainty[$numAnswer]
                                    ) {
                                        $attributes1 = ['checked' => 1, 'selected' => 1];
                                    } else {
                                        $attributes1 = [];
                                    }

                                    $attributes1['onChange'] = 'RadioValidator('.$questionId.', '.$numAnswer.')';

                                    if ($debug_mark_answer) {
                                        if ($j == $answerCorrect) {
                                            $attributes['checked'] = 'checked';
                                            $attributes['selected'] = 1;
                                        }
                                    }

                                    if ('True' == $item['title'] || 'False' == $item['title']) {
                                        $s .= Display::tag('td',
                                            Display::input('radio',
                                                'choice['.$questionId.']['.$numAnswer.']',
                                                $id,
                                                $attributes
                                            ),
                                            ['style' => 'text-align:center; background-color:#F7E1D7;',
                                                'onclick' => 'handleRadioRow(event, '.
                                                    $questionId.', '.
                                                    $numAnswer.')',
                                            ]
                                        );
                                    } else {
                                        $s .= Display::tag('td',
                                            Display::input('radio',
                                                'choiceDegreeCertainty['.$questionId.']['.$numAnswer.']',
                                                $id,
                                                $attributes1
                                            ),
                                            ['style' => 'text-align:center; background-color:#EFEFFC;',
                                                'onclick' => 'handleRadioRow(event, '.
                                                    $questionId.', '.
                                                    $numAnswer.')',
                                            ]
                                        );
                                    }
                                    $j++;
                                }
                            }

                            if ($show_comment) {
                                $s .= '<td>';
                                $s .= $comment;
                                $s .= '</td>';
                            }
                            $s .= '</tr>';
                        }
                        break;
                    case MULTIPLE_ANSWER_COMBINATION:
                        // multiple answers
                        $input_id = 'choice-'.$questionId.'-'.$answerId;

                        if (in_array($numAnswer, $userChoiceList)) {
                            $attributes = [
                                'id' => $input_id,
                                'checked' => 1,
                                'selected' => 1,
                            ];
                        } else {
                            $attributes = ['id' => $input_id];
                        }

                        if ($debug_mark_answer) {
                            if ($answerCorrect) {
                                $attributes['checked'] = 'checked';
                                $attributes['selected'] = 1;
                            }
                        }

                        $userStatus = STUDENT;
                        // Allows to do a remove_XSS in question of exersice with user status COURSEMANAGER
                        // see BT#18242
                        if (api_get_configuration_value('question_exercise_html_strict_filtering')) {
                            $userStatus = COURSEMANAGERLOWSECURITY;
                        }
                        $answer = Security::remove_XSS($answer, $userStatus);
                        $answer_input = '<input type="hidden" name="choice2['.$questionId.']" value="0" />';
                        $answer_input .= '<label class="checkbox">';
                        $answer_input .= Display::input(
                            'checkbox',
                            'choice['.$questionId.']['.$numAnswer.']',
                            1,
                            $attributes
                        );
                        $answer_input .= $answer;
                        $answer_input .= '</label>';

                        if ($show_comment) {
                            $s .= '<tr>';
                            $s .= '<td>';
                            $s .= $answer_input;
                            $s .= '</td>';
                            $s .= '<td>';
                            $s .= $comment;
                            $s .= '</td>';
                            $s .= '</tr>';
                        } else {
                            $s .= $answer_input;
                        }
                        break;
                    case MULTIPLE_ANSWER_COMBINATION_TRUE_FALSE:
                        $s .= '<input type="hidden" name="choice2['.$questionId.']" value="0" />';
                        $myChoice = [];
                        if (!empty($userChoiceList)) {
                            foreach ($userChoiceList as $item) {
                                $item = explode(':', $item);
                                if (isset($item[1]) && isset($item[0])) {
                                    $myChoice[$item[0]] = $item[1];
                                }
                            }
                        }
                        $userStatus = STUDENT;
                        // Allows to do a remove_XSS in question of exersice with user status COURSEMANAGER
                        // see BT#18242
                        if (api_get_configuration_value('question_exercise_html_strict_filtering')) {
                            $userStatus = COURSEMANAGERLOWSECURITY;
                        }
                        $answer = Security::remove_XSS($answer, $userStatus);
                        $s .= '<tr>';
                        $s .= Display::tag('td', $answer);
                        foreach ($objQuestionTmp->options as $key => $item) {
                            if (isset($myChoice[$numAnswer]) && $key == $myChoice[$numAnswer]) {
                                $attributes = [
                                    'checked' => 1,
                                    'selected' => 1,
                                ];
                            } else {
                                $attributes = [];
                            }

                            if ($debug_mark_answer) {
                                if ($key == $answerCorrect) {
                                    $attributes['checked'] = 'checked';
                                    $attributes['selected'] = 1;
                                }
                            }
                            $s .= Display::tag(
                                'td',
                                Display::input(
                                    'radio',
                                    'choice['.$questionId.']['.$numAnswer.']',
                                    $key,
                                    $attributes
                                )
                            );
                        }

                        if ($show_comment) {
                            $s .= '<td>';
                            $s .= $comment;
                            $s .= '</td>';
                        }
                        $s .= '</tr>';
                        break;
                    case FILL_IN_BLANKS:
                    case FILL_IN_BLANKS_COMBINATION:
                        // display the question, with field empty, for student to fill it,
                        // or filled to display the answer in the Question preview of the exercise/admin.php page
                        $displayForStudent = true;
                        $listAnswerInfo = FillBlanks::getAnswerInfo($answer);
                        // Correct answers
                        $correctAnswerList = $listAnswerInfo['words'];
                        // Student's answer
                        $studentAnswerList = [];
                        if (isset($user_choice[0]['answer'])) {
                            $arrayStudentAnswer = FillBlanks::getAnswerInfo(
                                FillBlanks::escapeBrokenOutStudentText($user_choice[0]['answer']),
                                true
                            );
                            $studentAnswerList = $arrayStudentAnswer['student_answer'];
                        }

                        // If the question must be shown with the answer (in page exercise/admin.php)
                        // for teacher preview set the student-answer to the correct answer
                        if ($debug_mark_answer) {
                            $studentAnswerList = $correctAnswerList;
                            $displayForStudent = false;
                        }

                        if (!empty($correctAnswerList) && !empty($studentAnswerList)) {
                            $answer = '';
                            for ($i = 0; $i < count($listAnswerInfo['common_words']) - 1; $i++) {
                                // display the common word
                                $answer .= $listAnswerInfo['common_words'][$i];
                                // display the blank word
                                $correctItem = $listAnswerInfo['words'][$i];
                                if (isset($studentAnswerList[$i])) {
                                    // If student already started this test and answered this question,
                                    // fill the blank with his previous answers
                                    // may be "" if student viewed the question, but did not fill the blanks
                                    $correctItem = $studentAnswerList[$i];
                                }
                                $attributes['style'] = 'width:'.$listAnswerInfo['input_size'][$i].'px';
                                $answer .= FillBlanks::getFillTheBlankHtml(
                                    $current_item,
                                    $questionId,
                                    $correctItem,
                                    $attributes,
                                    $answer,
                                    $listAnswerInfo,
                                    $displayForStudent,
                                    $i
                                );
                            }
                            // display the last common word
                            $answer .= $listAnswerInfo['common_words'][$i];
                        } else {
                            // display empty [input] with the right width for student to fill it
                            $answer = '';
                            for ($i = 0; $i < count($listAnswerInfo['common_words']) - 1; $i++) {
                                // display the common words
                                $answer .= $listAnswerInfo['common_words'][$i];
                                // display the blank word
                                $attributes['style'] = 'width:'.$listAnswerInfo['input_size'][$i].'px';
                                $answer .= FillBlanks::getFillTheBlankHtml(
                                    $current_item,
                                    $questionId,
                                    '',
                                    $attributes,
                                    $answer,
                                    $listAnswerInfo,
                                    $displayForStudent,
                                    $i
                                );
                            }
                            // display the last common word
                            $answer .= $listAnswerInfo['common_words'][$i];
                        }
                        $s .= $answer;
                        break;
                    case CALCULATED_ANSWER:
                        /*
                         * In the CALCULATED_ANSWER test
                         * you mustn't have [ and ] in the textarea
                         * you mustn't have @@ in the textarea
                         * the text to find mustn't be empty or contains only spaces
                         * the text to find mustn't contains HTML tags
                         * the text to find mustn't contains char "
                         */
                        if (null !== $origin) {
                            global $exe_id;
                            $exe_id = (int) $exe_id;
                            $rowLastAttempt = Container::getEntityManager()->createQueryBuilder()
                                ->select('a.answer AS answer')
                                ->from(TrackEAttempt::class, 'a')
                                ->where('IDENTITY(a.trackExercise) = :exeId')
                                ->andWhere('a.questionId = :questionId')
                                ->orderBy('a.id', 'ASC')
                                ->setMaxResults(1)
                                ->setParameter('exeId', $exe_id)
                                ->setParameter('questionId', (int) $questionId)
                                ->getQuery()
                                ->getOneOrNullResult();

                            $answer = null;
                            if (isset($rowLastAttempt['answer'])) {
                                $answer = $rowLastAttempt['answer'];
                            }

                            if (empty($answer)) {
                                $_SESSION['calculatedAnswerId'][$questionId] = mt_rand(
                                    1,
                                    $nbrAnswers
                                );
                                $answer = $objAnswerTmp->selectAnswer(
                                    $_SESSION['calculatedAnswerId'][$questionId]
                                );
                            }
                        }

                        [$answer] = explode('@@', $answer);
                        // $correctAnswerList array of array with correct anwsers 0=> [0=>[\p] 1=>[plop]]
                        api_preg_match_all(
                            '/\[[^]]+\]/',
                            $answer,
                            $correctAnswerList
                        );

                        // get student answer to display it if student go back
                        // to previous calculated answer question in a test
                        if (isset($user_choice[0]['answer'])) {
                            api_preg_match_all(
                                '/\[[^]]+\]/',
                                $answer,
                                $studentAnswerList
                            );
                            $studentAnswerListToClean = $studentAnswerList[0];
                            $studentAnswerList = [];

                            $maxStudents = count($studentAnswerListToClean);
                            for ($i = 0; $i < $maxStudents; $i++) {
                                $answerCorrected = $studentAnswerListToClean[$i];
                                $answerCorrected = api_preg_replace(
                                    '| / <font color="green"><b>.*$|',
                                    '',
                                    $answerCorrected
                                );
                                $answerCorrected = api_preg_replace(
                                    '/^\[/',
                                    '',
                                    $answerCorrected
                                );
                                $answerCorrected = api_preg_replace(
                                    '|^<font color="red"><s>|',
                                    '',
                                    $answerCorrected
                                );
                                $answerCorrected = api_preg_replace(
                                    '|</s></font>$|',
                                    '',
                                    $answerCorrected
                                );
                                $answerCorrected = '['.$answerCorrected.']';
                                $studentAnswerList[] = $answerCorrected;
                            }
                        }

                        // If display preview of answer in test view for exemple,
                        // set the student answer to the correct answers
                        if ($debug_mark_answer) {
                            // contain the rights answers surronded with brackets
                            $studentAnswerList = $correctAnswerList[0];
                        }

                        /*
                        Split the response by bracket
                        tabComments is an array with text surrounding the text to find
                        we add a space before and after the answerQuestion to be sure to
                        have a block of text before and after [xxx] patterns
                        so we have n text to find ([xxx]) and n+1 block of texts before,
                        between and after the text to find
                        */
                        $tabComments = api_preg_split(
                            '/\[[^]]+\]/',
                            ' '.$answer.' '
                        );
                        if (!empty($correctAnswerList) && !empty($studentAnswerList)) {
                            $answer = '';
                            $i = 0;
                            foreach ($studentAnswerList as $studentItem) {
                                // Remove surronding brackets
                                $studentResponse = api_substr(
                                    $studentItem,
                                    1,
                                    api_strlen($studentItem) - 2
                                );
                                $size = strlen($studentItem);
                                $attributes['class'] = self::detectInputAppropriateClass($size);
                                $answer .= $tabComments[$i].
                                    Display::input(
                                        'text',
                                        "choice[$questionId][]",
                                        $studentResponse,
                                        $attributes
                                    );
                                $i++;
                            }
                            $answer .= $tabComments[$i];
                        } else {
                            // display exercise with empty input fields
                            // every [xxx] are replaced with an empty input field
                            foreach ($correctAnswerList[0] as $item) {
                                $size = strlen($item);
                                $attributes['class'] = self::detectInputAppropriateClass($size);
                                if (EXERCISE_FEEDBACK_TYPE_POPUP == $exercise->getFeedbackType()) {
                                    $attributes['id'] = "question_$questionId";
                                    $attributes['class'] .= ' checkCalculatedQuestionOnEnter ';
                                }

                                $answer = str_replace(
                                    $item,
                                    Display::input(
                                        'text',
                                        "choice[$questionId][]",
                                        '',
                                        $attributes
                                    ),
                                    $answer
                                );
                            }
                        }
                        if (null !== $origin) {
                            $s = $answer;
                            break;
                        } else {
                            $s .= $answer;
                        }
                        break;
                    case MATCHING:
                    case MATCHING_COMBINATION:
                        // matching type, showing suggestions and answers
                        // TODO: replace $answerId by $numAnswer
                        if (0 != $answerCorrect) {
                            // only show elements to be answered (not the contents of
                            // the select boxes, who are correct = 0)
                            $s .= '<tr><td width="45%" valign="top">';
                            $parsed_answer = $answer;
                            // Left part questions
                            $s .= '<p class="indent">'.$lines_count.'.&nbsp;'.$parsed_answer.'</p></td>';
                            // Middle part (matches selects)
                            // Id of select is # question + # of option
                            $s .= '<td width="10%" valign="top" align="center">
                                <div class="select-matching">
                                <select
                                    class="form-control"
                                    id="choice_id_'.$current_item.'_'.$lines_count.'"
                                    name="choice['.$questionId.']['.$numAnswer.']">';

                            // fills the list-box
                            foreach ($select_items as $key => $val) {
                                // set $debug_mark_answer to true at function start to
                                // show the correct answer with a suffix '-x'
                                $selected = '';
                                if ($debug_mark_answer) {
                                    if ($val['id'] == $answerCorrect) {
                                        $selected = 'selected="selected"';
                                    }
                                }
                                //$user_choice_array_position
                                if (isset($user_choice_array_position[$numAnswer]) &&
                                    $val['id'] == $user_choice_array_position[$numAnswer]
                                ) {
                                    $selected = 'selected="selected"';
                                }
                                $s .= '<option value="'.$val['id'].'" '.$selected.'>'.$val['letter'].'</option>';
                            }

                            $s .= '</select></div></td><td width="5%" class="separate">&nbsp;</td>';
                            $s .= '<td width="40%" valign="top" >';
                            if (isset($select_items[$lines_count])) {
                                $s .= '<div class="text-end">
                                        <p class="indent">'.
                                    $select_items[$lines_count]['letter'].'.&nbsp; '.
                                    $select_items[$lines_count]['answer'].'
                                        </p>
                                        </div>';
                            } else {
                                $s .= '&nbsp;';
                            }
                            $s .= '</td>';
                            $s .= '</tr>';
                            $lines_count++;
                            // If the left side of the "matching" has been completely
                            // shown but the right side still has values to show...
                            if (($lines_count - 1) == $num_suggestions) {
                                // if it remains answers to shown at the right side
                                while (isset($select_items[$lines_count])) {
                                    $s .= '<tr>
                                      <td colspan="2"></td>
                                      <td valign="top">';
                                    $s .= '<b>'.$select_items[$lines_count]['letter'].'.</b> '.
                                        $select_items[$lines_count]['answer'];
                                    $s .= "</td>
                                </tr>";
                                    $lines_count++;
                                }
                            }
                            $matching_correct_answer++;
                        }
                        break;
                    case DRAGGABLE:
                        if ($answerCorrect) {
                            $windowId = $questionId.'_'.$lines_count;
                            $s .= '<li class="touch-items" id="'.$windowId.'">';
                            $s .= Display::div(
                                $answer,
                                [
                                    'id' => "window_$windowId",
                                    'class' => "window{$questionId}_question_draggable exercise-draggable-answer-option",
                                ]
                            );

                            $draggableSelectOptions = [];
                            $selectedValue = 0;
                            $selectedIndex = 0;
                            if ($user_choice) {
                                foreach ($user_choice as $userChoiceKey => $chosen) {
                                    $userChoiceKey++;
                                    if ($lines_count != $userChoiceKey) {
                                        continue;
                                    }
                                    /*if ($answerCorrect != $chosen['answer']) {
                                        continue;
                                    }*/
                                    $selectedValue = $chosen['answer'];
                                }
                            }
                            foreach ($select_items as $key => $select_item) {
                                $draggableSelectOptions[$select_item['id']] = $select_item['letter'];
                            }

                            foreach ($draggableSelectOptions as $value => $text) {
                                if ($value == $selectedValue) {
                                    break;
                                }
                                $selectedIndex++;
                            }

                            $s .= Display::select(
                                "choice[$questionId][$numAnswer]",
                                $draggableSelectOptions,
                                $selectedValue,
                                [
                                    'id' => "window_{$windowId}_select",
                                    'class' => 'select_option hidden',
                                ],
                                false
                            );

                            if ($selectedValue && $selectedIndex) {
                                $s .= "
                                    <script>
                                        $(function() {
                                            DraggableAnswer.deleteItem(
                                                $('#{$questionId}_$lines_count'),
                                                $('#drop_{$questionId}_{$selectedIndex}')
                                            );
                                        });
                                    </script>
                                ";
                            }

                            if (isset($select_items[$lines_count])) {
                                $s .= Display::div(
                                    Display::tag(
                                        'b',
                                        $select_items[$lines_count]['letter']
                                    ).$select_items[$lines_count]['answer'],
                                    [
                                        'id' => "window_{$windowId}_answer",
                                        'class' => 'hidden',
                                    ]
                                );
                            } else {
                                $s .= '&nbsp;';
                            }

                            $lines_count++;
                            if (($lines_count - 1) == $num_suggestions) {
                                while (isset($select_items[$lines_count])) {
                                    $s .= Display::tag('b', $select_items[$lines_count]['letter']);
                                    $s .= $select_items[$lines_count]['answer'];
                                    $lines_count++;
                                }
                            }

                            $matching_correct_answer++;
                            $s .= '</li>';
                        }
                        break;
                    case MATCHING_DRAGGABLE:
                    case MATCHING_DRAGGABLE_COMBINATION:
                        if (1 == $answerId) {
                            echo $objAnswerTmp->getJs();
                        }
                        if (0 != $answerCorrect) {
                            $windowId = "{$questionId}_{$lines_count}";
                            $s .= <<<HTML
                            <tr>
                                <td width="45%">
                                    <div id="window_{$windowId}"
                                        class="window window_left_question window{$questionId}_question">
                                        <strong>$lines_count.</strong>
                                        $answer
                                    </div>
                                </td>
                                <td width="10%">
HTML;

                            $draggableSelectOptions = [];
                            $selectedValue = 0;
                            $selectedIndex = 0;

                            if ($user_choice) {
                                foreach ($user_choice as $chosen) {
                                    if ($numAnswer == $chosen['position']) {
                                        $selectedValue = $chosen['answer'];
                                        break;
                                    }
                                }
                            }

                            foreach ($select_items as $key => $selectItem) {
                                $draggableSelectOptions[$selectItem['id']] = $selectItem['letter'];
                            }

                            foreach ($draggableSelectOptions as $value => $text) {
                                if ($value == $selectedValue) {
                                    break;
                                }
                                $selectedIndex++;
                            }

                            $s .= Display::select(
                                "choice[$questionId][$numAnswer]",
                                $draggableSelectOptions,
                                $selectedValue,
                                [
                                    'id' => "window_{$windowId}_select",
                                    'class' => 'hidden',
                                ],
                                false
                            );

                            if (!empty($answerCorrect) && !empty($selectedValue)) {
                                // Show connect if is not freeze (question preview)
                                if (!$freeze) {
                                    $s .= "
                                        <script>
                                            $(function() {
                                                MatchingDraggable.instances['$questionId'].connect({
                                                    source: 'window_$windowId',
                                                    target: 'window_{$questionId}_{$selectedIndex}_answer',
                                                    endpoint: ['Dot', {radius: 12}],
                                                    anchors: ['RightMiddle', 'LeftMiddle'],
                                                    paintStyle: {stroke: '#8A8888', strokeWidth: 8},
                                                    connector: [
                                                        MatchingDraggable.connectorType,
                                                        {curvines: MatchingDraggable.curviness}
                                                    ]
                                                });
                                            });
                                        </script>
                                    ";
                                }
                            }

                            $s .= '</td><td width="45%">';
                            if (isset($select_items[$lines_count])) {
                                $s .= <<<HTML
                                <div id="window_{$windowId}_answer" class="window window_right_question">
                                    <strong>{$select_items[$lines_count]['letter']}.</strong>
                                    {$select_items[$lines_count]['answer']}
                                </div>
HTML;
                            } else {
                                $s .= '&nbsp;';
                            }

                            $s .= '</td></tr>';
                            $lines_count++;
                            if (($lines_count - 1) == $num_suggestions) {
                                while (isset($select_items[$lines_count])) {
                                    $s .= <<<HTML
                                    <tr>
                                        <td colspan="2"></td>
                                        <td>
                                            <strong>{$select_items[$lines_count]['letter']}</strong>
                                            {$select_items[$lines_count]['answer']}
                                        </td>
                                    </tr>
HTML;
                                    $lines_count++;
                                }
                            }
                            $matching_correct_answer++;
                        }
                        break;
                    case MULTIPLE_ANSWER_DROPDOWN:
                    case MULTIPLE_ANSWER_DROPDOWN_COMBINATION:
                        if ($debug_mark_answer && $answerCorrect) {
                            $s .= '<p>'
                                .(
                                    MULTIPLE_ANSWER_DROPDOWN == $answerType
                                        ? '<span class="pull-right">'.$objAnswerTmp->weighting[$answerId].'</span>'
                                        : ''
                                )
                                .Display::returnFontAwesomeIcon('check-square-o', '', true);
                            $s .= Security::remove_XSS($objAnswerTmp->answer[$answerId]).'</p>';
                        }
                        break;
                }
            }

            if (in_array($answerType, [MULTIPLE_ANSWER_DROPDOWN, MULTIPLE_ANSWER_DROPDOWN_COMBINATION]) && !$debug_mark_answer) {
                $userChoiceList = array_unique($userChoiceList);
                $input_id = "choice-$questionId";
                $clear_id = "clear-$questionId";

                $s .= Display::input('hidden', "choice2[$questionId]", '0')
                    .'<div class="mb-4">'
                    .'<div class="flex items-center justify-between mb-2">'
                    .'<label for="'.$input_id.'" class="text-sm font-medium text-gray-90">'
                    .get_lang('Please select an option')
                    .'</label>'
                    .'<button type="button" id="'.$clear_id.'" '
                    .'class="inline-flex items-center gap-2 rounded-md px-3 py-1.5 text-sm font-medium '
                    .'bg-primary text-white hover:opacity-90 border border-primary">'
                    .'<span class="fa fa-times" aria-hidden="true"></span>'
                    .'<span>'.get_lang('Clear').'</span>'
                    .'</button>'
                    .'</div>'
                    .Display::select(
                        "choice[$questionId][]",
                        $selectableOptions,
                        $userChoiceList,
                        [
                            'id'       => $input_id,
                            'multiple' => 'multiple',
                            'class'    => 'w-full', // full width before Select2 mounts
                        ],
                        false
                    )
                    .'</div>'
                    .'<script>
            $(function () {
                var $el = $("#'.$input_id.'");
                if (!$.fn.select2) return;

                $el.select2({
                    width: "100%",
                    placeholder: { id: "-2", text: "'.get_lang('None').'" },
                    allowClear: true,
                    selectOnClose: false,
                    containerCssClass: "select2-tw",
                    selectionCssClass: "select2-tw",
                    dropdownCssClass: "select2-tw-dd"
                });

                $("#'.$clear_id.'").on("click", function(e){
                    e.preventDefault();
                    $el.val(null).trigger("change");
                });
            });
        </script>';
            }

            if ($show_comment) {
                $s .= '</table>';
            } elseif (in_array(
                $answerType,
                [
                    MATCHING,
                    MATCHING_COMBINATION,
                    MATCHING_DRAGGABLE,
                    MATCHING_DRAGGABLE_COMBINATION,
                    UNIQUE_ANSWER_NO_OPTION,
                    MULTIPLE_ANSWER_TRUE_FALSE,
                    MULTIPLE_ANSWER_COMBINATION_TRUE_FALSE,
                    MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY,
                ]
            )) {
                $s .= '</table>';
            }

            if (DRAGGABLE == $answerType) {
                $isVertical = 'v' == $objQuestionTmp->extra;
                $s .= "</ul></div>";
                $counterAnswer = 1;
                $s .= '<div class="question-answer__items question-answer__items--'.($isVertical ? 'vertical' : 'horizontal').'">';
                for ($answerId = 1; $answerId <= $nbrAnswers; $answerId++) {
                    $answerCorrect = $objAnswerTmp->isCorrect($answerId);
                    $windowId = $questionId.'_'.$counterAnswer;
                    if ($answerCorrect) {
                        $s .= '<div class="droppable-item '.($isVertical ? 'w-full' : '').' flex items-center justify-between p-4 mb-4 bg-gray-20 rounded-md">';
                        $s .= '<span class="number text-lg font-bold">'.$counterAnswer.'</span>';
                        $s .= '<div id="drop_'.$windowId.'" class="droppable border-2 border-dashed border-gray-50 p-4 bg-white rounded-md"></div>';
                        $s .= '</div>';
                        $counterAnswer++;
                    }
                }

                $s .= '</div>';
//                $s .= '</div>';
            }

            if (in_array($answerType, [MATCHING, MATCHING_COMBINATION, MATCHING_DRAGGABLE, MATCHING_DRAGGABLE_COMBINATION])) {
                $s .= '</div>'; //drag_question
            }

            $s .= '</div>'; //question_options row

            // destruction of the Answer object
            unset($objAnswerTmp);
            // destruction of the Question object
            unset($objQuestionTmp);
            if ('export' == $origin) {
                return $s;
            }
            echo $s;
        } elseif (in_array($answerType, [HOT_SPOT, HOT_SPOT_DELINEATION, HOT_SPOT_COMBINATION])) {
            global $exe_id;
            $questionDescription = $objQuestionTmp->selectDescription();
            // Get the answers, make a list
            $objAnswerTmp = new Answer($questionId, $course_id);
            $nbrAnswers = $objAnswerTmp->selectNbrAnswers();

            // get answers of hotpost
            $answers_hotspot = [];
            for ($answerId = 1; $answerId <= $nbrAnswers; $answerId++) {
                $answers = $objAnswerTmp->selectAnswerByAutoId(
                    $objAnswerTmp->selectAutoId($answerId)
                );
                $answers_hotspot[$answers['iid']] = $objAnswerTmp->selectAnswer(
                    $answerId
                );
            }

            $answerList = '';
            $hotspotColor = 0;
            if (HOT_SPOT_DELINEATION != $answerType) {
                $answerList = '
        <div class="card p-4 rounded-md border border-gray-25">
            <h5 class="font-bold text-lg mb-2 text-primary">'.get_lang('Image zones').'</h5>
            <ol class="list-decimal ms-6 space-y-2 text-primary">
        ';

                if (!empty($answers_hotspot)) {
                    Session::write("hotspot_ordered$questionId", array_keys($answers_hotspot));
                    foreach ($answers_hotspot as $value) {
                        $answerList .= '<li class="flex items-center space-x-2">';
                        if ($freeze) {
                            $answerList .= '<span class="text-support-5 fa fa-square" aria-hidden="true"></span>';
                        }
                        $answerList .= '<span>'.$value.'</span>';
                        $answerList .= '</li>';
                        $hotspotColor++;
                    }
                }

                $answerList .= '
                        </ol>
                    </div>
                ';
            }
            if ($freeze) {
                $relPath = api_get_path(WEB_CODE_PATH);
                $hotspotCidReqQueryParams = json_encode(
                    api_get_cidreq_params(
                        api_get_course_int_id(),
                        api_get_session_id(),
                        api_get_group_id()
                    ),
                    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
                );
                echo "
        <div class=\"w-100\">
                $answerList
            </div>
        <div class=\"flex space-x-4\">
            <div class=\"w-100\">
                <div id=\"hotspot-preview-$questionId\" class=\"bg-gray-10 w-full bg-center bg-no-repeat bg-contain border border-gray-25\"></div>
            </div>
        </div>
        <script>
            new ".(in_array($answerType, [HOT_SPOT, HOT_SPOT_COMBINATION]) ? "HotspotQuestion" : "DelineationQuestion")."({
                questionId: $questionId,
                exerciseId: $exerciseId,
                exeId: 0,
                selector: '#hotspot-preview-$questionId',
                for: 'preview',
                relPath: '$relPath',
                cidReqQueryParams: $hotspotCidReqQueryParams
            });
        </script>
    ";
                return;
            }

            if (!$only_questions) {
                if ($show_title) {
                    if ($exercise->display_category_name) {
                        TestCategory::displayCategoryAndTitle($objQuestionTmp->id);
                    }
                    echo $objQuestionTmp->getTitleToDisplay($exercise, $current_item);
                }

                //@todo I need to the get the feedback type
                echo <<<HOTSPOT
        <input type="hidden" name="hidden_hotspot_id" value="$questionId" />
        <div class="exercise_questions">
            $questionDescription
            <div class="mb-4">
              $answerList
            </div>
            <div class="flex space-x-4">
HOTSPOT;
            }

            $relPath = api_get_path(WEB_CODE_PATH);
            $hotspotCidReqQueryParams = json_encode(
                api_get_cidreq_params(
                    api_get_course_int_id(),
                    api_get_session_id(),
                    api_get_group_id()
                ),
                JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
            );
            $s .= "<div>
           <div class=\"hotspot-image bg-gray-10 border border-gray-25 bg-center bg-no-repeat bg-contain\"></div>
            <script>
                $(function() {
                    new ".(HOT_SPOT_DELINEATION == $answerType ? 'DelineationQuestion' : 'HotspotQuestion')."({
                        questionId: $questionId,
                        exerciseId: $exerciseId,
                        exeId: 0,
                        selector: '#question_div_' + $questionId + ' .hotspot-image',
                        for: 'user',
                        relPath: '$relPath',
                        cidReqQueryParams: $hotspotCidReqQueryParams
                    });
                });
            </script>
        </div>
    ";

            echo <<<HOTSPOT
        $s
    </div>
</div>
HOTSPOT;
        } elseif (ANNOTATION == $answerType) {
            global $exe_id;
            $relPath = api_get_path(WEB_CODE_PATH);
            if (api_is_platform_admin() || api_is_course_admin()) {
                $questionRepo = Container::getQuestionRepository();
                $questionEntity = $questionRepo->find($questionId);
                if ($freeze) {
                    echo '
            <div id="annotation-canvas-'.$questionId.'" class="annotation-canvas center-block"></div>
            <script>
                AnnotationQuestion({
                    questionId: '.(int)$questionId.',
                    exerciseId: 0,
                    relPath: \''.$relPath.'\',
                    courseId: '.(int)$course_id.',
                    mode: "preview"
                });
            </script>
        ';
                    return 0;
                }
            }

            if (!$only_questions) {
                if ($show_title) {
                    if ($exercise->display_category_name) {
                        TestCategory::displayCategoryAndTitle($objQuestionTmp->id);
                    }
                    echo $objQuestionTmp->getTitleToDisplay($exercise, $current_item);
                }

                echo '
                    <input type="hidden" name="hidden_hotspot_id" value="'.$questionId.'" />
                    <div class="exercise_questions">
                        '.$objQuestionTmp->selectDescription().'
                        <div class="row">
                            <div class="col-sm-8 col-md-9">
                                <div id="annotation-canvas-'.$questionId.'" class="annotation-canvas center-block">
                                </div>
                                <script>
                                    AnnotationQuestion({
                                        questionId: '.$questionId.',
                                        exerciseId: '.$exerciseId.',
                                        relPath: \''.$relPath.'\',
                                        courseId: '.$course_id.',
                                    });
                                </script>
                            </div>
                            <div class="col-sm-4 col-md-3">
                                <div class="well well-sm" id="annotation-toolbar-'.$questionId.'">
                                    <div class="btn-toolbar">
                                        <div class="btn-group" data-toggle="buttons">
                                            <label class="btn btn--plain active"
                                                aria-label="'.get_lang('Add annotation path').'">
                                                <input
                                                    type="radio" value="0"
                                                    name="'.$questionId.'-options" autocomplete="off" checked>
                                                <span class="fas fa-pencil-alt" aria-hidden="true"></span>
                                            </label>
                                            <label class="btn btn--plain"
                                                aria-label="'.get_lang('Add annotation text').'">
                                                <input
                                                    type="radio" value="1"
                                                    name="'.$questionId.'-options" autocomplete="off">
                                                <span class="fa fa-font fa-fw" aria-hidden="true"></span>
                                            </label>
                                        </div>
                                    </div>
                                    <ul class="list-unstyled"></ul>
                                </div>
                            </div>
                        </div>
                    </div>
                ';
            }
            $objAnswerTmp = new Answer($questionId);
            $nbrAnswers = $objAnswerTmp->selectNbrAnswers();
            unset($objAnswerTmp, $objQuestionTmp);
        }

            return $nbrAnswers;
    }

    /**
     * Displays a table listing the quizzes where a question is used.
     */
    public static function showTestsWhereQuestionIsUsed(int $questionId, int $excludeTestId = 0): void
    {
        $em = Database::getManager();
        $quizRepo = $em->getRepository(CQuiz::class);
        $quizzes = $quizRepo->findQuizzesUsingQuestion($questionId, $excludeTestId);

        if (empty($quizzes)) {
            echo '';
            return;
        }

        $result = [];

        foreach ($quizzes as $quiz) {
            $link = $quiz->getFirstResourceLink();
            $course = $link?->getCourse();
            $session = $link?->getSession();
            $courseId = $course?->getId() ?? 0;
            $sessionId = $session?->getId() ?? 0;

            $url = api_get_path(WEB_CODE_PATH).'exercise/admin.php?'.
                'cid='.$courseId.'&sid='.$sessionId.'&gid=0&gradebook=0&origin='.
                '&exerciseId='.$quiz->getIid().'&r=1';


            $result[] = [
                $course?->getTitle() ?? '-',
                $session?->getTitle() ?? '-',
                $quiz->getTitle(),
                '<a href="'.$url.'">'.Display::getMdiIcon(
                    'order-bool-ascending-variant',
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_SMALL,
                    get_lang('Edit')
                ).'</a>',
            ];
        }

        $headers = [
            get_lang('Course'),
            get_lang('Session'),
            get_lang('Test'),
            get_lang('Link to test edition'),
        ];

        $title = Display::div(
            get_lang('Question also used in the following tests'),
            ['class' => 'section-title', 'style' => 'margin-top: 25px; border-bottom: none']
        );

        echo $title.Display::table($headers, $result);
    }

    /**
     * Completes an incomplete attempt whose time limit has passed: the attempt ends at the time limit (or now if that
     * is still ahead). An attempt that is not 'incomplete' is left alone.
     *
     * @param string $expiredAt UTC datetime (Y-m-d H:i:s) at which the attempt had to end
     */
    public static function completeExpiredAttempt(int $exeId, string $expiredAt): void
    {
        // Both instants in UTC: the SQL it replaces compared the UTC time limit with the MySQL session time (and wrote
        // that session time back), which is only right when that time zone is UTC.
        $expiredTimestamp = strtotime($expiredAt.' UTC');
        if (false === $expiredTimestamp) {
            return;
        }

        Database::getConnection()->createQueryBuilder()
            ->update(Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES))
            ->set('status', ':completed')
            ->set('exe_date', ':endedAt')
            ->where('exe_id = :exeId')
            ->andWhere('status = :incomplete')
            ->setParameter('completed', 'completed')
            ->setParameter('endedAt', gmdate('Y-m-d H:i:s', min($expiredTimestamp, time())))
            ->setParameter('exeId', $exeId)
            ->setParameter('incomplete', 'incomplete')
            ->executeStatement();
    }

    /**
     * @param int $exeId
     *
     * @return array
     */
    public static function get_exercise_track_exercise_info($exeId)
    {
        $exeId = (int) $exeId;
        $result = [];
        if (!empty($exeId)) {
            // Every column of c_quiz and of track_e_exercises, under the column names.
            [$quizSelects, $quizTypes] = self::entityColumns(CQuiz::class, 'q');
            [$trackSelects, $trackTypes] = self::entityColumns(TrackEExercise::class, 'tee');
            $rows = Container::getEntityManager()->createQueryBuilder()
                ->select(...$quizSelects, ...$trackSelects)
                ->from(CQuiz::class, 'q')
                ->innerJoin(TrackEExercise::class, 'tee', 'WITH', 'tee.quiz = q')
                ->where('tee.exeId = :exeId')
                ->setParameter('exeId', $exeId)
                ->getQuery()
                ->getArrayResult()
            ;
            if ([] !== $rows) {
                $result = self::toLegacyRow($rows[0], $quizTypes + $trackTypes);
                $result['duration_formatted'] = '';
                if (!empty($result['exe_duration'])) {
                    $time = api_format_time($result['exe_duration'], 'js');
                    $result['duration_formatted'] = $time;
                }
            }
        }

        return $result;
    }

    /**
     * Validates the time control key.
     *
     * @param int $lp_id
     * @param int $lp_item_id
     *
     * @return bool
     */
    public static function exercise_time_control_is_valid(Exercise $exercise, $lp_id = 0, $lp_item_id = 0)
    {
        $exercise_id = $exercise->getId();
        $expiredTime = $exercise->expired_time;

        // If the exercise has no time control configured, it's valid.
        if (empty($expiredTime)) {
            return true;
        }

        // Build a stable session key for the LP/exercise context
        $current_expired_time_key = self::get_time_control_key(
            $exercise_id,
            $lp_id,
            $lp_item_id
        );

        // If the key isn't present, time control cannot be validated -> not valid
        if (!isset($_SESSION['expired_time'][$current_expired_time_key])) {
            return false;
        }

        // Normalize the stored value (can be DateTime, unix timestamp, or string)
        $raw = $_SESSION['expired_time'][$current_expired_time_key];
        if ($raw instanceof \DateTimeInterface) {
            $expiredAtStr = $raw->format('Y-m-d H:i:s');
        } elseif (is_int($raw) || ctype_digit((string) $raw)) {
            // Treat numeric as unix timestamp (UTC)
            $expiredAtStr = gmdate('Y-m-d H:i:s', (int) $raw);
        } else {
            // Assume parsable datetime string
            $expiredAtStr = (string) $raw;
        }

        // Compute remaining time (defensive: handle parse failure as already expired)
        $expired_time = api_strtotime($expiredAtStr, 'UTC');
        if ($expired_time === false || $expired_time === null) {
            return false;
        }

        $current_time = time();
        $total_time_allowed = $expired_time + 30; // small grace period

        if ($total_time_allowed < $current_time) {
            return false;
        }

        return true;
    }

    /**
     * Deletes the time control token.
     *
     * @param int $exercise_id
     * @param int $lp_id
     * @param int $lp_item_id
     */
    public static function exercise_time_control_delete(
        $exercise_id,
        $lp_id = 0,
        $lp_item_id = 0
    ) {
        $current_expired_time_key = self::get_time_control_key(
            $exercise_id,
            $lp_id,
            $lp_item_id
        );
        unset($_SESSION['expired_time'][$current_expired_time_key]);
    }

    /**
     * Generates the time control key.
     *
     * @param int $exercise_id
     * @param int $lp_id
     * @param int $lp_item_id
     *
     * @return string
     */
    public static function get_time_control_key(
        $exercise_id,
        $lp_id = 0,
        $lp_item_id = 0
    ) {
        $exercise_id = (int) $exercise_id;
        $lp_id = (int) $lp_id;
        $lp_item_id = (int) $lp_item_id;

        return
            api_get_course_int_id().'_'.
            api_get_session_id().'_'.
            $exercise_id.'_'.
            api_get_user_id().'_'.
            $lp_id.'_'.
            $lp_item_id;
    }

    /**
     * Get session time control.
     *
     * @param int $exercise_id
     * @param int $lp_id
     * @param int $lp_item_id
     *
     * @return int
     */
    public static function get_session_time_control_key(
        $exercise_id,
        $lp_id = 0,
        $lp_item_id = 0
    ) {
        $return_value = 0;
        $time_control_key = self::get_time_control_key(
            $exercise_id,
            $lp_id,
            $lp_item_id
        );
	if (isset($_SESSION['expired_time']) && isset($_SESSION['expired_time'][$time_control_key])) {
            if ($_SESSION['expired_time'][$time_control_key] instanceof DateTimeInterface) {
                $return_value = $_SESSION['expired_time'][$time_control_key]->format('Y-m-d H:i:s');
            } else {
                $return_value = $_SESSION['expired_time'][$time_control_key];
            }
        }

        return $return_value;
    }

    /**
     * Gets count of exam results.
     *
     * @param int   $exerciseId
     * @param array $conditions structured conditions, see normalizeExamResultsConditions()
     * @param int   $courseId
     * @param bool  $showSession
     *
     * @return array
     */
    public static function get_count_exam_results($exerciseId, $conditions, $courseId, $showSession = false)
    {
        $count = self::get_exam_results_data(
            null,
            null,
            null,
            null,
            $exerciseId,
            $conditions,
            true,
            $courseId,
            $showSession
        );

        return $count;
    }

    /**
     * Gets the exam'data results.
     *
     * @todo this function should be moved in a library  + no global calls
     *
     * @param int    $from
     * @param int    $number_of_items
     * @param string|null $column
     * @param string $direction
     * @param int    $exercise_id
     * @param array  $extra_where_conditions structured conditions (filters, group_operator, search_filter, user_id,
     *                                       user_id_in, group_id, finished_only, exe_date_after), never an SQL fragment
     * @param bool   $get_count
     * @param int    $courseId
     * @param bool   $showSessionField
     * @param bool   $showExerciseCategories
     * @param array  $userExtraFieldsToAdd
     * @param bool   $useCommaAsDecimalPoint
     * @param bool   $roundValues
     * @param bool   $getOnyIds
     *
     * @return array
     */
    public static function get_exam_results_data(
        $from,
        $number_of_items,
        $column,
        $direction,
        $exercise_id,
        $extra_where_conditions = null,
        $get_count = false,
        $courseId = null,
        $showSessionField = false,
        $showExerciseCategories = false,
        $userExtraFieldsToAdd = [],
        $useCommaAsDecimalPoint = false,
        $roundValues = false,
        $getOnyIds = false
    ) {
        //@todo replace all this globals
        global $filter;
        $courseId = (int) $courseId;
        $course = api_get_course_entity($courseId);
        if (null === $course) {
            return [];
        }

        $sessionId = api_get_session_id();
        $exercise_id = (int) $exercise_id;

        $is_allowedToEdit =
            api_is_allowed_to_edit(null, true) ||
            api_is_allowed_to_edit(true) ||
            api_is_hrm_of_course() ||
            api_is_student_boss() ||
            api_is_session_admin();
        if (!$is_allowedToEdit) {
            return false;
        }

        $conditions = self::normalizeExamResultsConditions($extra_where_conditions);
        $hideIp = 'true' === api_get_setting('tracking.hide_ip_address')
            || 'true' === api_get_setting('exercise.exercise_hide_ip');

        $groupMode = self::getExamResultsGroupMode($conditions);
        // The users of the report are listed once, with the groups of the course joined to them one by one
        $is_empty_sql_inner_join_tbl_user = 'default' === $groupMode;

        $connection = Database::getManager()->getConnection();
        $tableTrack = Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES);
        $revisedSql = self::getExamResultsRevisedSql();
        $qb = $connection->createQueryBuilder()
            ->from(Database::get_course_table(TABLE_QUIZ_TEST), 'ce')
            ->innerJoin('ce', $tableTrack, 'te', 'te.exe_exo_id = ce.iid')
            ->innerJoin('ce', 'resource_node', 'rn', 'rn.id = ce.resource_node_id')
            ->innerJoin('rn', 'resource_link', 'rl', 'rl.resource_node_id = rn.id AND rl.c_id = :courseId')
            ->where('te.c_id = :courseId')
            ->andWhere('te.exe_exo_id = :exerciseId')
            ->andWhere('rl.deleted_at IS NULL')
            ->setParameter('courseId', $courseId)
            ->setParameter('exerciseId', $exercise_id);

        // The users of the reports only, with or without a group filter
        $qb->innerJoin(
            'te',
            Database::get_main_table(TABLE_MAIN_USER),
            'u',
            'u.id = te.exe_user_id AND u.active <> :softDeleted AND u.status NOT IN (:ignoredStatuses)'
        )->setParameter('ignoredStatuses', api_get_users_status_ignored_in_reports('array'), ArrayParameterType::INTEGER);
        if ('default' === $groupMode) {
            $groupSelect = ["' ' AS group_name", "'' AS group_id"];
        } else {
            $joinGroup = 'none' === $groupMode ? 'leftJoin' : 'innerJoin';
            $qb->$joinGroup(
                'u',
                Database::get_course_table(TABLE_GROUP_USER),
                'gru',
                'gru.user_id = u.id AND gru.c_id = :courseId'
            );
            $qb->$joinGroup('gru', Database::get_course_table(TABLE_GROUP), 'g', 'gru.group_id = g.iid');
            $groupSelect = ['g.title AS group_name', 'g.iid AS group_id'];
        }
        $qb->setParameter('softDeleted', USER_SOFT_DELETED);

        // The attempts of the session of the context, unless the report shows every session
        if (!$showSessionField && !(empty($sessionId) && 'true' === api_get_setting('exercise.show_exercise_session_attempts_in_base_course'))) {
            SessionConditionHelper::applyToDbal($qb, (int) $sessionId, false, 'te.session_id', 'sessionId');
        }

        self::applyExamResultsConditions($qb, $conditions, $revisedSql);

        if ($get_count) {
            // The rows of the list, counted: an attempt once (once per group when the groups are joined), however
            // many live links the quiz has in the course
            $qb->select('te.exe_id AS exe_id', $groupSelect[1])->distinct();

            return (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM ('.$qb->getSQL().') counted_rows',
                $qb->getParameters(),
                $qb->getParameterTypes()
            );
        }

        $select = ['u.id AS user_id'];
        $select = array_merge(
            $select,
            api_is_western_name_order()
                ? ['u.firstname AS firstname', 'u.lastname AS lastname']
                : ['u.lastname AS lastname', 'u.firstname AS firstname'],
            [
                'u.official_code AS official_code',
                'ce.title AS title',
                'u.username AS username',
                'te.score AS score',
                'te.max_score AS max_score',
                'te.exe_date AS exe_date',
                'te.exe_id AS exe_id',
                'te.session_id AS session_id',
                'u.email AS exemail',
                'te.start_date AS start_date',
                'ce.expired_time AS expired_time',
                'te.steps_counter AS steps_counter',
                'te.exe_user_id AS exe_user_id',
                'te.exe_duration AS exe_duration',
                'te.status AS completion_status',
                'ce.propagate_neg AS propagate_neg',
                $revisedSql.' AS revised',
            ],
            $groupSelect,
            ['te.orig_lp_id AS orig_lp_id', 'te.user_ip AS user_ip']
        );
        $qb->select(...$select)->distinct();

        $teacher_list = CourseManager::get_teacher_list_from_course_code($course->getCode());
        $teacher_id_list = [];
        if (!empty($teacher_list)) {
            foreach ($teacher_list as $teacher) {
                $teacher_id_list[] = $teacher['user_id'];
            }
        }

        $scoreDisplay = new ScoreDisplay();
        $decimalSeparator = '.';
        $thousandSeparator = ',';

        if ($useCommaAsDecimalPoint) {
            $decimalSeparator = ',';
            $thousandSeparator = '';
        }

        $listInfo = [];
        $column = !empty($column) ? (string) $column : null;
        $from = (int) $from;
        $number_of_items = (int) $number_of_items;
        $direction = !in_array(strtolower(trim((string) $direction)), ['asc', 'desc']) ? 'asc' : (string) $direction;

        if (null !== $column) {
            (new GridOrder(
                isset(self::EXAM_RESULTS_ORDER_COLUMNS[$column]) ? $column : 'firstname',
                $direction,
                self::EXAM_RESULTS_ORDER_COLUMNS
            ))->apply($qb);
        }

        if (!$getOnyIds) {
            $qb->setFirstResult(max(0, $from))->setMaxResults(max(0, $number_of_items));
        }

        $results = $qb->executeQuery()->fetchAllAssociative();

        $group_list = GroupManager::get_group_list(null, $course);
        $clean_group_list = [];
        if (!empty($group_list)) {
            foreach ($group_list as $group) {
                $clean_group_list[$group['iid']] = $group['title'];
            }
        }

        $lp_list = [];
        $oldIds = [];
        $loadLearningPathData = false === $showExerciseCategories;

        if ($loadLearningPathData) {
            $lp_list_obj = new LearnpathList(api_get_user_id());
            $lp_list = $lp_list_obj->get_flat_list();

            if (!empty($lp_list)) {
                $oldIds = array_column($lp_list, 'lp_old_id', 'iid');
            }
        }

        if (is_array($results)) {
            $users_array_id = [];
            $from_gradebook = false;
            if (isset($_GET['gradebook']) && 'view' === $_GET['gradebook']) {
                $from_gradebook = true;
            }
            $sizeof = count($results);
            $locked = api_resource_is_locked_by_gradebook(
                $exercise_id,
                LINK_EXERCISE
            );

            $timeNow = strtotime(api_get_utc_datetime());
            // Looping results
            for ($i = 0; $i < $sizeof; $i++) {
                $revised = $results[$i]['revised'];
                if ('incomplete' === $results[$i]['completion_status']) {
                    // If the exercise was incomplete, we need to determine
                    // if it is still into the time allowed, or if its
                    // allowed time has expired and it can be closed
                    // (it's "unclosed")
                    $minutes = $results[$i]['expired_time'];
                    if (0 == $minutes) {
                        // There's no time limit, so obviously the attempt
                        // can still be "ongoing", but the teacher should
                        // be able to choose to close it, so mark it as
                        // "unclosed" instead of "ongoing"
                        $revised = 2;
                    } else {
                        $allowedSeconds = $minutes * 60;
                        $timeAttemptStarted = strtotime($results[$i]['start_date']);
                        $secondsSinceStart = $timeNow - $timeAttemptStarted;
                        if ($secondsSinceStart > $allowedSeconds) {
                            $revised = 2; // mark as "unclosed"
                        } else {
                            $revised = 3; // mark as "ongoing"
                        }
                    }
                }

                if ($from_gradebook && ($is_allowedToEdit)) {
                    if (in_array(
                        $results[$i]['username'].$results[$i]['firstname'].$results[$i]['lastname'],
                        $users_array_id
                    )) {
                        continue;
                    }
                    $users_array_id[] = $results[$i]['username'].$results[$i]['firstname'].$results[$i]['lastname'];
                }

                $lp_name = null;
                if ($loadLearningPathData) {
                    $lp_obj = isset($results[$i]['orig_lp_id']) && isset($lp_list[$results[$i]['orig_lp_id']])
                        ? $lp_list[$results[$i]['orig_lp_id']]
                        : null;

                    if (empty($lp_obj)) {
                        // Try to get the old id (id instead of iid)
                        $lpNewId = isset($results[$i]['orig_lp_id']) && isset($oldIds[$results[$i]['orig_lp_id']])
                            ? $oldIds[$results[$i]['orig_lp_id']]
                            : null;
                        if ($lpNewId) {
                            $lp_obj = isset($lp_list[$lpNewId]) ? $lp_list[$lpNewId] : null;
                        }
                    }

                    if ($lp_obj) {
                        $url = api_get_path(WEB_CODE_PATH).
                            'lp/lp_controller.php?'.api_get_cidreq().'&action=view&lp_id='.$results[$i]['orig_lp_id'];
                        $lp_name = Display::url(
                            $lp_obj['lp_name'],
                            $url,
                            ['target' => '_blank']
                        );
                    }
                }

                // Add all groups by user
                $group_name_list = '';
                if ($is_empty_sql_inner_join_tbl_user) {
                    $group_list = GroupManager::get_group_ids(
                        api_get_course_int_id(),
                        $results[$i]['user_id']
                    );

                    foreach ($group_list as $id) {
                        if (isset($clean_group_list[$id])) {
                            $group_name_list .= $clean_group_list[$id].'<br/>';
                        }
                    }
                    $results[$i]['group_name'] = $group_name_list;
                }

                $results[$i]['exe_duration'] = !empty($results[$i]['exe_duration']) ? round($results[$i]['exe_duration'] / 60) : 0;
                $id = $results[$i]['exe_id'];
                $dt = api_convert_and_format_date($results[$i]['max_score']);

                // we filter the results if we have the permission to
                $result_disabled = 0;
                if (isset($results[$i]['results_disabled'])) {
                    $result_disabled = (int) $results[$i]['results_disabled'];
                }
                if (0 == $result_disabled) {
                    $my_res = $results[$i]['score'];
                    $my_total = $results[$i]['max_score'];
                    $results[$i]['start_date'] = api_get_local_time($results[$i]['start_date']);
                    $results[$i]['exe_date'] = api_get_local_time($results[$i]['exe_date']);

                    if (!$results[$i]['propagate_neg'] && $my_res < 0) {
                        $my_res = 0;
                    }

                    $score = self::show_score(
                        $my_res,
                        $my_total,
                        true,
                        true,
                        false,
                        false,
                        $decimalSeparator,
                        $thousandSeparator,
                        $roundValues
                    );

                    $actions = '<div class="pull-right">';
                    if ($is_allowedToEdit) {
                        if (isset($teacher_id_list)) {
                            if (in_array(
                                $results[$i]['exe_user_id'],
                                $teacher_id_list
                            )) {
                                $actions .= Display::getMdiIcon('human-male-board', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Trainer'));
                            }
                        }
                        // No link to an action that the report refuses.
                        $manageableSessionId = self::getSessionIdOfManageableAttempts();
                        $canManageAttempt = null === $manageableSessionId
                            || $manageableSessionId === (int) $results[$i]['session_id'];
                        $revisedLabel = '';
                        switch ($revised) {
                            case 0:
                                $actions .= "<a href='exercise_show.php?".api_get_cidreq()."&action=qualify&id=$id'>".
                                    Display::getMdiIcon(ActionIcon::GRADE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Grade activity')
                                    );
                                $actions .= '</a>';
                                $revisedLabel = Display::label(
                                    get_lang('Not validated'),
                                    'info'
                                );
                                break;
                            case 1:
                                $actions .= "<a href='exercise_show.php?".api_get_cidreq()."&action=edit&id=$id'>".
                                    Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Edit'));
                                $actions .= '</a>';
                                $revisedLabel = Display::label(
                                    get_lang('Validated'),
                                    'success'
                                );
                                break;
                            case 2: //finished but not marked as such
                                if ($canManageAttempt) {
                                    $actions .= '<a href="exercise_report.php?'
                                        .api_get_cidreq()
                                        .'&exerciseId='
                                        .$exercise_id
                                        .'&a=close&exercise_sec_token='.Security::get_existing_token('exercise').'&id='
                                        .$id
                                        .'">'.
                                        Display::getMdiIcon(ActionIcon::LOCK, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Mark attempt as closed'));
                                    $actions .= '</a>';
                                }
                                $revisedLabel = Display::label(
                                    get_lang('Unclosed'),
                                    'warning'
                                );
                                break;
                            case 3: //still ongoing
                                $actions .= Display::getMdiIcon('clock', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Attempt still going on. Please wait.'));
                                $actions .= '';
                                $revisedLabel = Display::label(
                                    get_lang('Ongoing'),
                                    'danger'
                                );
                                break;
                        }

                        if (2 == $filter) {
                            $actions .= ' <a href="exercise_history.php?'.api_get_cidreq().'&exe_id='.$id.'">'.
                                Display::getMdiIcon('clipboard-text-clock', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('View changes history')
                                ).'</a>';
                        }

                        // Admin can always delete the attempt
                        if ((false == $locked || api_is_platform_admin()) && !api_is_student_boss()) {
                            if (!$hideIp) {
                                $ip = Tracking::get_ip_from_user_event(
                                    $results[$i]['exe_user_id'],
                                    api_get_utc_datetime(),
                                    false
                                );

                                $actions .= '<a href="http://www.whatsmyip.org/ip-geo-location/?ip='.$ip.'" target="_blank">'
                                    .Display::getMdiIcon('information', 'ch-tool-icon', null, ICON_SIZE_SMALL, $ip)
                                    .'</a>';
                            }

                            $recalculateUrl = api_get_path(WEB_CODE_PATH).'exercise/recalculate.php?'.
                                api_get_cidreq().'&'.
                                http_build_query([
                                    'id' => $id,
                                    'exercise' => $exercise_id,
                                    'user' => $results[$i]['exe_user_id'],
                                ]);
                            $actions .= Display::url(
                                Display::getMdiIcon(ActionIcon::REFRESH, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Recalculate results')),
                                $recalculateUrl,
                                [
                                    'data-exercise' => $exercise_id,
                                    'data-user' => $results[$i]['exe_user_id'],
                                    'data-id' => $id,
                                    'class' => 'exercise-recalculate',
                                ]
                            );

                            $exportPdfUrl = api_get_path(WEB_CODE_PATH).'exercise/exercise_report.php?'.
                                api_get_cidreq().'&exerciseId='.$exercise_id.'&action=export_pdf&attemptId='.$id.'&userId='.(int) $results[$i]['exe_user_id'];
                            $actions .= '<a href="'.$exportPdfUrl.'" target="_blank">'
                                .Display::getMdiIcon(ActionIcon::EXPORT_PDF, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Export to PDF'))
                                .'</a>';

                            $sendMailUrl =  api_get_path(WEB_CODE_PATH).'exercise/exercise_report.php?'.api_get_cidreq().'&action=send_email&exercise_sec_token='.Security::get_existing_token('exercise').'&exerciseId='.$exercise_id.'&attemptId='.$results[$i]['exe_id'];
                            $emailLink = '<a href="'.$sendMailUrl.'">'
                                .Display::getMdiIcon(ActionIcon::SEND_SINGLE_EMAIL, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Send by e-mail'))
                                .'</a>';

                            $filterByUser = isset($_GET['filter_by_user']) ? (int) $_GET['filter_by_user'] : 0;
                            $delete_link = '<a
                            href="exercise_report.php?'.api_get_cidreq().'&filter_by_user='.$filterByUser.'&filter='.$filter.'&exerciseId='.$exercise_id.'&delete=delete&exercise_sec_token='.Security::get_existing_token('exercise').'&did='.$id.'"
                            onclick=
                            "javascript:if(!confirm(\''.sprintf(addslashes(get_lang('Delete attempt?')), $results[$i]['username'], $dt).'\')) return false;"
                            >';
                            $delete_link .= Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon', null, ICON_SIZE_SMALL, addslashes(get_lang('Delete'))).'</a>';

                            if (api_is_hrm() && !api_is_platform_admin()) {
                                $delete_link = null;
                            }
                            if (api_is_session_admin()) {
                                $delete_link = '';
                            }
                            if (3 == $revised || !$canManageAttempt) {
                                $delete_link = null;
                            }
                            if (1 !== $revised) {
                                $emailLink = '';
                            }
                            $actions .= $delete_link;
                            $actions .= $emailLink;
                        }
                    } else {
                        $attempt_url = api_get_path(WEB_CODE_PATH).'exercise/result.php?'.api_get_cidreq().'&id='.$results[$i]['exe_id'].'&sid='.$sessionId;
                        $attempt_link = Display::url(
                            get_lang('Show'),
                            $attempt_url,
                            [
                                'class' => 'ajax btn btn--plain',
                                'data-title' => get_lang('Show'),
                            ]
                        );
                        $actions .= $attempt_link;
                    }
                    $actions .= '</div>';

                    if (!empty($userExtraFieldsToAdd)) {
                        foreach ($userExtraFieldsToAdd as $variable) {
                            $extraFieldValue = new ExtraFieldValue('user');
                            $values = $extraFieldValue->get_values_by_handler_and_field_variable(
                                $results[$i]['user_id'],
                                $variable
                            );
                            if (isset($values['value'])) {
                                $results[$i][$variable] = $values['value'];
                            }
                        }
                    }

                    $exeId = $results[$i]['exe_id'];
                    $results[$i]['id'] = $exeId;
                    $category_list = [];
                    if ($hideIp) {
                        unset($results[$i]['user_ip']);
                    }
                    if ($is_allowedToEdit) {
                        $sessionName = '';
                        $sessionStartAccessDate = '';
                        if (!empty($results[$i]['session_id'])) {
                            $sessionInfo = api_get_session_info($results[$i]['session_id']);
                            if (!empty($sessionInfo)) {
                                $sessionName = $sessionInfo['title'];
                                // Without a date, api_get_local_time() is the current time.
                                $sessionStartAccessDate = empty($sessionInfo['access_start_date'])
                                    ? ''
                                    : api_get_local_time($sessionInfo['access_start_date']);
                            }
                        }

                        $objExercise = new Exercise($courseId);
                        if ($showExerciseCategories) {
                            // Getting attempt info
                            $exercise_stat_info = $objExercise->get_stat_track_exercise_info_by_exe_id($exeId);
                            if (!empty($exercise_stat_info['data_tracking'])) {
                                $question_list = explode(',', $exercise_stat_info['data_tracking']);
                                if (!empty($question_list)) {
                                    foreach ($question_list as $questionId) {
                                        $objQuestionTmp = Question::read($questionId, $objExercise->course);
                                        // We're inside *one* question. Go through each possible answer for this question
                                        $result = $objExercise->manage_answer(
                                            $exeId,
                                            $questionId,
                                            null,
                                            'exercise_result',
                                            false,
                                            false,
                                            true,
                                            false,
                                            $objExercise->selectPropagateNeg(),
                                            null,
                                            true
                                        );

                                        $my_total_score = $result['score'];
                                        $my_total_weight = $result['weight'];

                                        // Category report
                                        $category_was_added_for_this_test = false;
                                        if (isset($objQuestionTmp->category) && !empty($objQuestionTmp->category)) {
                                            if (!isset($category_list[$objQuestionTmp->category]['score'])) {
                                                $category_list[$objQuestionTmp->category]['score'] = 0;
                                            }
                                            if (!isset($category_list[$objQuestionTmp->category]['total'])) {
                                                $category_list[$objQuestionTmp->category]['total'] = 0;
                                            }
                                            $category_list[$objQuestionTmp->category]['score'] += $my_total_score;
                                            $category_list[$objQuestionTmp->category]['total'] += $my_total_weight;
                                            $category_was_added_for_this_test = true;
                                        }

                                        if (isset($objQuestionTmp->category_list) &&
                                            !empty($objQuestionTmp->category_list)
                                        ) {
                                            foreach ($objQuestionTmp->category_list as $category_id) {
                                                $category_list[$category_id]['score'] += $my_total_score;
                                                $category_list[$category_id]['total'] += $my_total_weight;
                                                $category_was_added_for_this_test = true;
                                            }
                                        }

                                        // No category for this question!
                                        if (false == $category_was_added_for_this_test) {
                                            if (!isset($category_list['none']['score'])) {
                                                $category_list['none']['score'] = 0;
                                            }
                                            if (!isset($category_list['none']['total'])) {
                                                $category_list['none']['total'] = 0;
                                            }

                                            $category_list['none']['score'] += $my_total_score;
                                            $category_list['none']['total'] += $my_total_weight;
                                        }
                                    }
                                }
                            }
                        }

                        foreach ($category_list as $categoryId => $result) {
                            $scoreToDisplay = self::show_score(
                                $result['score'],
                                $result['total'],
                                true,
                                true,
                                false,
                                false,
                                $decimalSeparator,
                                $thousandSeparator,
                                $roundValues
                            );
                            $results[$i]['category_'.$categoryId] = $scoreToDisplay;
                            $results[$i]['category_'.$categoryId.'_score_percentage'] = self::show_score(
                                $result['score'],
                                $result['total'],
                                true,
                                true,
                                true,
                                true,
                                $decimalSeparator,
                                $thousandSeparator,
                                $roundValues
                            );
                            $results[$i]['category_'.$categoryId.'_only_score'] = $result['score'];
                            $results[$i]['category_'.$categoryId.'_total'] = $result['total'];
                        }
                        $results[$i]['session'] = $sessionName;
                        $results[$i]['session_access_start_date'] = $sessionStartAccessDate;
                        $results[$i]['status'] = $revisedLabel;
                        $results[$i]['score'] = $score;
                        $results[$i]['score_percentage'] = self::show_score(
                            $my_res,
                            $my_total,
                            true,
                            true,
                            true,
                            true,
                            $decimalSeparator,
                            $thousandSeparator,
                            $roundValues
                        );

                        if ($roundValues) {
                            $whole = floor($my_res);
                            $fraction = $my_res - $whole;
                            if ($fraction >= 0.5) {
                                $onlyScore = ceil($my_res);
                            } else {
                                $onlyScore = round($my_res);
                            }
                        } else {
                            $onlyScore = $scoreDisplay->format_score(
                                $my_res,
                                false,
                                $decimalSeparator,
                                $thousandSeparator
                            );
                        }

                        $results[$i]['only_score'] = $onlyScore;

                        if ($roundValues) {
                            $whole = floor($my_total);
                            $fraction = $my_total - $whole;
                            if ($fraction >= 0.5) {
                                $onlyTotal = ceil($my_total);
                            } else {
                                $onlyTotal = round($my_total);
                            }
                        } else {
                            $onlyTotal = $scoreDisplay->format_score(
                                $my_total,
                                false,
                                $decimalSeparator,
                                $thousandSeparator
                            );
                        }
                        $results[$i]['total'] = $onlyTotal;
                        $results[$i]['lp'] = $lp_name;
                        $results[$i]['actions'] = $actions;
                        $listInfo[] = $results[$i];
                    } else {
                        $results[$i]['status'] = $revisedLabel;
                        $results[$i]['score'] = $score;
                        $results[$i]['actions'] = $actions;
                        $listInfo[] = $results[$i];
                    }
                }
            }
        }

        return $listInfo;
    }

    /**
     * The columns of the exam results list that can be sorted (grid column => SQL column or alias of the select list).
     */
    private const EXAM_RESULTS_ORDER_COLUMNS = [
        'user_id' => 'u.id',
        'firstname' => 'u.firstname',
        'lastname' => 'u.lastname',
        'official_code' => 'u.official_code',
        'title' => 'ce.title',
        'username' => 'u.username',
        'email' => 'u.email',
        'exemail' => 'u.email',
        'score' => 'te.score',
        'max_score' => 'te.max_score',
        'exe_date' => 'te.exe_date',
        'exe_id' => 'te.exe_id',
        'session_id' => 'te.session_id',
        'start_date' => 'te.start_date',
        'steps_counter' => 'te.steps_counter',
        'exe_user_id' => 'te.exe_user_id',
        'exe_duration' => 'te.exe_duration',
        'status' => 'te.status',
        'completion_status' => 'te.status',
        'revised' => 'revised',
        'group_name' => 'group_name',
        'group_id' => 'group_id',
        'orig_lp_id' => 'te.orig_lp_id',
        'user_ip' => 'te.user_ip',
    ];

    /**
     * 1 when a teacher validated the attempt (a final qualification by a real author), 0 otherwise.
     */
    private static function getExamResultsRevisedSql(): string
    {
        return 'CASE WHEN EXISTS (SELECT 1 FROM '.Database::get_main_table(TABLE_STATISTIC_TRACK_E_ATTEMPT_QUALIFY)
            .' tr WHERE tr.exe_id = te.exe_id AND tr.author > 0 AND tr.final = 1) THEN 1 ELSE 0 END';
    }

    /**
     * The columns of the exam results list that a grid rule can filter on (grid column => SQL expression).
     *
     * @return array<string, string>
     */
    private static function getExamResultsFilterColumns(string $revisedSql): array
    {
        return [
            'firstname' => 'u.firstname',
            'lastname' => 'u.lastname',
            'username' => 'u.username',
            'official_code' => 'u.official_code',
            'email' => 'u.email',
            'title' => 'ce.title',
            'score' => 'te.score',
            'max_score' => 'te.max_score',
            'exe_date' => 'te.exe_date',
            'exe_id' => 'te.exe_id',
            'session_id' => 'te.session_id',
            'start_date' => 'te.start_date',
            'steps_counter' => 'te.steps_counter',
            'exe_user_id' => 'te.exe_user_id',
            'exe_duration' => 'te.exe_duration',
            'status' => 'te.status',
            'orig_lp_id' => 'te.orig_lp_id',
            'user_ip' => 'te.user_ip',
            'revised' => $revisedSql,
            'group_id' => 'g.iid',
        ];
    }

    /**
     * The extra conditions of the exam results list are structured values, never an SQL fragment: filters
     * (GridFilter[]), group_operator (AND/OR), search_filter (the single GridFilter of the grid, AND-ed with them),
     * user_id (only the attempts of that user), group_id (only the members of that group), finished_only (only the
     * attempts with an empty status) and exe_date_after (only the attempts after that date).
     *
     * @return array<string, mixed>
     */
    private static function normalizeExamResultsConditions($conditions): array
    {
        if (null === $conditions || (is_string($conditions) && '' === trim($conditions))) {
            return [];
        }
        if (!is_array($conditions)) {
            throw new InvalidArgumentException('The conditions of the exam results are not an SQL fragment: use filters, search_filter, user_id, group_id, finished_only and exe_date_after.');
        }

        return $conditions;
    }

    /**
     * How the users of the exam results are joined to the groups of the course: "default" (not at all: the users
     * of the reports, each once), "group" (inner join: the attempts of the members of the groups, once per group) or
     * "none" (outer join: also the users of no group). A rule "group_id = group_all" is no filter at all.
     *
     * @param array<string, mixed> $conditions
     */
    private static function getExamResultsGroupMode(array $conditions): string
    {
        // The rules of an OR group do not join the groups: they test them (see applyExamResultsConditions())
        $rules = [$conditions['search_filter'] ?? null];
        if (!self::isExamResultsOrGroup($conditions)) {
            $rules = array_merge($rules, (array) ($conditions['filters'] ?? []));
        }
        $hasNone = false;
        $hasGroup = !empty($conditions['group_id']);
        foreach ($rules as $rule) {
            if (!$rule instanceof GridFilter || 'group_id' !== $rule->field) {
                continue;
            }
            if ('eq' === $rule->operator && 'group_all' === $rule->value) {
                continue;
            }
            if ('eq' === $rule->operator && 'group_none' === $rule->value) {
                $hasNone = true;
            } else {
                $hasGroup = true;
            }
        }

        return $hasNone ? 'none' : ($hasGroup ? 'group' : 'default');
    }

    /**
     * Whether the rules of the grid are really joined by OR: the operator is OR and more than one rule filters
     * something (a single rule, or "every group", is the same as AND).
     *
     * @param array<string, mixed> $conditions see normalizeExamResultsConditions()
     */
    private static function isExamResultsOrGroup(array $conditions): bool
    {
        if ('OR' !== strtoupper((string) ($conditions['group_operator'] ?? 'AND'))) {
            return false;
        }
        $rules = 0;
        foreach ((array) ($conditions['filters'] ?? []) as $filter) {
            if (!$filter instanceof GridFilter) {
                continue;
            }
            if ('group_id' === $filter->field && 'eq' === $filter->operator && 'group_all' === $filter->value) {
                continue;
            }
            $rules++;
        }

        return $rules > 1;
    }

    /**
     * @param array<string, mixed> $conditions see normalizeExamResultsConditions()
     */
    private static function applyExamResultsConditions(DbalQueryBuilder $qb, array $conditions, string $revisedSql): void
    {
        $columns = self::getExamResultsFilterColumns($revisedSql);
        $inOrGroup = self::isExamResultsOrGroup($conditions);
        // A group rule of an OR group tests the groups of the user, it does not restrict the users to group members
        $groupExists = static function (string $condition): string {
            return 'EXISTS (SELECT 1 FROM '.Database::get_course_table(TABLE_GROUP_USER).' xgru INNER JOIN '
                .Database::get_course_table(TABLE_GROUP).' xg ON xg.iid = xgru.group_id'
                .' WHERE xgru.user_id = u.id AND xgru.c_id = :courseId'.('' !== $condition ? ' AND '.$condition : '').')';
        };
        $predicate = static function (GridFilter $filter, string $parameter, bool $orRule = false) use ($qb, $columns, $groupExists): ?string {
            if ('group_id' === $filter->field && 'eq' === $filter->operator) {
                if ('group_all' === $filter->value) {
                    return null;
                }
                if ('group_none' === $filter->value) {
                    return $orRule ? 'NOT '.$groupExists('') : 'g.iid IS NULL';
                }
            }
            if ('group_id' === $filter->field && 'ne' === $filter->operator && 'group_none' === $filter->value) {
                // "Not in no group" is "in a group"; comparing the id with the word would make SQL Server refuse it.
                return $orRule ? $groupExists('') : 'g.iid IS NOT NULL';
            }
            if ($orRule && 'group_id' === $filter->field) {
                $inner = GridFilterApplier::predicate($qb, $filter, ['group_id' => 'xg.iid'] + $columns, $parameter);

                return null === $inner ? null : $groupExists($inner);
            }

            return GridFilterApplier::predicate($qb, $filter, $columns, $parameter);
        };

        $searchFilter = $conditions['search_filter'] ?? null;
        if ($searchFilter instanceof GridFilter) {
            $searchPredicate = $predicate($searchFilter, 'grid_search');
            if (null !== $searchPredicate) {
                $qb->andWhere($searchPredicate);
            }
        }
        $groupOperator = 'OR' === strtoupper((string) ($conditions['group_operator'] ?? 'AND')) ? 'OR' : 'AND';
        $predicates = [];
        foreach (array_values((array) ($conditions['filters'] ?? [])) as $index => $filter) {
            if (!$filter instanceof GridFilter) {
                continue;
            }
            $rulePredicate = $predicate($filter, 'grid_rule_'.$index, $inOrGroup);
            if (null !== $rulePredicate) {
                $predicates[] = $rulePredicate;
            }
        }
        if ([] !== $predicates) {
            $qb->andWhere('('.implode(' '.$groupOperator.' ', $predicates).')');
        }

        if (!empty($conditions['user_id'])) {
            $qb->andWhere('te.exe_user_id = :filterUser')->setParameter('filterUser', (int) $conditions['user_id']);
        }
        if (!empty($conditions['user_id_in'])) {
            // Scopes the whole grid to a fixed set of learners (e.g. an HRM's own followed users),
            // regardless of any other filter: never an SQL fragment, always a bound array of ids.
            $qb->andWhere('te.exe_user_id IN (:filterUserIds)')
                ->setParameter('filterUserIds', array_map('intval', (array) $conditions['user_id_in']), ArrayParameterType::INTEGER)
            ;
        }
        if (!empty($conditions['group_id'])) {
            $qb->andWhere('g.iid = :toolbarGroup')->setParameter('toolbarGroup', (int) $conditions['group_id']);
        }
        if (!empty($conditions['finished_only'])) {
            // A literal: a bound '' is NULL on Oracle, which no comparison matches (the rewriter reads a literal one).
            $qb->andWhere("te.status = ''");
        }
        if (!empty($conditions['exe_date_after'])) {
            $qb->andWhere('te.exe_date > :exeDateAfter')->setParameter('exeDateAfter', (string) $conditions['exe_date_after']);
        }
    }

    /**
     * Returns email content for a specific attempt.
     */
    public static function getEmailContentForAttempt(int $attemptId): array
    {
        $trackExerciseInfo = self::get_exercise_track_exercise_info($attemptId);

        if (empty($trackExerciseInfo)) {
            return [
                'to' => '',
                'subject' => 'No exercise info found',
                'message' => 'Attempt ID not found or invalid.',
            ];
        }

        $studentId = $trackExerciseInfo['exe_user_id'];
        $courseInfo = api_get_course_info();
        $teacherId = api_get_user_id();

        // The learner opens the attempt in its own session, which the report of the base course may not be in.
        $attemptCidReq = api_get_cidreq(false).'&sid='.(int) $trackExerciseInfo['session_id'];
        if (
            empty($trackExerciseInfo['orig_lp_id']) ||
            empty($trackExerciseInfo['orig_lp_item_id'])
        ) {
            $url = api_get_path(WEB_CODE_PATH).'exercise/result.php?id='.$trackExerciseInfo['exe_id'].'&'.$attemptCidReq
                .'&show_headers=1';
        } else {
            $url = api_get_path(WEB_CODE_PATH).'lp/lp_controller.php?action=view&item_id='
                .$trackExerciseInfo['orig_lp_item_id'].'&lp_id='.$trackExerciseInfo['orig_lp_id'].'&'.$attemptCidReq;
        }

        $message = self::getEmailNotification(
            $teacherId,
            $courseInfo,
            $trackExerciseInfo['title'],
            $url
        );

        return [
            'to' => $studentId,
            'subject' => get_lang('Corrected test result'),
            'message' => $message,
        ];
    }

    /**
     * Sends the exercise result email to the student.
     */
    public static function sendExerciseResultByEmail(int $attemptId): void
    {
        $content = self::getEmailContentForAttempt($attemptId);

        if (empty($content['to'])) {
            return;
        }

        MessageManager::send_message_simple(
            $content['to'],
            $content['subject'],
            $content['message'],
            api_get_user_id()
        );
    }

    /**
     * Returns all reviewed attempts for a given exercise and session.
     */
    public static function getReviewedAttemptsInfo(int $exerciseId, int $sessionId): array
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('t.exeId AS exe_id')
            ->distinct()
            ->from(TrackEExercise::class, 't')
            ->innerJoin(TrackEAttemptQualify::class, 'q', 'WITH', 'q.trackExercise = t AND q.author > 0 AND q.final = true')
            ->where('t.course = :courseId')
            ->andWhere('t.quiz = :exerciseId')
            ->setParameter('courseId', (int) api_get_course_int_id())
            ->setParameter('exerciseId', $exerciseId)
        ;
        self::restrictToSession($qb, $sessionId, 'IDENTITY(t.session)', 't.session');

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * @param $score
     * @param $weight
     *
     * @return array
     */
    public static function convertScoreToPlatformSetting($score, $weight)
    {
        $maxNote = api_get_setting('exercise_max_score');
        $minNote = api_get_setting('exercise_min_score');

        if ('' != $maxNote && '' != $minNote) {
            if (!empty($weight) && (float) $weight !== (float) 0) {
                $score = $minNote + ($maxNote - $minNote) * $score / $weight;
            } else {
                $score = $minNote;
            }
            $weight = $maxNote;
        }

        return ['score' => $score, 'weight' => $weight];
    }

    /**
     * Converts the score with the exercise_max_note and exercise_min_score
     * the platform settings + formats the results using the float_format function.
     *
     * @param float  $score
     * @param float  $weight
     * @param bool   $show_percentage       show percentage or not
     * @param bool   $use_platform_settings use or not the platform settings
     * @param bool   $show_only_percentage
     * @param bool   $hidePercentageSign    hide "%" sign
     * @param string $decimalSeparator
     * @param string $thousandSeparator
     * @param bool   $roundValues           This option rounds the float values into a int using ceil()
     * @param bool   $removeEmptyDecimals
     *
     * @return string an html with the score modified
     */
    public static function show_score(
        $score,
        $weight,
        $show_percentage = true,
        $use_platform_settings = true,
        $show_only_percentage = false,
        $hidePercentageSign = false,
        $decimalSeparator = '.',
        $thousandSeparator = ',',
        $roundValues = false,
        $removeEmptyDecimals = false
    ) {
        if (is_null($score) && is_null($weight)) {
            return '-';
        }

        $decimalSeparator = empty($decimalSeparator) ? '.' : $decimalSeparator;
        $thousandSeparator = empty($thousandSeparator) ? ',' : $thousandSeparator;

        if ($use_platform_settings) {
            $result = self::convertScoreToPlatformSetting($score, $weight);
            $score = $result['score'];
            $weight = $result['weight'];
        }

        // Keep a raw numeric percentage for model mapping BEFORE string formatting
        $percentageRaw = (100 * (float) $score) / ((0 != (float) $weight) ? (float) $weight : 1);

        // Formats values
        $percentage = float_format($percentageRaw, 1);
        $score      = float_format($score, 1);
        $weight     = float_format($weight, 1);

        if ($roundValues) {
            $whole = floor($percentage);
            $fraction = $percentage - $whole;
            $percentage = ($fraction >= 0.5) ? ceil($percentage) : round($percentage);

            $whole = floor($score);
            $fraction = $score - $whole;
            $score = ($fraction >= 0.5) ? ceil($score) : round($score);

            $whole = floor($weight);
            $fraction = $weight - $whole;
            $weight = ($fraction >= 0.5) ? ceil($weight) : round($weight);
        } else {
            $percentage = float_format($percentage, 1, $decimalSeparator, $thousandSeparator);
            $score      = float_format($score, 1, $decimalSeparator, $thousandSeparator);
            $weight     = float_format($weight, 1, $decimalSeparator, $thousandSeparator);
        }

        // Build base HTML (percentage or score/weight)
        if ($show_percentage) {
            $percentageSign = $hidePercentageSign ? '' : ' %';
            $html = $show_only_percentage
                ? ($percentage . $percentageSign)
                : ($percentage . $percentageSign . ' (' . $score . ' / ' . $weight . ')');
        } else {
            if ($removeEmptyDecimals && ScoreDisplay::hasEmptyDecimals($weight)) {
                $weight = round($weight);
            }
            $html = $score . ' / ' . $weight;
        }

        $bucket = self::convertScoreToModel($percentageRaw);
        if ($bucket !== null) {
            $html = self::getModelStyle($bucket, $percentageRaw);
        }

        // If the platform forces a format, it overrides everything (including the model badge)
        $format = (int) api_get_setting('exercise.exercise_score_format');
        if (!empty($format)) {
            $html = ScoreDisplay::instance()->display_score([$score, $weight], $format);
        }

        return Display::span($html, ['class' => 'score_exercise']);
    }

    /**
     * @param array $model
     * @param float $percentage
     *
     * @return string
     */
    public static function getModelStyle($bucket, $percentage)
    {
        $rawClass = (string) ($bucket['css_class'] ?? '');
        $twClass  = self::mapScoreCssClass($rawClass);

        // Accept both 'name' and 'variable'
        $key   = isset($bucket['name']) ? 'name' : (isset($bucket['variable']) ? 'variable' : null);
        $raw   = $key ? (string) $bucket[$key] : '';
        $label = $raw !== '' ? get_lang($raw) : '';
        $show  = (int) ($bucket['display_score_name'] ?? 0) === 1;

        $base = 'inline-block px-2 py-1 rounded';

        if ($show && $label !== '') {
            return '<span class="' . htmlspecialchars($base . ' ' . $twClass) . '">' .
                htmlspecialchars($label) . '</span>';
        }

        return '<span class="' . htmlspecialchars($base . ' ' . $twClass) . '" ' .
            'title="' . htmlspecialchars($label) . '" aria-label="' . htmlspecialchars($label) . '">' .
            '&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;' .
            '</span>';
    }

    /**
     * Map legacy css_class (e.g., "btn-danger") to Tailwind utility classes
     * defined in Chamilo 2's theme (danger/success/warning/info).
     * If a Tailwind class list is already provided, pass-through.
     */
    private static function mapScoreCssClass(string $cssClass): string
    {
        $cssClass = trim($cssClass);

        // Legacy → Tailwind mapping
        $map = [
            'btn-success' => 'bg-success text-success-button-text',
            'btn-warning' => 'bg-warning text-warning-button-text',
            'btn-danger'  => 'bg-danger text-danger-button-text',
            'btn-info'    => 'bg-info text-info-button-text',

            // Also accept short tokens if someone uses "success" directly
            'success' => 'bg-success text-success-button-text',
            'warning' => 'bg-warning text-warning-button-text',
            'danger'  => 'bg-danger text-danger-button-text',
            'info'    => 'bg-info text-info-button-text',
        ];

        if (isset($map[$cssClass])) {
            return $map[$cssClass];
        }

        // If it already looks like Tailwind utility classes, keep as-is
        if (strpos($cssClass, ' ') !== false || preg_match('/[a-z]+-[a-z0-9\-]+/i', $cssClass)) {
            return $cssClass;
        }

        // Neutral fallback
        return 'bg-gray-20 text-gray-90';
    }

    /**
     * @param float $percentage value between 0 and 100
     *
     * @return string
     */
    public static function convertScoreToModel($percentage): ?array
    {
        $model = self::getCourseScoreModel();
        if (empty($model) || empty($model['score_list'])) {
            return null;
        }

        foreach ($model['score_list'] as $bucket) {
            $min = (float) ($bucket['min'] ?? 0);
            $max = (float) ($bucket['max'] ?? 0);

            if ($percentage >= $min && $percentage <= $max) {
                // Propagate the model flag to the bucket
                $bucket['display_score_name'] = (int) ($model['display_score_name'] ?? 0);
                // Precompute label for convenience (optional)
                $bucket['label'] = self::scoreLabel($bucket);
                return $bucket;
            }
        }

        return null;
    }

    private static function scoreLabel(array $row): string
    {
        $key = isset($row['name']) ? 'name' : (isset($row['variable']) ? 'variable' : null);
        if (!$key) {
            return '';
        }
        $value = (string) $row[$key];
        return get_lang($value);
    }

    /**
     * @return array
     */
    public static function getCourseScoreModel(): array
    {
        $modelList = self::getScoreModels();
        if (empty($modelList) || empty($modelList['models'])) {
            return [];
        }

        // Read the configured model id from course settings
        $scoreModelId = (int) api_get_course_setting('score_model_id');

        // first available model
        $selected = $modelList['models'][0];

        if ($scoreModelId !== -1) {
            foreach ($modelList['models'] as $m) {
                if ((int) ($m['id'] ?? 0) === $scoreModelId) {
                    $selected = $m;
                    break;
                }
            }
        }

        // do NOT show name unless explicitly enabled
        $selected['display_score_name'] = (int) ($selected['display_score_name'] ?? 0);

        return $selected;
    }

    /**
     * @return array
     */
    public static function getScoreModels()
    {
        return api_get_setting('exercise.score_grade_model', true);
    }

    /**
     * @param float  $score
     * @param float  $weight
     * @param string $passPercentage
     *
     * @return bool
     */
    public static function isSuccessExerciseResult($score, $weight, $passPercentage)
    {
        $percentage = float_format(
            ($score / (0 != $weight ? $weight : 1)) * 100,
            1
        );
        if (isset($passPercentage) && !empty($passPercentage)) {
            if ($percentage >= $passPercentage) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $name
     * @param $weight
     * @param $selected
     *
     * @return bool
     */
    public static function addScoreModelInput(
        FormValidator $form,
        $name,
        $weight,
        $selected
    ) {
        $model = self::getCourseScoreModel();
        if (empty($model)) {
            return false;
        }

        /** @var HTML_QuickForm_select $element */
        $element = $form->createElement(
            'select',
            $name,
            get_lang('Score'),
            [],
            ['class' => 'exercise_mark_select']
        );

        foreach ($model['score_list'] as $item) {
            $i = api_number_format($item['score_to_qualify'] / 100 * $weight, 2);
            $label = self::getModelStyle($item, $i);
            $attributes = [
                'class' => $item['css_class'],
            ];
            if ($selected == $i) {
                $attributes['selected'] = 'selected';
            }
            $element->addOption($label, $i, $attributes);
        }
        $form->addElement($element);
    }

    /**
     * @return string
     */
    public static function getJsCode()
    {
        // Filling the scores with the right colors.
        $models = self::getCourseScoreModel();
        $cssListToString = '';
        if (!empty($models)) {
            $cssList = array_column($models['score_list'], 'css_class');
            $cssListToString = implode(' ', $cssList);
        }

        if (empty($cssListToString)) {
            return '';
        }
        $js = <<<EOT

        function updateSelect(element) {
            var spanTag = element.parent().find('span.filter-option');
            var value = element.val();
            var selectId = element.attr('id');
            var optionClass = $('#' + selectId + ' option[value="'+value+'"]').attr('class');
            spanTag.removeClass('$cssListToString');
            spanTag.addClass(optionClass);
        }

        $(function() {
            // Loading values
            $('.exercise_mark_select').on('loaded.bs.select', function() {
                updateSelect($(this));
            });
            // On change
            $('.exercise_mark_select').on('changed.bs.select', function() {
                updateSelect($(this));
            });
        });
EOT;

        return $js;
    }

    /**
     * @param float  $score
     * @param float  $weight
     * @param string $pass_percentage
     *
     * @return string
     */
    public static function showSuccessMessage($score, $weight, $pass_percentage)
    {
        $res = '';
        if (self::isPassPercentageEnabled($pass_percentage)) {
            $isSuccess = self::isSuccessExerciseResult(
                $score,
                $weight,
                $pass_percentage
            );

            if ($isSuccess) {
                $html = get_lang('Congratulations you passed the test!');
                $icon = Display::getMdiIcon('check-circle', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Correct'));
            } else {
                $html = get_lang('You didn\'t reach the minimum score');
                $icon = Display::getMdiIcon('alert', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Wrong'));
            }
            $html = Display::tag('h4', $html);
            $html .= Display::tag(
                'h5',
                $icon,
                ['style' => 'width:40px; padding:2px 10px 0px 0px']
            );
            $res = $html;
        }

        return $res;
    }

    /**
     * Return true if pass_pourcentage activated (we use the pass pourcentage feature
     * return false if pass_percentage = 0 (we don't use the pass pourcentage feature.
     *
     * @param $value
     *
     * @return bool
     *              In this version, pass_percentage and show_success_message are disabled if
     *              pass_percentage is set to 0
     */
    public static function isPassPercentageEnabled($value)
    {
        return $value > 0;
    }

    /**
     * Converts a numeric value in a percentage example 0.66666 to 66.67 %.
     *
     * @param $value
     *
     * @return float Converted number
     */
    public static function convert_to_percentage($value)
    {
        $return = '-';
        if ('' != $value) {
            $return = float_format($value * 100, 1).' %';
        }

        return $return;
    }

    /**
     * Getting all active exercises from a course from a session
     * (if a session_id is provided we will show all the exercises in the course +
     * all exercises in the session).
     *
     * @param array  $course_info
     * @param int    $session_id
     * @param bool   $check_publication_dates
     * @param string $search                  Search exercise name
     * @param bool   $search_all_sessions     Search exercises in all sessions
     * @param   int     0 = only inactive exercises
     *                  1 = only active exercises,
     *                  2 = all exercises
     *                  3 = active <> -1
     *
     * @return CQuiz[]
     */
    public static function get_all_exercises(
        $course_info = null,
        $session_id = 0,
        $check_publication_dates = false,
        $search = '',
        $search_all_sessions = false,
        $active = 2,
        bool $includeDeleted = false
    ) {
        $course_id = api_get_course_int_id();
        if (!empty($course_info) && !empty($course_info['real_id'])) {
            $course_id = $course_info['real_id'];
        }

        if (-1 == $session_id) {
            $session_id = 0;
        }
        $course = api_get_course_entity($course_id);
        $session = api_get_session_entity($session_id);

        if (null === $course) {
            return [];
        }

        $repo = Container::getQuizRepository();

        return $repo
            ->findAllByCourse(
                $course,
                $session,
                (string) $search,
                $active,
                true,
                null,
                $includeDeleted
            )
            ->getQuery()
            ->getResult()
            ;
    }

    /**
     * Getting all exercises (active only or all)
     * from a course from a session
     * (if a session_id is provided we will show all the exercises in the
     * course + all exercises in the session).
     */
    public static function get_all_exercises_for_course_id(
        int $courseId,
        int $sessionId = 0,
        bool $onlyActiveExercises = true
    ): array {
        if ($courseId <= 0) {
            return [];
        }

        $course  = api_get_course_entity($courseId);
        $session = api_get_session_entity($sessionId);

        $repo = Container::getQuizRepository();

        $qb = $repo->getResourcesByCourse($course, $session);

        $qb->andWhere('links.deletedAt IS NULL');
        $qb->andWhere('links.endVisibilityAt IS NULL');
        if ($onlyActiveExercises) {
            $qb->andWhere('links.visibility = 2');
        } else {
            $qb->andWhere('links.visibility IN (0,2)');
        }

        $qb->orderBy('resource.title', 'ASC');

        $exercises = $qb->getQuery()->getResult();

        $exerciseList = [];
        foreach ($exercises as $exercise) {
            $exerciseList[] = [
                'iid' => $exercise->getIid(),
                'title' => $exercise->getTitle(),
            ];
        }

        return $exerciseList;
    }

    /**
     * Gets the position of the score based in a given score (result/weight)
     * and the exe_id based in the user list
     * (NO Exercises in LPs ).
     *
     * @param float  $my_score      user score to be compared *attention*
     *                              $my_score = score/weight and not just the score
     * @param int    $my_exe_id     exe id of the exercise
     *                              (this is necessary because if 2 students have the same score the one
     *                              with the minor exe_id will have a best position, just to be fair and FIFO)
     * @param int    $exercise_id
     * @param string $course_code
     * @param int    $session_id
     * @param array  $user_list
     * @param bool   $return_string
     *
     * @return int the position of the user between his friends in a course
     *             (or course within a session)
     */
    public static function get_exercise_result_ranking(
        $my_score,
        $my_exe_id,
        $exercise_id,
        $course_code,
        $session_id = 0,
        $user_list = [],
        $return_string = true
    ) {
        //No score given we return
        if (is_null($my_score)) {
            return '-';
        }
        if (empty($user_list)) {
            return '-';
        }

        $best_attempts = [];
        foreach ($user_list as $user_data) {
            $user_id = $user_data['user_id'];
            $best_attempts[$user_id] = self::get_best_attempt_by_user(
                $user_id,
                $exercise_id,
                $course_code,
                $session_id
            );
        }

        if (empty($best_attempts)) {
            return 1;
        } else {
            $position = 1;
            $my_ranking = [];
            foreach ($best_attempts as $user_id => $result) {
                if (!empty($result['max_score']) && 0 != intval($result['max_score'])) {
                    $my_ranking[$user_id] = $result['score'] / $result['max_score'];
                } else {
                    $my_ranking[$user_id] = 0;
                }
            }
            //if (!empty($my_ranking)) {
            asort($my_ranking);
            $position = count($my_ranking);
            if (!empty($my_ranking)) {
                foreach ($my_ranking as $user_id => $ranking) {
                    if ($my_score >= $ranking) {
                        if ($my_score == $ranking && isset($best_attempts[$user_id]['exe_id'])) {
                            $exe_id = $best_attempts[$user_id]['exe_id'];
                            if ($my_exe_id < $exe_id) {
                                $position--;
                            }
                        } else {
                            $position--;
                        }
                    }
                }
            }
            //}
            $return_value = [
                'position' => $position,
                'count' => count($my_ranking),
            ];

            if ($return_string) {
                if (!empty($position) && !empty($my_ranking)) {
                    $return_value = $position.'/'.count($my_ranking);
                } else {
                    $return_value = '-';
                }
            }

            return $return_value;
        }
    }

    /**
     * Get the best attempt in a exercise (NO Exercises in LPs ).
     *
     * @param int $exercise_id
     * @param int $courseId
     * @param int $session_id
     *
     * @return array
     */
    public static function get_best_attempt_in_course($exercise_id, $courseId, $session_id)
    {
        $user_results = Event::get_all_exercise_results(
            $exercise_id,
            $courseId,
            $session_id,
            false
        );

        $best_score_data = [];
        $best_score = 0;
        if (!empty($user_results)) {
            foreach ($user_results as $result) {
                if (!empty($result['max_score']) &&
                    0 != intval($result['max_score'])
                ) {
                    $score = $result['score'] / $result['max_score'];
                    if ($score >= $best_score) {
                        $best_score = $score;
                        $best_score_data = $result;
                    }
                }
            }
        }

        return $best_score_data;
    }

    /**
     * Get the best score in a exercise (NO Exercises in LPs ).
     *
     * @param int $user_id
     * @param int $exercise_id
     * @param int $courseId
     * @param int $session_id
     *
     * @return array
     */
    public static function get_best_attempt_by_user(
        $user_id,
        $exercise_id,
        $courseId,
        $session_id
    ) {
        $user_results = Event::get_all_exercise_results(
            $exercise_id,
            $courseId,
            $session_id,
            false,
            $user_id
        );
        $best_score_data = [];
        $best_score = 0;
        if (!empty($user_results)) {
            foreach ($user_results as $result) {
                if (!empty($result['max_score']) && 0 != (float) $result['max_score']) {
                    $score = $result['score'] / $result['max_score'];
                    if ($score >= $best_score) {
                        $best_score = $score;
                        $best_score_data = $result;
                    }
                }
            }
        }

        return $best_score_data;
    }

    /**
     * Get average score by score (NO Exercises in LPs ).
     *
     * @param int $courseId
     * @param    int    session id
     *
     * @return float Average score
     */
    public static function get_average_score_by_course($courseId, $session_id)
    {
        $user_results = Event::get_all_exercise_results_by_course(
            $courseId,
            $session_id,
            false
        );
        $avg_score = 0;
        if (!empty($user_results)) {
            foreach ($user_results as $result) {
                if (!empty($result['max_score']) && 0 != intval(
                        $result['max_score']
                    )
                ) {
                    $score = $result['score'] / $result['max_score'];
                    $avg_score += $score;
                }
            }
            // We assume that all max_score
            $avg_score = $avg_score / count($user_results);
        }

        return $avg_score;
    }

    /**
     * @param int $user_id
     * @param int $courseId
     * @param int $session_id
     *
     * @return float|int
     */
    public static function get_average_score_by_course_by_user(
        $user_id,
        $courseId,
        $session_id
    ) {
        $user_results = Event::get_all_exercise_results_by_user(
            $user_id,
            $courseId,
            $session_id
        );
        $avg_score = 0;
        if (!empty($user_results)) {
            foreach ($user_results as $result) {
                if (!empty($result['max_score']) && 0 != intval($result['max_score'])) {
                    $score = $result['score'] / $result['max_score'];
                    $avg_score += $score;
                }
            }
            // We assume that all max_score
            $avg_score = ($avg_score / count($user_results));
        }

        return $avg_score;
    }

    /**
     * Get average score by score (NO Exercises in LPs ).
     *
     * @param int $exercise_id
     * @param int $courseId
     * @param int $session_id
     * @param int $user_count
     *
     * @return float Best average score
     */
    public static function get_best_average_score_by_exercise(
        $exercise_id,
        $courseId,
        $session_id,
        $user_count
    ) {
        $user_results = Event::get_best_exercise_results_by_user(
            $exercise_id,
            $courseId,
            $session_id
        );
        $avg_score = 0;
        if (!empty($user_results)) {
            foreach ($user_results as $result) {
                if (!empty($result['max_score']) && 0 != intval($result['max_score'])) {
                    $score = $result['score'] / $result['max_score'];
                    $avg_score += $score;
                }
            }
            // We asumme that all max_score
            if (!empty($user_count)) {
                $avg_score = float_format($avg_score / $user_count, 1) * 100;
            } else {
                $avg_score = 0;
            }
        }

        return $avg_score;
    }

    /**
     * Get student results (only in completed exercises) stats by question.
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public static function getStudentStatsByQuestion(
        int $questionId,
        int $exerciseId,
        string $courseCode,
        int $sessionId,
        bool $onlyStudent = false
    ): array
    {
        $questionId = (int) $questionId;
        $exerciseId = (int) $exerciseId;
        $sessionId = (int) $sessionId;
        $courseId = api_get_course_int_id($courseCode);

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('MAX(a.marks) AS max', 'MIN(a.marks) AS min', 'AVG(a.marks) AS average')
            ->from(TrackEExercise::class, 'e')
        ;
        if ($onlyStudent) {
            if (empty($sessionId)) {
                $qb
                    ->innerJoin(
                        CourseRelUser::class,
                        'c',
                        'WITH',
                        'e.user = c.user AND e.course = c.course AND c.status = :studentStatus AND c.relationType <> 2'
                    )
                    ->setParameter('studentStatus', STUDENT)
                ;
            } else {
                $qb
                    ->innerJoin(
                        SessionRelCourseRelUser::class,
                        'sc',
                        'WITH',
                        'e.user = sc.user AND e.course = sc.course AND e.session = sc.session AND sc.status = :studentStatus'
                    )
                    ->setParameter('studentStatus', SessionEntity::STUDENT)
                ;
            }
        }
        $qb
            ->innerJoin(TrackEAttempt::class, 'a', 'WITH', 'a.trackExercise = e')
            ->where('e.quiz = :exerciseId')
            ->andWhere('e.course = :courseId')
            ->andWhere('a.questionId = :questionId')
            ->andWhere("e.status IN ('', 'completed')")
            ->setMaxResults(1)
            ->setParameter('exerciseId', $exerciseId)
            ->setParameter('courseId', (int) $courseId)
            ->setParameter('questionId', $questionId)
        ;
        self::restrictToSession($qb, $sessionId, 'IDENTITY(e.session)', 'e.session');

        // The aggregates of the raw query came back as floats (NULL without any attempt; Oracle gives that NULL as '').
        return array_map(
            static fn ($value) => (null === $value || '' === $value) ? null : (float) $value,
            $qb->getQuery()->getArrayResult()[0] ?? []
        );
    }

    /**
     * Get the correct answer count for a fill blanks question.
     *
     * @param int $question_id
     * @param int $exercise_id
     *
     * @return array
     */
    public static function getNumberStudentsFillBlanksAnswerCount(
        $question_id,
        $exercise_id
    ) {
        $listStudentsId = [];
        $listAllStudentInfo = CourseManager::get_student_list_from_course_code(
            api_get_course_id(),
            true
        );
        foreach ($listAllStudentInfo as $i => $listStudentInfo) {
            $listStudentsId[] = $listStudentInfo['user_id'];
        }

        $listFillTheBlankResult = FillBlanks::getFillTheBlankResult(
            $exercise_id,
            $question_id,
            $listStudentsId,
            '1970-01-01',
            '3000-01-01'
        );

        $arrayCount = [];

        foreach ($listFillTheBlankResult as $resultCount) {
            foreach ($resultCount as $index => $count) {
                //this is only for declare the array index per answer
                $arrayCount[$index] = 0;
            }
        }

        foreach ($listFillTheBlankResult as $resultCount) {
            foreach ($resultCount as $index => $count) {
                $count = (0 === $count) ? 1 : 0;
                $arrayCount[$index] += $count;
            }
        }

        return $arrayCount;
    }

    /**
     * Get number of answers to hotspot questions.
     */
    public static function getNumberStudentsAnswerHotspotCount(
        int    $answerId,
        int    $questionId,
        int    $exerciseId,
        string $courseCode,
        int $sessionId
    ): int
    {
        $questionId = (int) $questionId;
        $answerId = (int) $answerId;
        $exerciseId = (int) $exerciseId;
        $courseId = api_get_course_int_id($courseCode);
        $sessionId = (int) $sessionId;

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(e.user) AS exe_user_id')
            ->distinct()
            ->from(TrackEExercise::class, 'e')
            ->innerJoin(TrackEHotspot::class, 'a', 'WITH', 'a.hotspotExeId = e.exeId')
            ->innerJoin(CourseEntity::class, 'c', 'WITH', 'a.course = c')
        ;
        if (empty($sessionId)) {
            $qb
                ->innerJoin(CourseRelUser::class, 'cu', 'WITH', 'cu.course = c AND cu.user = e.user')
                ->andWhere('cu.relationType <> 2 AND cu.status = :studentStatus')
                ->setParameter('studentStatus', STUDENT)
            ;
        } else {
            $qb
                ->innerJoin(
                    SessionRelCourseRelUser::class,
                    'cu',
                    'WITH',
                    'cu.course = c AND cu.user = e.user AND e.session = cu.session'
                )
                ->andWhere('cu.status = :studentStatus')
                ->setParameter('studentStatus', SessionEntity::STUDENT)
            ;
        }
        $qb
            ->andWhere('e.quiz = :exerciseId')
            ->andWhere('a.course = :courseId')
            ->andWhere('a.hotspotAnswerId = :answerId')
            ->andWhere('a.hotspotQuestionId = :questionId')
            ->andWhere('a.hotspotCorrect = true')
            ->andWhere("e.status IN ('', 'completed')")
            ->setParameter('exerciseId', $exerciseId)
            ->setParameter('courseId', (int) $courseId)
            ->setParameter('answerId', $answerId)
            ->setParameter('questionId', $questionId)
        ;
        self::restrictToSession($qb, $sessionId, 'IDENTITY(e.session)', 'e.session');

        return count($qb->getQuery()->getArrayResult());
    }

    /**
     * Get the number of times an answer was selected.
     */
    public static function getCountOfAnswers(
        int $answerId,
        int $questionId,
        int $exerciseId,
        string $courseCode,
        int $sessionId,
        $questionType = null,
    ): int
    {
        $answerId = (int) $answerId;
        $questionId = (int) $questionId;
        $exerciseId = (int) $exerciseId;
        $courseId = api_get_course_int_id($courseCode);
        $sessionId = (int) $sessionId;

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(a.answer) AS total')
            ->from(TrackEExercise::class, 'e')
            ->innerJoin(TrackEAttempt::class, 'a', 'WITH', 'a.trackExercise = e')
            ->innerJoin(CourseEntity::class, 'c', 'WITH', 'c = e.course')
        ;
        if (empty($sessionId)) {
            $qb
                ->innerJoin(CourseRelUser::class, 'cu', 'WITH', 'cu.course = c AND cu.user = e.user')
                ->andWhere('cu.relationType <> 2 AND cu.status = :studentStatus')
                ->setParameter('studentStatus', STUDENT)
            ;
        } else {
            $qb
                ->innerJoin(
                    SessionRelCourseRelUser::class,
                    'cu',
                    'WITH',
                    'cu.course = e.course AND cu.user = e.user AND e.session = cu.session'
                )
                ->andWhere('cu.status = :studentStatus')
                ->setParameter('studentStatus', SessionEntity::STUDENT)
            ;
        }
        $qb
            ->andWhere('e.quiz = :exerciseId')
            ->andWhere('e.course = :courseId')
            ->andWhere('a.questionId = :questionId')
            ->andWhere("e.status IN ('', 'completed')")
            ->setParameter('exerciseId', $exerciseId)
            ->setParameter('courseId', (int) $courseId)
            ->setParameter('questionId', $questionId)
        ;
        if (FILL_IN_BLANKS !== $questionType) {
            // The answer is a text column compared with the number, as before.
            $qb->andWhere('a.answer = :answerId')->setParameter('answerId', $answerId);
        }
        self::restrictToSession($qb, $sessionId, 'IDENTITY(e.session)', 'e.session');

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Return an HTML select menu with the student groups.
     *
     * @param string $name     is the name and the id of the <select>
     * @param string $default  default value for option
     * @param string $onchange
     *
     * @return string the html code of the <select>
     */
    public static function displayGroupMenu($name, $default, $onchange = "")
    {
        // check the default value of option
        $tabSelected = [$default => " selected='selected' "];
        $res = "<select name='$name' id='$name' onchange='".$onchange."' >";
        $res .= "<option value='-1'".$tabSelected["-1"].">-- ".get_lang('All groups')." --</option>";
        $res .= "<option value='0'".$tabSelected["0"].">- ".get_lang('Not in a group')." -</option>";
        $groups = GroupManager::get_group_list();
        $currentCatId = 0;
        $countGroups = count($groups);
        for ($i = 0; $i < $countGroups; $i++) {
            $category = GroupManager::get_category_from_group($groups[$i]['iid']);
            if ($category['id'] != $currentCatId) {
                $res .= "<option value='-1' disabled='disabled'>".$category['title']."</option>";
                $currentCatId = $category['id'];
            }
            $res .= "<option ".$tabSelected[$groups[$i]['id']]."style='margin-inline-start:40px' value='".
                $groups[$i]["iid"]."'>".
                $groups[$i]["name"].
                "</option>";
        }
        $res .= "</select>";

        return $res;
    }

    public static function create_chat_exercise_session($exe_id)
    {
        $exeId = (int) $exe_id;
        if ($exeId <= 0) {
            return;
        }

        if (!isset($_SESSION['current_exercises']) || !is_array($_SESSION['current_exercises'])) {
            $_SESSION['current_exercises'] = [];
        }
        $_SESSION['current_exercises'][$exeId] = true;

        try {
            /** @var AiHelper $aiHelper */
            $aiHelper = Container::$container->get(AiHelper::class);
            $aiHelper->markUserInTest((int) $exeId);
        } catch (\Throwable $e) {
            // Ignore on legacy context (no hard dependency).
        }
    }

    public static function delete_chat_exercise_session($exe_id)
    {
        $exeId = (int) $exe_id;
        if ($exeId <= 0) {
            return;
        }

        if (isset($_SESSION['current_exercises']) && is_array($_SESSION['current_exercises'])) {
            unset($_SESSION['current_exercises'][$exeId]);

            if (empty($_SESSION['current_exercises'])) {
                unset($_SESSION['current_exercises']);
            }
        }

        try {
            /** @var AiHelper $aiHelper */
            $aiHelper = Container::$container->get(AiHelper::class);
            $aiHelper->clearUserInTest((int) $exeId);
        } catch (\Throwable $e) {
            // Ignore on legacy context (no hard dependency).
        }
    }

    /**
     * Display the exercise results.
     *
     * @param Exercise $objExercise
     * @param int      $exeId
     * @param bool     $save_user_result save users results (true) or just show the results (false)
     * @param string   $remainingMessage
     * @param bool     $allowSignature
     * @param bool     $allowExportPdf
     * @param bool     $isExport
     */
    public static function displayQuestionListByAttempt(
        $objExercise,
        $exeId,
        $save_user_result = false,
        $remainingMessage = '',
        $allowSignature = false,
        $allowExportPdf = false,
        $isExport = false
    ) {
        $origin = api_get_origin();
        $courseId = api_get_course_int_id();
        $courseCode = api_get_course_id();
        $sessionId = api_get_session_id();

        // Getting attempt info
        $exercise_stat_info = $objExercise->get_stat_track_exercise_info_by_exe_id($exeId);

        // Getting question list
        $question_list = [];
        $studentInfo = [];
        if (!empty($exercise_stat_info['data_tracking'])) {
            $studentInfo = api_get_user_info($exercise_stat_info['exe_user_id']);
            $question_list = explode(',', $exercise_stat_info['data_tracking']);
        } else {
            // Try getting the question list only if save result is off
            if (false == $save_user_result) {
                $question_list = $objExercise->get_validated_question_list();
            }
            if (in_array(
                $objExercise->getFeedbackType(),
                [EXERCISE_FEEDBACK_TYPE_DIRECT, EXERCISE_FEEDBACK_TYPE_POPUP]
            )) {
                $question_list = $objExercise->get_validated_question_list();
            }
        }

        if ($objExercise->getResultAccess()) {
            $hasResultsAccess = $objExercise->hasResultsAccess($exercise_stat_info);
            // The limit hides the results of a finished attempt: it must not prevent an open one from being closed.
            $isClosingAttempt = $save_user_result && 'incomplete' === ($exercise_stat_info['status'] ?? '');
            if (!$hasResultsAccess && !$isClosingAttempt) {
                echo Display::return_message(
                    sprintf(get_lang('You have passed the %s minutes limit to see the results.'), $objExercise->getResultsAccess())
                );

                return false;
            }

            if ($hasResultsAccess) {
                $url = api_get_path(WEB_CODE_PATH).'exercise/overview.php?'.api_get_cidreq().'&exerciseId='.$objExercise->id;
                echo $objExercise->returnTimeLeftDiv();
                echo $objExercise->showSimpleTimeControl(
                    $objExercise->getResultAccessTimeDiff($exercise_stat_info),
                    $url
                );
            }
        }

        $counter = 1;
        $total_score = $total_weight = 0;
        $exerciseContent = null;

        // Hide results
        $show_results = false;
        $show_only_score = false;
        if (in_array($objExercise->results_disabled,
            [
                RESULT_DISABLE_SHOW_ONLY_IN_CORRECT_ANSWER,
                RESULT_DISABLE_SHOW_SCORE_AND_EXPECTED_ANSWERS,
                RESULT_DISABLE_SHOW_SCORE_AND_EXPECTED_ANSWERS_AND_RANKING,
            ]
        )) {
            $show_results = true;
        }

        if (in_array(
            $objExercise->results_disabled,
            [
                RESULT_DISABLE_SHOW_SCORE_ONLY,
                RESULT_DISABLE_SHOW_FINAL_SCORE_ONLY_WITH_CATEGORIES,
                RESULT_DISABLE_RANKING,
            ]
        )
        ) {
            $show_only_score = true;
        }

        // Not display expected answer, but score, and feedback
        $show_all_but_expected_answer = false;
        if (RESULT_DISABLE_SHOW_SCORE_ONLY == $objExercise->results_disabled &&
            EXERCISE_FEEDBACK_TYPE_END == $objExercise->getFeedbackType()
        ) {
            $show_all_but_expected_answer = true;
            $show_results = true;
            $show_only_score = false;
        }

        $showTotalScoreAndUserChoicesInLastAttempt = true;
        $showTotalScore = true;
        $showQuestionScore = true;
        $attemptResult = [];

        if (in_array(
            $objExercise->results_disabled,
            [
                RESULT_DISABLE_SHOW_SCORE_ATTEMPT_SHOW_ANSWERS_LAST_ATTEMPT,
                RESULT_DISABLE_SHOW_SCORE_ATTEMPT_SHOW_ANSWERS_LAST_ATTEMPT_NO_FEEDBACK,
                RESULT_DISABLE_DONT_SHOW_SCORE_ONLY_IF_USER_FINISHES_ATTEMPTS_SHOW_ALWAYS_FEEDBACK,
            ])
        ) {
            $show_only_score = true;
            $show_results = true;
            $numberAttempts = 0;
            if ($objExercise->attempts > 0) {
                $attempts = Event::getExerciseResultsByUser(
                    api_get_user_id(),
                    $objExercise->id,
                    $courseId,
                    $sessionId,
                    $exercise_stat_info['orig_lp_id'],
                    $exercise_stat_info['orig_lp_item_id'],
                    'desc'
                );
                if ($attempts) {
                    $numberAttempts = count($attempts);
                }

                if ($save_user_result) {
                    $numberAttempts++;
                }

                $showTotalScore = false;
                if (RESULT_DISABLE_SHOW_SCORE_ATTEMPT_SHOW_ANSWERS_LAST_ATTEMPT == $objExercise->results_disabled) {
                    $showTotalScore = true;
                }
                $showTotalScoreAndUserChoicesInLastAttempt = false;
                if ($numberAttempts >= $objExercise->attempts) {
                    $showTotalScore = true;
                    $show_results = true;
                    $show_only_score = false;
                    $showTotalScoreAndUserChoicesInLastAttempt = true;
                }

                if (RESULT_DISABLE_SHOW_SCORE_ATTEMPT_SHOW_ANSWERS_LAST_ATTEMPT_NO_FEEDBACK == $objExercise->results_disabled) {
                    $showTotalScore = true;
                    $show_results = true;
                    $show_only_score = false;
                    $showTotalScoreAndUserChoicesInLastAttempt = false;
                    if ($numberAttempts >= $objExercise->attempts) {
                        $showTotalScoreAndUserChoicesInLastAttempt = true;
                    }

                    // Check if the current attempt is the last.
                    if (false === $save_user_result && !empty($attempts)) {
                        $showTotalScoreAndUserChoicesInLastAttempt = false;
                        $position = 1;
                        foreach ($attempts as $attempt) {
                            if ($exeId == $attempt['exe_id']) {
                                break;
                            }
                            $position++;
                        }

                        if ($position == $objExercise->attempts) {
                            $showTotalScoreAndUserChoicesInLastAttempt = true;
                        }
                    }
                }
            }

            if (RESULT_DISABLE_DONT_SHOW_SCORE_ONLY_IF_USER_FINISHES_ATTEMPTS_SHOW_ALWAYS_FEEDBACK ==
                $objExercise->results_disabled
            ) {
                $show_only_score = false;
                $show_results = true;
                $show_all_but_expected_answer = false;
                $showTotalScore = false;
                $showQuestionScore = false;
                if ($numberAttempts >= $objExercise->attempts) {
                    $showTotalScore = true;
                    $showQuestionScore = true;
                }
            }
        }

        // When exporting to PDF hide feedback/comment/score show warning in hotspot.
        if ($allowExportPdf && $isExport) {
            $showTotalScore = false;
            $showQuestionScore = false;
            $objExercise->feedback_type = 2;
            $objExercise->hideComment = true;
            $objExercise->hideNoAnswer = true;
            $objExercise->results_disabled = 0;
            $objExercise->hideExpectedAnswer = true;
            $show_results = true;
        }

        if ('embeddable' !== $origin &&
            !empty($exercise_stat_info['exe_user_id']) &&
            !empty($studentInfo)
        ) {
            // Shows exercise header.
            echo $objExercise->showExerciseResultHeader(
                $studentInfo,
                $exercise_stat_info,
                $save_user_result,
                $allowSignature,
                $allowExportPdf
            );
        }

        $question_list_answers = [];
        $category_list = [];
        $loadChoiceFromSession = false;
        $fromDatabase = true;
        $exerciseResult = null;
        $exerciseResultCoordinates = null;
        $delineationResults = null;
        if (true === $save_user_result && in_array(
            $objExercise->getFeedbackType(),
            [EXERCISE_FEEDBACK_TYPE_DIRECT, EXERCISE_FEEDBACK_TYPE_POPUP]
        )) {
            $loadChoiceFromSession = true;
            $fromDatabase = false;
            $exerciseResult = Session::read('exerciseResult');
            $exerciseResultCoordinates = Session::read('exerciseResultCoordinates');
            $delineationResults = Session::read('hotspot_delineation_result');
            $delineationResults = isset($delineationResults[$objExercise->id]) ? $delineationResults[$objExercise->id] : null;
        }

        $countPendingQuestions = 0;
        $result = [];
        $panelsByParent = [];
        $finalOrder = [];
        if (!empty($question_list)) {
            $parentMap = [];
            $mediaChildren = []; // pid => ['first_idx'=>int, 'children'=>int[]]
            foreach ($question_list as $idx => $qid) {
                $q = Question::read($qid, $objExercise->course);
                $pid = (int) ($q->parent_id ?: 0);
                $parentMap[$qid] = $pid;
                if ($pid > 0) {
                    if (!isset($mediaChildren[$pid])) {
                        $mediaChildren[$pid] = ['first_idx' => $idx, 'children' => []];
                    }
                    $mediaChildren[$pid]['children'][] = $qid;
                }
            }

            // build finalOrder, emitting each media group once.
            $groupEmitted = [];
            foreach ($question_list as $idx => $qid) {
                $pid = $parentMap[$qid] ?? 0;
                if ($pid === 0) {
                    $finalOrder[] = ['type' => 'single', 'qid' => $qid];
                } else {
                    if (empty($groupEmitted[$pid])) {
                        $groupEmitted[$pid] = true;
                        $finalOrder[] = [
                            'type'     => 'group',
                            'parent'   => $pid,
                            'children' => $mediaChildren[$pid]['children'] ?? [$qid],
                        ];
                    }
                    // If already emitted, skip the child here (it will be in the group).
                }
            }
        }

        $orderedOutputHtml = '';
        $renderSingle = function (int $questionId) use (
            &$objExercise,
            $exeId,
            $loadChoiceFromSession,
            &$exerciseResult,
            &$delineationResults,
            &$exerciseResultCoordinates,
            &$save_user_result,
            &$fromDatabase,
            &$show_results,
            &$total_score,
            &$total_weight,
            &$question_list_answers,
            &$showQuestionScore,
            &$counter,
            &$attemptResult,
            &$category_list,
            $showTotalScoreAndUserChoicesInLastAttempt
        ) {
            // Start buffering rendering for this question
            ob_start();

            // Load choices from session if needed
            $choice = null;
            $delineationChoice = null;
            if ($loadChoiceFromSession) {
                $choice = $exerciseResult[$questionId] ?? null;
                $delineationChoice = $delineationResults[$questionId] ?? null;
            }

            // Compute result for the given question
            $result = $objExercise->manage_answer(
                $exeId,
                $questionId,
                $choice,
                'exercise_result',
                $exerciseResultCoordinates,
                $save_user_result,
                $fromDatabase,
                $show_results,
                $objExercise->selectPropagateNeg(),
                $delineationChoice,
                $showTotalScoreAndUserChoicesInLastAttempt
            );

            if (empty($result)) {
                ob_end_clean();
                return [null, null]; // nothing to add
            }

            $total_score  += $result['score'];
            $total_weight += $result['weight'];

            $question_list_answers[] = [
                'question'            => $result['open_question'],
                'answer'              => $result['open_answer'],
                'answer_type'         => $result['answer_type'],
                'generated_oral_file' => $result['generated_oral_file'],
            ];

            $my_total_score  = $result['score'];
            $my_total_weight = $result['weight'];
            $scorePassed     = self::scorePassed($my_total_score, $my_total_weight);

            // Category aggregation
            $objQuestionTmp = Question::read($questionId, $objExercise->course);
            $category_was_added_for_this_test = false;
            if (isset($objQuestionTmp->category) && !empty($objQuestionTmp->category)) {
                $cid = $objQuestionTmp->category;
                $category_list[$cid]['score']           = ($category_list[$cid]['score'] ?? 0) + $my_total_score;
                $category_list[$cid]['total']           = ($category_list[$cid]['total'] ?? 0) + $my_total_weight;
                $category_list[$cid]['total_questions'] = ($category_list[$cid]['total_questions'] ?? 0) + 1;
                if ($scorePassed) {
                    if (!empty($my_total_score)) {
                        $category_list[$cid]['passed'] = ($category_list[$cid]['passed'] ?? 0) + 1;
                    }
                } else {
                    if ($result['user_answered']) {
                        $category_list[$cid]['wrong'] = ($category_list[$cid]['wrong'] ?? 0) + 1;
                    } else {
                        $category_list[$cid]['no_answer'] = ($category_list[$cid]['no_answer'] ?? 0) + 1;
                    }
                }
                $category_was_added_for_this_test = true;
            }
            if (!empty($objQuestionTmp->category_list)) {
                foreach ($objQuestionTmp->category_list as $cid) {
                    $category_list[$cid]['score'] = ($category_list[$cid]['score'] ?? 0) + $my_total_score;
                    $category_list[$cid]['total'] = ($category_list[$cid]['total'] ?? 0) + $my_total_weight;
                    $category_was_added_for_this_test = true;
                }
            }
            if (!$category_was_added_for_this_test) {
                $category_list['none']['score'] = ($category_list['none']['score'] ?? 0) + $my_total_score;
                $category_list['none']['total'] = ($category_list['none']['total'] ?? 0) + $my_total_weight;
            }

            if (0 == $objExercise->selectPropagateNeg() && $my_total_score < 0) {
                $my_total_score = 0;
            }

            $comnt = null;
            if ($show_results) {
                $comnt = Event::get_comments($exeId, $questionId);
                $teacherAudio = self::getOralFeedbackAudio($exeId, $questionId);

                if (!empty($comnt) || $teacherAudio) {
                    echo '<b>'.get_lang('Feedback').'</b>';
                }
                if (!empty($comnt)) {
                    echo self::getFeedbackText($comnt);
                }
                if ($teacherAudio) {
                    echo '<div>'.$teacherAudio.'</div>';
                }
            }

            $calculatedScore = [
                'result'        => self::show_score($my_total_score, $my_total_weight, false),
                'pass'          => $scorePassed,
                'score'         => $my_total_score,
                'weight'        => $my_total_weight,
                'comments'      => $comnt,
                'user_answered' => $result['user_answered'],
            ];

            $scoreCol = $show_results ? $calculatedScore : [];

            $contents = ob_get_clean();
            $questionContent = '';
            if ($show_results) {
                $questionContent = '<div class="question-answer-result">';
                if (false === $showQuestionScore) {
                    $scoreCol = [];
                }

                // Numbered header (media parents are not rendered here)
                $questionContent .= $objQuestionTmp->return_header(
                    $objExercise,
                    $counter,
                    $scoreCol
                );
            }
            // Count only real questions
            $counter++;
            $questionContent .= $contents;
            if ($show_results) {
                $questionContent .= '</div>';
            }

            $calculatedScore['question_content'] = $questionContent;
            $attemptResult[] = $calculatedScore;

            return [$questionContent, $result];
        };

        // Render entries
        if (!empty($finalOrder)) {
            foreach ($finalOrder as $entry) {
                if ($entry['type'] === 'single') {
                    [$html, $resultLast] = $renderSingle((int)$entry['qid']);
                    if ($html) {
                        $panelsByParent[0][] = Display::panel($html);
                        if ($show_results) {
                            $orderedOutputHtml .= Display::panel($html);
                        }
                        if ($resultLast) {
                            $result = $resultLast; // keep last result for later checks (like chart)
                        }
                    }
                } else {
                    $pid = (int)$entry['parent'];
                    $children = (array)$entry['children'];

                    if ($show_results) {
                        // Open media wrapper
                        $orderedOutputHtml .= '<div class="media-group">';

                        // Render media stem (no numbering)
                        $orderedOutputHtml .= '<div class="media-content">';
                        ob_start();
                        $objExercise->manage_answer(
                            $exeId,
                            $pid,
                            null,
                            'exercise_show',
                            [],
                            false,
                            true,
                            $show_results,
                            $objExercise->selectPropagateNeg()
                        );
                        $orderedOutputHtml .= ob_get_clean();
                        $orderedOutputHtml .= '</div>';

                        $mediaQ = Question::read($pid, $objExercise->course);
                        if (!empty($mediaQ->description)) {
                            $orderedOutputHtml .= '<div class="media-description">'.$mediaQ->description.'</div>';
                        }

                        $orderedOutputHtml .= '<div class="media-children">';
                    }

                    // Render all children contiguously
                    foreach ($children as $cid) {
                        [$html, $resultLast] = $renderSingle((int)$cid);
                        if ($html) {
                            $panelsByParent[$pid][] = Display::panel($html);
                            if ($show_results) {
                                $orderedOutputHtml .= Display::panel($html);
                            }
                            if ($resultLast) {
                                $result = $resultLast;
                            }
                        }
                    }

                    if ($show_results) {
                        // Close media wrapper
                        $orderedOutputHtml .= '</div></div>';
                    }
                }
            }
        }

        // Print output
        if ($show_results) {
            echo $orderedOutputHtml;
        } else {
            // Fallback (no wrappers when results are not shown)
            foreach ($panelsByParent as $pid => $panels) {
                foreach ($panels as $panelHtml) {
                    echo $panelHtml;
                }
            }
        }

        // Display text when test is finished #4074 and for LP #4227
        $endOfMessage = $objExercise->getFinishText($total_score, $total_weight);
        if (!empty($endOfMessage)) {
            echo Display::div(
                $endOfMessage,
                ['id' => 'quiz_end_message']
            );
        }

        $totalScoreText = null;
        $certificateBlock = '';
        if (($show_results || $show_only_score) && $showTotalScore) {
            if (MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY == ($result['answer_type'] ?? null)) {
                echo '<h1 style="text-align : center; margin : 20px 0;">'.get_lang('Your results').'</h1><br />';
            }
            $totalScoreText .= '<div class="question_row_score">';
            if (!empty($result) && MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY == ($result['answer_type'] ?? null)) {
                $totalScoreText .= self::getQuestionDiagnosisRibbon(
                    $objExercise,
                    $total_score,
                    $total_weight,
                    true
                );
            } else {
                if (class_exists(QuestionOptionsEvaluationPlugin::class)) {
                    $pluginEvaluation = QuestionOptionsEvaluationPlugin::create();
                    if ($pluginEvaluation->isEnabled()) {
                        $formula = $pluginEvaluation->getFormulaForExercise($objExercise->getId());

                        if (!empty($formula)) {
                            $total_score = $pluginEvaluation->getResultWithFormula($exeId, $formula);
                            $total_weight = $pluginEvaluation->getMaxScore();
                        }
                    }
                }

                $totalScoreText .= self::getTotalScoreRibbon(
                    $objExercise,
                    $total_score,
                    $total_weight,
                    true,
                    $countPendingQuestions
                );
            }
            $totalScoreText .= '</div>';

            if (!empty($studentInfo)) {
                $certificateBlock = self::generateAndShowCertificateBlock(
                    $total_score,
                    $total_weight,
                    $objExercise,
                    $studentInfo['id'],
                    $courseId,
                    $sessionId
                );
            }
        }

        if (MULTIPLE_ANSWER_TRUE_FALSE_DEGREE_CERTAINTY == ($result['answer_type'] ?? null)) {
            $chartMultiAnswer = MultipleAnswerTrueFalseDegreeCertainty::displayStudentsChartResults(
                $exeId,
                $objExercise
            );
            echo $chartMultiAnswer;
        }

        if (!empty($category_list) &&
            ($show_results || $show_only_score || RESULT_DISABLE_RADAR == $objExercise->results_disabled)
        ) {
            // Adding total
            $category_list['total'] = [
                'score' => $total_score,
                'total' => $total_weight,
            ];
            echo TestCategory::get_stats_table_by_attempt($objExercise, $category_list);
        }

        if ($show_all_but_expected_answer) {
            $exerciseContent .= Display::return_message(get_lang('Note: This test has been setup to hide the expected answers.'));
        }

        // Remove audio auto play from questions on results page - refs BT#7939
        $exerciseContent = preg_replace(
            ['/autoplay[\=\".+\"]+/', '/autostart[\=\".+\"]+/'],
            '',
            $exerciseContent
        );

        echo $certificateBlock;

        // Ofaj change BT#11784
        if (('true' === api_get_setting('exercise.quiz_show_description_on_results_page')) &&
            !empty($objExercise->description)
        ) {
            echo Display::div($objExercise->description, ['class' => 'exercise_description']);
        }

        echo $exerciseContent;
        if (!$show_only_score) {
            echo $totalScoreText;
        }

        if ($save_user_result) {
            // Tracking of results
            if ($exercise_stat_info) {
                $learnpath_id = $exercise_stat_info['orig_lp_id'];
                $learnpath_item_id = $exercise_stat_info['orig_lp_item_id'];
                $learnpath_item_view_id = $exercise_stat_info['orig_lp_item_view_id'];

                if (api_is_allowed_to_session_edit()) {
                    Event::updateEventExercise(
                        $exercise_stat_info['exe_id'],
                        $objExercise->getId(),
                        $total_score,
                        $total_weight,
                        $sessionId,
                        $learnpath_id,
                        $learnpath_item_id,
                        $learnpath_item_view_id,
                        $exercise_stat_info['exe_duration'],
                        $question_list
                    );

                    $allowStats = ('true' === api_get_setting('gradebook.allow_gradebook_stats'));
                    if ($allowStats) {
                        $objExercise->generateStats(
                            $objExercise->getId(),
                            api_get_course_info(),
                            $sessionId
                        );
                    }
                }
            }

            // Send notification at the end
            if (!api_is_allowed_to_edit(null, true) &&
                !api_is_excluded_user_type()
            ) {
                $objExercise->send_mail_notification_for_exam(
                    'end',
                    $question_list_answers,
                    $origin,
                    $exeId,
                    $total_score,
                    $total_weight
                );
            }
        }

        if (in_array(
            $objExercise->selectResultsDisabled(),
            [RESULT_DISABLE_RANKING, RESULT_DISABLE_SHOW_SCORE_AND_EXPECTED_ANSWERS_AND_RANKING]
        )) {
            echo Display::page_header(get_lang('Ranking'), null, 'h4');
            echo self::displayResultsInRanking(
                $objExercise,
                api_get_user_id(),
                $courseId,
                $sessionId
            );
        }

        if (!empty($remainingMessage)) {
            echo Display::return_message($remainingMessage, 'normal', false);
        }

        $failedAnswersCount = 0;
        $wrongQuestionHtml = '';
        $all = '';
        foreach ($attemptResult as $item) {
            if (false === $item['pass']) {
                $failedAnswersCount++;
                $wrongQuestionHtml .= $item['question_content'].'<br />';
            }
            $all .= $item['question_content'].'<br />';
        }

        $passed = self::isPassPercentageAttemptPassed(
            $objExercise,
            $total_score,
            $total_weight
        );

        $percentage = 0;
        if (!empty($total_weight)) {
            $percentage = ($total_score / $total_weight) * 100;
        }

        return [
            'category_list' => $category_list,
            'attempts_result_list' => $attemptResult, // array of results
            'exercise_passed' => $passed, // boolean
            'total_answers_count' => count($attemptResult), // int
            'failed_answers_count' => $failedAnswersCount, // int
            'failed_answers_html' => $wrongQuestionHtml,
            'all_answers_html' => $all,
            'total_score' => $total_score,
            'total_weight' => $total_weight,
            'total_percentage' => $percentage,
            'count_pending_questions' => $countPendingQuestions,
        ];
    }

    /**
     * Display the ranking of results in a exercise.
     *
     * @param Exercise $exercise
     * @param int      $currentUserId
     * @param int      $courseId
     * @param int      $sessionId
     *
     * @return string
     */
    public static function displayResultsInRanking($exercise, $currentUserId, $courseId, $sessionId = 0)
    {
        $exerciseId = $exercise->iId;
        $data = self::exerciseResultsInRanking($exerciseId, $courseId, $sessionId);

        $table = new HTML_Table(['class' => 'table table-hover table-striped table-bordered']);
        $table->setHeaderContents(0, 0, get_lang('Position'), ['class' => 'text-end']);
        $table->setHeaderContents(0, 1, get_lang('Username'));
        $table->setHeaderContents(0, 2, get_lang('Score'), ['class' => 'text-end']);
        $table->setHeaderContents(0, 3, get_lang('Date'), ['class' => 'text-center']);

        foreach ($data as $r => $item) {
            if (!isset($item[1])) {
                continue;
            }
            $selected = $item[1]->getId() == $currentUserId;

            foreach ($item as $c => $value) {
                $table->setCellContents($r + 1, $c, $value);

                $attrClass = '';

                if (in_array($c, [0, 2])) {
                    $attrClass = 'text-end';
                } elseif (3 == $c) {
                    $attrClass = 'text-center';
                }

                if ($selected) {
                    $attrClass .= ' warning';
                }

                $table->setCellAttributes($r + 1, $c, ['class' => $attrClass]);
            }
        }

        return $table->toHtml();
    }

    /**
     * Get the ranking for results in a exercise.
     * Function used internally by ExerciseLib::displayResultsInRanking.
     *
     * @param int $exerciseId
     * @param int $courseId
     * @param int $sessionId
     *
     * @return array
     */
    public static function exerciseResultsInRanking($exerciseId, $courseId, $sessionId = 0)
    {
        $em = Database::getManager();

        $dql = 'SELECT DISTINCT u.id FROM Chamilo\CoreBundle\Entity\TrackEExercise te JOIN te.user u WHERE te.quiz = :id AND te.course = :cId';
        $dql .= api_get_session_condition($sessionId, true, false, 'te.session');

        $result = $em
            ->createQuery($dql)
            ->setParameters(['id' => $exerciseId, 'cId' => $courseId])
            ->getScalarResult();

        $data = [];

        foreach ($result as $item) {
            $attempt = self::get_best_attempt_by_user($item['id'], $exerciseId, $courseId, $sessionId);
            if (!empty($attempt) && isset($attempt['score']) && isset($attempt['exe_date'])) {
                $data[] = $attempt;
            }
        }

        if (empty($data)) {
            return [];
        }

        usort(
            $data,
            function ($a, $b) {
                if ($a['score'] != $b['score']) {
                    return $a['score'] > $b['score'] ? -1 : 1;
                }

                if ($a['exe_date'] != $b['exe_date']) {
                    return $a['exe_date'] < $b['exe_date'] ? -1 : 1;
                }

                return 0;
            }
        );

        // flags to display the same position in case of tie
        $lastScore = $data[0]['score'];
        $position = 1;
        $data = array_map(
            function ($item) use (&$lastScore, &$position) {
                if ($item['score'] < $lastScore) {
                    $position++;
                }

                $lastScore = $item['score'];

                return [
                    $position,
                    api_get_user_entity($item['exe_user_id']),
                    self::show_score($item['score'], $item['max_score'], true, true, true),
                    api_convert_and_format_date($item['exe_date'], DATE_TIME_FORMAT_SHORT),
                ];
            },
            $data
        );

        return $data;
    }

    /**
     * Get a special ribbon on top of "degree of certainty" questions (
     * variation from getTotalScoreRibbon() for other question types).
     *
     * @param Exercise $objExercise
     * @param float    $score
     * @param float    $weight
     * @param bool     $checkPassPercentage
     *
     * @return string
     */
    public static function getQuestionDiagnosisRibbon($objExercise, $score, $weight, $checkPassPercentage = false)
    {
        $displayChartDegree = true;
        $ribbon = $displayChartDegree ? '<div class="ribbon">' : '';

        if ($checkPassPercentage) {
            $passPercentage = $objExercise->selectPassPercentage();
            $isSuccess = self::isSuccessExerciseResult($score, $weight, $passPercentage);
            // Color the final test score if pass_percentage activated
            $ribbonTotalSuccessOrError = '';
            if (self::isPassPercentageEnabled($passPercentage)) {
                if ($isSuccess) {
                    $ribbonTotalSuccessOrError = ' ribbon-total-success';
                } else {
                    $ribbonTotalSuccessOrError = ' ribbon-total-error';
                }
            }
            $ribbon .= $displayChartDegree ? '<div class="rib rib-total '.$ribbonTotalSuccessOrError.'">' : '';
        } else {
            $ribbon .= $displayChartDegree ? '<div class="rib rib-total">' : '';
        }

        if ($displayChartDegree) {
            $ribbon .= '<h3>'.get_lang('Score for the test').':&nbsp;';
            $ribbon .= self::show_score($score, $weight, false, true);
            $ribbon .= '</h3>';
            $ribbon .= '</div>';
        }

        if ($checkPassPercentage) {
            $ribbon .= self::showSuccessMessage(
                $score,
                $weight,
                $objExercise->selectPassPercentage()
            );
        }

        $ribbon .= $displayChartDegree ? '</div>' : '';

        return $ribbon;
    }

    public static function isPassPercentageAttemptPassed($objExercise, $score, $weight)
    {
        $passPercentage = $objExercise->selectPassPercentage();

        return self::isSuccessExerciseResult($score, $weight, $passPercentage);
    }

    /**
     * @param float $score
     * @param float $weight
     * @param bool  $checkPassPercentage
     * @param int   $countPendingQuestions
     *
     * @return string
     */
    public static function getTotalScoreRibbon(
        Exercise $objExercise,
        $score,
        $weight,
        $checkPassPercentage = false,
        $countPendingQuestions = 0
    ) {
        if (api_is_flag_enabled($objExercise->getPageConfigurationAttribute('hide_total_score'))) {
            return '';
        }

        $passPercentage = $objExercise->selectPassPercentage();
        $ribbon = '<div class="title-score">';
        if ($checkPassPercentage) {
            $isSuccess = self::isSuccessExerciseResult(
                $score,
                $weight,
                $passPercentage
            );
            // Color the final test score if pass_percentage activated
            $class = '';
            if (self::isPassPercentageEnabled($passPercentage)) {
                if ($isSuccess) {
                    $class = ' ribbon-total-success';
                } else {
                    $class = ' ribbon-total-error';
                }
            }
            $ribbon .= '<div class="total '.$class.'">';
        } else {
            $ribbon .= '<div class="total">';
        }
        $ribbon .= '<h3>'.get_lang('Score for the test').':&nbsp;';
        $ribbon .= self::show_score($score, $weight, false, true);
        $ribbon .= '</h3>';
        $ribbon .= '</div>';
        if ($checkPassPercentage) {
            $ribbon .= self::showSuccessMessage(
                $score,
                $weight,
                $passPercentage
            );
        }
        $ribbon .= '</div>';

        if (!empty($countPendingQuestions)) {
            $ribbon .= '<br />';
            $ribbon .= Display::return_message(
                sprintf(
                    get_lang('Temporary score: %s open question(s) not corrected yet.'),
                    $countPendingQuestions
                ),
                'warning'
            );
        }

        return $ribbon;
    }

    /**
     * @param int $countLetter
     *
     * @return mixed
     */
    public static function detectInputAppropriateClass($countLetter)
    {
        $limits = [
            0 => 'input-mini',
            10 => 'input-mini',
            15 => 'input-medium',
            20 => 'input-xlarge',
            40 => 'input-xlarge',
            60 => 'input-xxlarge',
            100 => 'input-xxlarge',
            200 => 'input-xxlarge',
        ];

        foreach ($limits as $size => $item) {
            if ($countLetter <= $size) {
                return $item;
            }
        }

        return $limits[0];
    }

    /**
     * @param int    $senderId
     * @param array  $course_info
     * @param string $test
     * @param string $url
     *
     * @return string
     */
    public static function getEmailNotification($senderId, $course_info, $test, $url)
    {
        $teacher_info = api_get_user_info($senderId);
        $fromName = api_get_person_name(
            $teacher_info['firstname'],
            $teacher_info['lastname'],
            null,
            PERSON_NAME_EMAIL_ADDRESS
        );

        $params = [
            'course_title' => Security::remove_XSS($course_info['name']),
            'test_title' => Security::remove_XSS($test),
            'url' => $url,
            'teacher_name' => $fromName,
        ];

        return Container::getTwig()->render(
            '@ChamiloCore/Mailer/Exercise/result_alert_body.html.twig',
            $params
        );
    }

    /**
     * @return string
     */
    public static function getNotCorrectedYetText()
    {
        return Display::return_message(get_lang('This answer has not yet been corrected. Meanwhile, your score for this question is set to 0, affecting the total score.'), 'warning');
    }

    /**
     * @param string $message
     *
     * @return string
     */
    public static function getFeedbackText($message)
    {
        return Display::return_message($message, 'warning', false);
    }

    /**
     * Get the recorder audio component for save a teacher audio feedback.
     *
     * @param int $attemptId
     * @param int $questionId
     *
     * @return string
     */
    public static function getOralFeedbackForm($attemptId, $questionId)
    {
        $view = new Template('', false, false, false, false, false, false);

        $view->assign('type', OralExpression::RECORDING_TYPE_FEEDBACK);
        $view->assign('question_id', $questionId);
        $view->assign('t_exercise_id', $attemptId);

        $template = $view->get_template('exercise/oral_expression.html.twig');

        return $view->fetch($template);
    }

    /**
     * Get oral file audio for a given exercise attempt and question.
     *
     * If $returnUrls is true, returns an array of URLs.
     * Otherwise returns the HTML string with <audio> players.
     *
     * @param int  $trackExerciseId
     * @param int  $questionId
     * @param bool $returnUrls
     *
     * @return array|string
     */
    public static function getOralFileAudio(
        int $trackExerciseId,
        int $questionId,
        bool $returnUrls = false
    ) {
        /** @var TrackEExercise|null $trackExercise */
        $trackExercise = Container::getTrackEExerciseRepository()->find($trackExerciseId);

        if (null === $trackExercise) {
            return $returnUrls ? [] : '';
        }

        $questionAttempt = $trackExercise->getAttemptByQuestionId($questionId);

        if (null === $questionAttempt) {
            return $returnUrls ? [] : '';
        }

        $attemptId = method_exists($questionAttempt, 'getId')
            ? (int) $questionAttempt->getId()
            : 0;

        // Collect feedback ResourceNode IDs to avoid duplicate players
        $feedbackNodeIds = [];
        if (method_exists($questionAttempt, 'getAttemptFeedbacks')) {
            foreach ($questionAttempt->getAttemptFeedbacks() as $feedback) {
                if (null === $feedback) {
                    continue;
                }

                $feedbackNode = method_exists($feedback, 'getResourceNode')
                    ? $feedback->getResourceNode()
                    : null;

                if (null === $feedbackNode) {
                    continue;
                }

                if (method_exists($feedbackNode, 'getId')) {
                    $feedbackNodeIds[] = (int) $feedbackNode->getId();
                }
            }

            $feedbackNodeIds = array_unique($feedbackNodeIds);
        }

        $filesCollection = $questionAttempt->getAttemptFiles();
        $filesCount = is_countable($filesCollection) ? count($filesCollection) : 0;

        if (0 === $filesCount) {
            return $returnUrls ? [] : '';
        }

        $urls = [];

        foreach ($filesCollection as $attemptFile) {
            if (!$attemptFile) {
                continue;
            }

            $attemptFileId = method_exists($attemptFile, 'getId')
                ? (string) $attemptFile->getId()
                : 'n/a';

            $resourceNode = method_exists($attemptFile, 'getResourceNode')
                ? $attemptFile->getResourceNode()
                : null;

            if (null === $resourceNode) {
                continue;
            }

            $nodeId = method_exists($resourceNode, 'getId')
                ? (int) $resourceNode->getId()
                : 0;

            // Skip files whose ResourceNode is used by feedback (avoid duplicate players)
            if (!empty($feedbackNodeIds) && in_array($nodeId, $feedbackNodeIds, true)) {
                continue;
            }

            $url = self::getPublicUrlForResourceNode($resourceNode);
            if (empty($url)) {
                continue;
            }

            $urls[] = $url;
        }

        if (empty($urls)) {
            return $returnUrls ? [] : '';
        }

        if ($returnUrls) {
            return $urls;
        }

        // Build HTML <audio> tags using the resolved URLs (student attempts only)
        $html = '';

        foreach ($urls as $url) {
            $html .= Display::tag(
                'audio',
                '',
                [
                    'src' => $url,
                    'controls' => '',
                ]
            );
        }

        return $html;
    }

    /**
     * Returns the HTML audio player for the latest oral feedback
     * of a given question attempt.
     *
     * @param int  $attemptId   TrackEExercise id (exercise attempt)
     * @param int  $questionId  Question id inside the attempt
     * @param bool $wrap        Kept for backward compatibility (currently unused)
     *
     * @return string           HTML <audio> tag or empty string if none
     */
    public static function getOralFeedbackAudio(
        int $attemptId,
        int $questionId,
        bool $wrap = true
    ): string {
        /** @var TrackEExercise|null $exercise */
        $exercise = Container::getTrackEExerciseRepository()->find($attemptId);

        if (null === $exercise) {
            return '';
        }

        $attempt = $exercise->getAttemptByQuestionId($questionId);
        if (null === $attempt) {
            return '';
        }

        $html = '';

        // We keep only the latest feedback to avoid duplicated players.
        foreach ($attempt->getAttemptFeedbacks() as $feedback) {
            $node = $feedback->getResourceNode();

            if (null === $node) {
                // Old data might still be asset-based; migration can handle that later.
                continue;
            }

            $url = self::getPublicUrlForResourceNode($node);

            if ('' === $url) {
                // URL could not be generated (missing file or routing issue).
                continue;
            }

            // Override previous HTML so that only the last feedback is rendered.
            $html = Display::tag(
                'audio',
                '',
                [
                    'src' => $url,
                    'controls' => '',
                ]
            );
        }

        return $html;
    }

    /**
     * Get uploaded answer files (resource-based) for a given attempt/question.
     *
     * If $returnUrls is true, returns an array of URLs.
     * Otherwise returns a simple HTML list of links.
     *
     * @param int  $trackExerciseId
     * @param int  $questionId
     * @param bool $returnUrls
     *
     * @return array|string
     */
    public static function getUploadAnswerFiles(int $trackExerciseId, int $questionId, bool $returnUrls = false)
    {
        /** @var TrackEExercise|null $trackExercise */
        $trackExercise = Container::getTrackEExerciseRepository()->find($trackExerciseId);

        if (null === $trackExercise) {
            return $returnUrls ? [] : '';
        }

        $attempt = $trackExercise->getAttemptByQuestionId($questionId);

        if (null === $attempt) {
            return $returnUrls ? [] : '';
        }

        $urls = [];

        // Loop over AttemptFile and use their ResourceNode to get public URLs
        foreach ($attempt->getAttemptFiles() as $attemptFile) {
            $resourceNode = $attemptFile->getResourceNode();
            $url = self::getPublicUrlForResourceNode($resourceNode);

            if (!empty($url)) {
                $urls[] = $url;
            }
        }

        if ($returnUrls) {
            return $urls;
        }

        // Legacy simple HTML (used by some views)
        $html = '';

        foreach ($urls as $url) {
            $path = parse_url($url, PHP_URL_PATH);
            $name = $path ? basename($path) : $url;

            $html .= Display::url($name, $url, ['target' => '_blank']).'<br />';
        }

        return $html;
    }

    public static function getNotificationSettings(): array
    {
        return [
            2 => get_lang('Paranoid: E-mail teacher when a student starts an exercise'),
            1 => get_lang('Aware: E-mail teacher when a student ends an exercise'), // default
            3 => get_lang('Relaxed open: E-mail teacher when a student ends an exercise, only if an open question is answered'),
            4 => get_lang('Relaxed audio: E-mail teacher when a student ends an exercise, only if an oral question is answered'),
        ];
    }

    /**
     * Get the additional actions added in exercise_additional_teacher_modify_actions configuration.
     *
     * @param int $exerciseId
     * @param int $iconSize
     *
     * @return string
     */
    public static function getAdditionalTeacherActions($exerciseId, $iconSize = ICON_SIZE_SMALL)
    {
        $additionalActions = self::normalizeAdditionalTeacherActions(
            api_get_setting('exercise.exercise_additional_teacher_modify_actions', true)
        );
        $actions = [];

        foreach ($additionalActions as $additionalAction) {
            if (!is_callable($additionalAction)) {
                continue;
            }

            $action = call_user_func(
                $additionalAction,
                $exerciseId,
                $iconSize
            );

            if (!empty($action)) {
                $actions[] = $action;
            }
        }

        return implode(PHP_EOL, $actions);
    }

    private static function normalizeAdditionalTeacherActions($additionalActions): array
    {
        if (empty($additionalActions)) {
            return [];
        }

        if (is_array($additionalActions)) {
            return array_values($additionalActions);
        }

        if (!is_string($additionalActions)) {
            return [];
        }

        $decoded = json_decode($additionalActions, true);
        if (JSON_ERROR_NONE === json_last_error() && is_array($decoded)) {
            return array_values($decoded);
        }

        $unserialized = @unserialize($additionalActions, ['allowed_classes' => false]);
        if (is_array($unserialized)) {
            return array_values($unserialized);
        }

        return array_values(
            array_filter(
                array_map(
                    'trim',
                    preg_split('/\s*,\s*/', $additionalActions) ?: []
                )
            )
        );
    }

    /**
     * @param int $userId
     * @param int $courseId
     * @param int $sessionId
     *
     * @return int
     */
    public static function countAnsweredQuestionsByUserAfterTime(DateTime $time, $userId, $courseId, $sessionId)
    {
        $em = Database::getManager();

        $time = api_get_utc_datetime($time->format('Y-m-d H:i:s'), false, true);

        // Course and session belong to the attempt of the exercise the answer was given in.
        $dql = '
            SELECT COUNT(ea.id) FROM Chamilo\CoreBundle\Entity\TrackEAttempt ea
            INNER JOIN ea.trackExercise te
            WHERE IDENTITY(ea.user) = :user AND IDENTITY(te.course) = :course AND ea.tms > :time';
        $parameters = ['user' => (int) $userId, 'course' => (int) $courseId, 'time' => $time];
        if (empty($sessionId)) {
            $dql .= ' AND te.session IS NULL';
        } else {
            $dql .= ' AND IDENTITY(te.session) = :session';
            $parameters['session'] = (int) $sessionId;
        }

        return (int) $em
            ->createQuery($dql)
            ->setParameters($parameters)
            ->getSingleScalarResult();
    }

    /**
     * @param int $userId
     * @param int $numberOfQuestions
     * @param int $courseId
     * @param int $sessionId
     *
     * @throws \Doctrine\ORM\Query\QueryException
     *
     * @return bool
     */
    public static function isQuestionsLimitPerDayReached($userId, $numberOfQuestions, $courseId, $sessionId)
    {
        $questionsLimitPerDay = (int) api_get_course_setting('quiz_question_limit_per_day');

        if ($questionsLimitPerDay <= 0) {
            return false;
        }

        $midnightTime = ChamiloHelper::getServerMidnightTime();

        $answeredQuestionsCount = self::countAnsweredQuestionsByUserAfterTime(
            $midnightTime,
            $userId,
            $courseId,
            $sessionId
        );

        return ($answeredQuestionsCount + $numberOfQuestions) > $questionsLimitPerDay;
    }

    /**
     * Check if an exercise complies with the requirements to be embedded in the mobile app or a video.
     * By making sure it is set on one question per page and it only contains unique-answer or multiple-answer questions
     * or unique-answer image. And that the exam does not have immediate feedback.
     *
     * @return bool
     */
    public static function isQuizEmbeddable(CQuiz $exercise)
    {
        $em = Database::getManager();

        if (ONE_PER_PAGE != $exercise->getType() ||
            in_array($exercise->getFeedbackType(), [EXERCISE_FEEDBACK_TYPE_DIRECT, EXERCISE_FEEDBACK_TYPE_POPUP])
        ) {
            return false;
        }

        $countAll = $em
            ->createQuery('SELECT COUNT(qq)
                FROM Chamilo\CourseBundle\Entity\CQuizQuestion qq
                INNER JOIN Chamilo\CourseBundle\Entity\CQuizRelQuestion qrq
                   ON qq.iid = qrq.question
                WHERE qrq.quiz = :id'
            )
            ->setParameter('id', $exercise->getIid())
            ->getSingleScalarResult();

        $countOfAllowed = $em
            ->createQuery('SELECT COUNT(qq)
                FROM Chamilo\CourseBundle\Entity\CQuizQuestion qq
                INNER JOIN Chamilo\CourseBundle\Entity\CQuizRelQuestion qrq
                   ON qq.iid = qrq.question
                WHERE qrq.quiz = :id AND qq.type IN (:types)'
            )
            ->setParameters(
                [
                    'id' => $exercise->getIid(),
                    'types' => [UNIQUE_ANSWER, MULTIPLE_ANSWER, UNIQUE_ANSWER_IMAGE],
                ]
            )
            ->getSingleScalarResult();

        return $countAll === $countOfAllowed;
    }

    /**
     * Generate a certificate linked to current quiz and.
     * Return the HTML block with links to download and view the certificate.
     *
     * @param float $totalScore
     * @param float $totalWeight
     * @param int   $studentId
     * @param int   $courseId
     * @param int   $sessionId
     *
     * @return string
     */
    public static function generateAndShowCertificateBlock(
        $totalScore,
        $totalWeight,
        Exercise $objExercise,
        $studentId,
        $courseId,
        $sessionId = 0
    ) {
        if (('true' !== api_get_setting('exercise.quiz_generate_certificate_ending')) ||
            !self::isSuccessExerciseResult($totalScore, $totalWeight, $objExercise->selectPassPercentage())
        ) {
            return '';
        }

        $repo = Container::getGradeBookCategoryRepository();
        /** @var GradebookCategory $category */
        $category = $repo->findOneBy(
            ['course' => $courseId, 'session' => $sessionId]
        );

        if (null === $category) {
            return '';
        }

        /*$category = Category::load(null, null, $courseCode, null, null, $sessionId, 'ORDER By id');
        if (empty($category)) {
            return '';
        }*/
        $categoryId = $category->getId();
        /*$link = LinkFactory::load(
            null,
            null,
            $objExercise->getId(),
            null,
            $courseCode,
            $categoryId
        );*/

        if (empty($category->getLinks()->count())) {
            return '';
        }

        $resourceDeletedMessage = Category::show_message_resource_delete($courseId);
        if (!empty($resourceDeletedMessage) || api_is_allowed_to_edit() || api_is_excluded_user_type()) {
            return '';
        }

        $certificate = Category::generateUserCertificate($category, $studentId);
        if (!is_array($certificate)) {
            return '';
        }

        return Category::getDownloadCertificateBlock($certificate);
    }

    /**
     * @param int $exerciseId
     */
    public static function getExerciseTitleById($exerciseId)
    {
        $em = Database::getManager();

        return $em
            ->createQuery('SELECT cq.title
                FROM Chamilo\CourseBundle\Entity\CQuiz cq
                WHERE cq.iid = :iid'
            )
            ->setParameter('iid', $exerciseId)
            ->getSingleScalarResult();
    }

    /**
     * @param int $exeId      ID from track_e_exercises
     * @param int $userId     User ID
     * @param int $exerciseId Exercise ID
     * @param int $courseId   Optional. Coure ID.
     *
     * @return TrackEExercise|null
     */
    public static function recalculateResult($exeId, $userId, $exerciseId, $courseId = 0)
    {
        if (empty($userId) || empty($exerciseId)) {
            return null;
        }

        $em = Database::getManager();
        /** @var TrackEExercise $trackedExercise */
        $trackedExercise = $em->getRepository(TrackEExercise::class)->find($exeId);

        if (empty($trackedExercise)) {
            return null;
        }

        if ($trackedExercise->getUser()->getId() != $userId ||
            $trackedExercise->getQuiz()?->getIid() != $exerciseId
        ) {
            return null;
        }

        $questionList = $trackedExercise->getDataTracking();

        if (empty($questionList)) {
            return null;
        }

        $questionList = explode(',', $questionList);

        $exercise = new Exercise($courseId);
        $courseInfo = $courseId ? api_get_course_info_by_id($courseId) : [];

        if (false === $exercise->read($exerciseId)) {
            return null;
        }

        $totalScore = 0;
        $totalWeight = 0;

        $formula = 0;
        if (class_exists(QuestionOptionsEvaluationPlugin::class)) {
            $pluginEvaluation = QuestionOptionsEvaluationPlugin::create();
            if ($pluginEvaluation->isEnabled()) {
                $formula = $pluginEvaluation->getFormulaForExercise($exerciseId);
            }
        }

        if (empty($formula)) {
            foreach ($questionList as $questionId) {
                $question = Question::read($questionId, $courseInfo);

                if (false === $question) {
                    continue;
                }

                $totalWeight += $question->selectWeighting();

                // We're inside *one* question. Go through each possible answer for this question
                $result = $exercise->manage_answer(
                    $exeId,
                    $questionId,
                    [],
                    'exercise_result',
                    [],
                    false,
                    true,
                    false,
                    $exercise->selectPropagateNeg(),
                    [],
                    [],
                    true
                );

                //  Adding the new score.
                $totalScore += $result['score'];
            }
        } else {
            $totalScore = $pluginEvaluation->getResultWithFormula($exeId, $formula);
            $totalWeight = $pluginEvaluation->getMaxScore();
        }

        $trackedExercise
            ->setScore($totalScore)
            ->setMaxScore($totalWeight);

        $em->persist($trackedExercise);
        $em->flush();
        $lpItemId = $trackedExercise->getOrigLpItemId();
        $lpId = $trackedExercise->getOrigLpId();
        $lpItemViewId = $trackedExercise->getOrigLpItemViewId();
        if ($lpId && $lpItemId && $lpItemViewId) {
            $lpItem = $em->getRepository(CLpItem::class)->find($lpItemId);
            if ($lpItem && 'quiz' === $lpItem->getItemType()) {
                $lpItemView = $em->getRepository(CLpItemView::class)->find($lpItemViewId);
                if ($lpItemView) {
                    $lpItemView->setScore($totalScore);
                    $em->persist($lpItemView);
                    $em->flush();
                }
            }
        }

        return $trackedExercise;
    }

    public static function getTotalQuestionAnswered($courseId, $exerciseId, $questionId, $onlyStudents = false): int
    {
        $courseId = (int) $courseId;
        $exerciseId = (int) $exerciseId;
        $questionId = (int) $questionId;

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(DISTINCT te.exeId) AS total')
            ->from(TrackEAttempt::class, 't')
            ->innerJoin(TrackEExercise::class, 'te', 'WITH', 't.trackExercise = te')
        ;
        if ($onlyStudents) {
            $qb
                ->innerJoin(CourseRelUser::class, 'cu', 'WITH', 'cu.course = te.course AND cu.user = te.user')
                ->andWhere('cu.relationType <> 2 AND cu.status = :studentStatus')
                ->setParameter('studentStatus', STUDENT)
            ;
        }
        $qb
            ->andWhere('te.course = :courseId')
            ->andWhere('te.quiz = :exerciseId')
            ->andWhere('t.questionId = :questionId')
            ->andWhere("te.status <> 'incomplete'")
            ->setParameter('courseId', $courseId)
            ->setParameter('exerciseId', $exerciseId)
            ->setParameter('questionId', $questionId)
        ;

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public static function getWrongQuestionResults($courseId, $exerciseId, $sessionId = 0, $limit = 10)
    {
        $courseId = (int) $courseId;
        $exerciseId = (int) $exerciseId;
        $limit = (int) $limit;

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('q.question AS question', 't.questionId AS question_id', 'COUNT(q.iid) AS count')
            ->from(TrackEAttempt::class, 't')
            ->innerJoin(CQuizQuestion::class, 'q', 'WITH', 'q.iid = t.questionId')
            ->innerJoin(TrackEExercise::class, 'te', 'WITH', 't.trackExercise = te')
            ->where('te.course = :courseId')
            ->andWhere('t.marks <> q.ponderation')
            ->andWhere('te.quiz = :exerciseId')
            ->andWhere("te.status <> 'incomplete'")
            ->groupBy('q.iid')
            ->addGroupBy('t.questionId')
            ->orderBy('COUNT(q.iid)', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('courseId', $courseId)
            ->setParameter('exerciseId', $exerciseId)
        ;
        if (!empty($sessionId)) {
            self::restrictToSession($qb, $sessionId, 'IDENTITY(te.session)', 'te.session');
        }

        return array_map(
            static function (array $row): array {
                $row['count'] = (int) $row['count'];

                return $row;
            },
            $qb->getQuery()->getArrayResult()
        );
    }

    public static function getExerciseResultsCount($type, $courseId, $exerciseId, $sessionId = 0)
    {
        $courseId = (int) $courseId;
        $exerciseId = (int) $exerciseId;

        $selectCount = 'COUNT(DISTINCT te.exeId)';
        $scoreCondition = null;
        switch ($type) {
            case 'correct_student':
                $selectCount = 'COUNT(DISTINCT te.user)';
                $scoreCondition = 'te.score = te.maxScore';
                break;
            case 'wrong_student':
                $selectCount = 'COUNT(DISTINCT te.user)';
                $scoreCondition = 'te.score <> te.maxScore';
                break;
            case 'correct':
                $scoreCondition = 'te.score = te.maxScore';
                break;
            case 'wrong':
                $scoreCondition = 'te.score <> te.maxScore';
                break;
        }

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select($selectCount.' AS count')
            ->from(TrackEExercise::class, 'te')
            ->where('te.course = :courseId')
            ->andWhere('te.quiz = :exerciseId')
            ->andWhere("te.status <> 'incomplete'")
            ->setParameter('courseId', $courseId)
            ->setParameter('exerciseId', $exerciseId)
        ;
        if (null !== $scoreCondition) {
            $qb->andWhere($scoreCondition);
        }
        if (!empty($sessionId)) {
            self::restrictToSession($qb, $sessionId, 'IDENTITY(te.session)', 'te.session');
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public static function parseContent($content, $stats, Exercise $exercise, $trackInfo, $currentUserId = 0)
    {
        $wrongAnswersCount = $stats['failed_answers_count'];
        $attemptDate = substr($trackInfo['exe_date'], 0, 10);
        $exerciseId = $exercise->iId;
        $resultsStudentUrl = api_get_path(WEB_CODE_PATH).
            'exercise/result.php?id='.$exerciseId.'&'.api_get_cidreq();
        $resultsTeacherUrl = api_get_path(WEB_CODE_PATH).
            'exercise/exercise_show.php?action=edit&id='.$exerciseId.'&'.api_get_cidreq();

        $content = str_replace(
            [
                '((exercise_error_count))',
                '((all_answers_html))',
                '((all_answers_teacher_html))',
                '((exercise_title))',
                '((exercise_attempt_date))',
                '((link_to_test_result_page_student))',
                '((link_to_test_result_page_teacher))',
            ],
            [
                $wrongAnswersCount,
                $stats['all_answers_html'],
                $stats['all_answers_teacher_html'],
                $exercise->get_formated_title(),
                $attemptDate,
                $resultsStudentUrl,
                $resultsTeacherUrl,
            ],
            $content
        );

        $currentUserId = empty($currentUserId) ? api_get_user_id() : (int) $currentUserId;

        $content = AnnouncementManager::parseContent(
            $currentUserId,
            $content,
            api_get_course_id(),
            api_get_session_id()
        );

        return $content;
    }

    public static function sendNotification(
        $currentUserId,
        $objExercise,
        $exercise_stat_info,
        $courseInfo,
        $attemptCountToSend,
        $stats,
        $statsTeacher
    ) {
        $notifications = api_get_configuration_value('exercise_finished_notification_settings');
        if (empty($notifications)) {
            return false;
        }

        $studentId = $exercise_stat_info['exe_user_id'];
        $exerciseExtraFieldValue = new ExtraFieldValue('exercise');
        $wrongAnswersCount = $stats['failed_answers_count'];
        $exercisePassed = $stats['exercise_passed'];
        $countPendingQuestions = $stats['count_pending_questions'];
        $stats['all_answers_teacher_html'] = $statsTeacher['all_answers_html'];

        // If there are no pending questions (Open questions).
        if (0 === $countPendingQuestions) {
            /*$extraFieldData = $exerciseExtraFieldValue->get_values_by_handler_and_field_variable(
                $objExercise->iId,
                'signature_mandatory'
            );

            if ($extraFieldData && isset($extraFieldData['value']) && 1 === (int) $extraFieldData['value']) {
                if (ExerciseSignaturePlugin::exerciseHasSignatureActivated($objExercise)) {
                    $signature = ExerciseSignaturePlugin::getSignature($studentId, $exercise_stat_info);
                    if (false !== $signature) {
                        //return false;
                    }
                }
            }*/

            // Notifications.
            $extraFieldData = $exerciseExtraFieldValue->get_values_by_handler_and_field_variable(
                $objExercise->iId,
                'notifications'
            );
            $exerciseNotification = '';
            if ($extraFieldData && isset($extraFieldData['value'])) {
                $exerciseNotification = $extraFieldData['value'];
            }

            $subject = sprintf(get_lang('Failure on attempt %s at %s'), $attemptCountToSend, $courseInfo['title']);
            if ($exercisePassed) {
                $subject = sprintf(get_lang('Validation of exercise at %s'), $courseInfo['title']);
            }

            if ($exercisePassed) {
                $extraFieldData = $exerciseExtraFieldValue->get_values_by_handler_and_field_variable(
                    $objExercise->iId,
                    'MailSuccess'
                );
            } else {
                $extraFieldData = $exerciseExtraFieldValue->get_values_by_handler_and_field_variable(
                    $objExercise->iId,
                    'MailAttempt'.$attemptCountToSend
                );
            }

            // Blocking exercise.
            $blockPercentageExtra = $exerciseExtraFieldValue->get_values_by_handler_and_field_variable(
                $objExercise->iId,
                'blocking_percentage'
            );
            $blockPercentage = false;
            if ($blockPercentageExtra && isset($blockPercentageExtra['value']) && $blockPercentageExtra['value']) {
                $blockPercentage = $blockPercentageExtra['value'];
            }
            if ($blockPercentage) {
                $passBlock = $stats['total_percentage'] > $blockPercentage;
                if (false === $passBlock) {
                    $extraFieldData = $exerciseExtraFieldValue->get_values_by_handler_and_field_variable(
                        $objExercise->iId,
                        'MailIsBlockByPercentage'
                    );
                }
            }

            $extraFieldValueUser = new ExtraFieldValue('user');

            if ($extraFieldData && isset($extraFieldData['value'])) {
                $content = $extraFieldData['value'];
                $content = self::parseContent($content, $stats, $objExercise, $exercise_stat_info, $studentId);
                //if (false === $exercisePassed) {
                if (0 !== $wrongAnswersCount) {
                    $content .= $stats['failed_answers_html'];
                }

                $sendMessage = true;
                if (!empty($exerciseNotification)) {
                    foreach ($notifications as $name => $notificationList) {
                        if ($exerciseNotification !== $name) {
                            continue;
                        }
                        foreach ($notificationList as $notificationName => $attemptData) {
                            if ('student_check' === $notificationName) {
                                $sendMsgIfInList = isset($attemptData['send_notification_if_user_in_extra_field']) ? $attemptData['send_notification_if_user_in_extra_field'] : '';
                                if (!empty($sendMsgIfInList)) {
                                    foreach ($sendMsgIfInList as $skipVariable => $skipValues) {
                                        $userExtraFieldValue = $extraFieldValueUser->get_values_by_handler_and_field_variable(
                                            $studentId,
                                            $skipVariable
                                        );

                                        if (empty($userExtraFieldValue)) {
                                            $sendMessage = false;
                                            break;
                                        } else {
                                            $sendMessage = false;
                                            if (isset($userExtraFieldValue['value']) &&
                                                in_array($userExtraFieldValue['value'], $skipValues)
                                            ) {
                                                $sendMessage = true;
                                                break;
                                            }
                                        }
                                    }
                                }
                                break;
                            }
                        }
                    }
                }

                // Send to student.
                if ($sendMessage) {
                    MessageManager::send_message($currentUserId, $subject, $content);
                }
            }

            if (!empty($exerciseNotification)) {
                foreach ($notifications as $name => $notificationList) {
                    if ($exerciseNotification !== $name) {
                        continue;
                    }
                    foreach ($notificationList as $attemptData) {
                        $skipNotification = false;
                        $skipNotificationList = isset($attemptData['send_notification_if_user_in_extra_field']) ? $attemptData['send_notification_if_user_in_extra_field'] : [];
                        if (!empty($skipNotificationList)) {
                            foreach ($skipNotificationList as $skipVariable => $skipValues) {
                                $userExtraFieldValue = $extraFieldValueUser->get_values_by_handler_and_field_variable(
                                    $studentId,
                                    $skipVariable
                                );

                                if (empty($userExtraFieldValue)) {
                                    $skipNotification = true;
                                    break;
                                } else {
                                    if (isset($userExtraFieldValue['value'])) {
                                        if (!in_array($userExtraFieldValue['value'], $skipValues)) {
                                            $skipNotification = true;
                                            break;
                                        }
                                    } else {
                                        $skipNotification = true;
                                        break;
                                    }
                                }
                            }
                        }

                        if ($skipNotification) {
                            continue;
                        }

                        $email = isset($attemptData['email']) ? $attemptData['email'] : '';
                        $emailList = explode(',', $email);
                        if (empty($emailList)) {
                            continue;
                        }
                        $attempts = isset($attemptData['attempts']) ? $attemptData['attempts'] : [];
                        foreach ($attempts as $attempt) {
                            $sendMessage = false;
                            if (isset($attempt['attempt']) && $attemptCountToSend !== (int) $attempt['attempt']) {
                                continue;
                            }

                            if (!isset($attempt['status'])) {
                                continue;
                            }

                            if ($blockPercentage && isset($attempt['is_block_by_percentage'])) {
                                if ($attempt['is_block_by_percentage']) {
                                    if ($passBlock) {
                                        continue;
                                    }
                                } else {
                                    if (false === $passBlock) {
                                        continue;
                                    }
                                }
                            }

                            switch ($attempt['status']) {
                                case 'passed':
                                    if ($exercisePassed) {
                                        $sendMessage = true;
                                    }
                                    break;
                                case 'failed':
                                    if (false === $exercisePassed) {
                                        $sendMessage = true;
                                    }
                                    break;
                                case 'all':
                                    $sendMessage = true;
                                    break;
                            }

                            if ($sendMessage) {
                                $attachments = [];
                                if (isset($attempt['add_pdf']) && $attempt['add_pdf']) {
                                    // Get pdf content
                                    $pdfExtraData = $exerciseExtraFieldValue->get_values_by_handler_and_field_variable(
                                        $objExercise->iId,
                                        $attempt['add_pdf']
                                    );

                                    if ($pdfExtraData && isset($pdfExtraData['value'])) {
                                        $pdfContent = self::parseContent(
                                            $pdfExtraData['value'],
                                            $stats,
                                            $objExercise,
                                            $exercise_stat_info,
                                            $studentId
                                        );

                                        @$pdf = new PDF();
                                        $filename = get_lang('Test');
                                        $pdfPath = @$pdf->content_to_pdf(
                                            "<html><body>$pdfContent</body></html>",
                                            null,
                                            $filename,
                                            api_get_course_id(),
                                            'F',
                                            false,
                                            null,
                                            false,
                                            true
                                        );
                                        $attachments[] = ['filename' => $filename, 'path' => $pdfPath];
                                    }
                                }

                                $content = isset($attempt['content_default']) ? $attempt['content_default'] : '';
                                if (isset($attempt['content'])) {
                                    $extraFieldData = $exerciseExtraFieldValue->get_values_by_handler_and_field_variable(
                                        $objExercise->iId,
                                        $attempt['content']
                                    );
                                    if ($extraFieldData && isset($extraFieldData['value']) && !empty($extraFieldData['value'])) {
                                        $content = $extraFieldData['value'];
                                    }
                                }

                                if (!empty($content)) {
                                    $content = self::parseContent(
                                        $content,
                                        $stats,
                                        $objExercise,
                                        $exercise_stat_info,
                                        $studentId
                                    );
                                    foreach ($emailList as $email) {
                                        if (empty($email)) {
                                            continue;
                                        }
                                        api_mail_html(
                                            null,
                                            $email,
                                            $subject,
                                            $content,
                                            null,
                                            null,
                                            [],
                                            $attachments
                                        );
                                    }
                                }

                                if (isset($attempt['post_actions'])) {
                                    foreach ($attempt['post_actions'] as $action => $params) {
                                        switch ($action) {
                                            case 'subscribe_student_to_courses':
                                                foreach ($params as $code) {
                                                    $courseInfo = api_get_course_info($code);
                                                    CourseManager::subscribeUser(
                                                        $currentUserId,
                                                        $courseInfo['real_id']
                                                    );
                                                    break;
                                                }
                                                break;
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * Delete an exercise attempt.
     *
     * Log the exe_id deleted with the exe_user_id related.
     *
     * The attempt must belong to the given course (the current course by default): callers take the id from the
     * request, so without this check a teacher of one course could delete the results of another. The exercise
     * must also not be locked by a closed gradebook evaluation: every caller took the id from the request too, so
     * this is the one place that guarantee holds regardless of which page calls it.
     *
     * @param int      $exeId
     * @param int|null $courseId Course the attempt must belong to, current course when null
     */
    public static function deleteExerciseAttempt($exeId, $courseId = null)
    {
        $exeId = (int) $exeId;
        $courseId = null === $courseId ? (int) api_get_course_int_id() : (int) $courseId;

        $trackExerciseInfo = self::get_exercise_track_exercise_info($exeId);

        if (empty($trackExerciseInfo)) {
            return;
        }

        if (empty($courseId) || (int) $trackExerciseInfo['c_id'] !== $courseId) {
            return;
        }

        if (api_resource_is_locked_by_gradebook((int) $trackExerciseInfo['exe_exo_id'], LINK_EXERCISE)) {
            return;
        }

        $em = Container::getEntityManager();
        $em->createQueryBuilder()
            ->delete(TrackEAttempt::class, 'a')
            ->where('a.trackExercise = :exeId')
            ->setParameter('exeId', $exeId)
            ->getQuery()
            ->execute()
        ;
        $em->createQueryBuilder()
            ->delete(TrackEHotspot::class, 'h')
            ->where('h.hotspotExeId = :exeId')
            ->setParameter('exeId', $exeId)
            ->getQuery()
            ->execute()
        ;
        $em->createQueryBuilder()
            ->delete(TrackEExercise::class, 'e')
            ->where('e.exeId = :exeId')
            ->setParameter('exeId', $exeId)
            ->getQuery()
            ->execute()
        ;

        Event::addEvent(
            LOG_EXERCISE_ATTEMPT_DELETE,
            LOG_EXERCISE_ATTEMPT,
            $exeId,
            api_get_utc_datetime()
        );
        Event::addEvent(
            LOG_EXERCISE_ATTEMPT_DELETE,
            LOG_EXERCISE_AND_USER_ID,
            $exeId.'-'.$trackExerciseInfo['exe_user_id'],
            api_get_utc_datetime()
        );
    }

    /**
     * True only while getAttemptPdfHtml() includes exercise_show.php on behalf of an already authorized export.
     * The flag lives in PHP memory, so a request can never set it (unlike the export_type request parameter).
     */
    private static bool $internalAttemptExport = false;

    public static function isInternalAttemptExport(): bool
    {
        return self::$internalAttemptExport;
    }

    /**
     * Revision history of an attempt (exercise/exercise_history.php): one row per correction saved for a question of the
     * attempt, ordered by question position, with the name of the author (empty names for the original value, which has
     * no author).
     *
     * @return array<int, array{question: string, marks: float, teacher_comment: string, firstname: string, lastname: string, insert_date: string}>
     */
    public static function getAttemptRevisionHistory(int $exeId): array
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'q.question AS question',
                'a.marks AS marks',
                'a.teacherComment AS teacher_comment',
                'COALESCE(u.firstname, \'\') AS firstname',
                'COALESCE(u.lastname, \'\') AS lastname',
                'a.insertDate AS insert_date'
            )
            ->from(TrackEAttemptQualify::class, 'a')
            ->innerJoin(CQuizQuestion::class, 'q', 'WITH', 'q.iid = a.questionId')
            ->leftJoin(User::class, 'u', 'WITH', 'u.id = a.author')
            ->where('IDENTITY(a.trackExercise) = :exeId')
            ->setParameter('exeId', $exeId)
            ->orderBy('q.position', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map(
            static function (array $row): array {
                $row['insert_date'] = $row['insert_date']->format('Y-m-d H:i:s');

                return $row;
            },
            $rows
        );
    }

    /**
     * Number of distinct completed attempts of a test that answered a question (exercise/question_stats.php).
     * Attempts of the base course (no session) are those with a NULL or 0 session.
     *
     * @param int[] $userIds restrict to these users when not empty
     */
    public static function countAttemptsAnsweringQuestion(
        int $courseId,
        int $exerciseId,
        int $questionId,
        int $sessionId,
        array $userIds = []
    ): int {
        return self::attemptsOfQuestionQueryBuilder($courseId, $exerciseId, $questionId, $sessionId, $userIds)
            ->select('COUNT(DISTINCT te.exeId)')
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * Number of distinct completed attempts of a test where a question did not reach its full score
     * (exercise/question_stats.php).
     *
     * @param int[] $userIds restrict to these users when not empty
     */
    public static function countAttemptsFailingQuestion(
        int $courseId,
        int $exerciseId,
        int $questionId,
        int $sessionId,
        array $userIds = []
    ): int {
        return self::attemptsOfQuestionQueryBuilder($courseId, $exerciseId, $questionId, $sessionId, $userIds)
            ->select('COUNT(DISTINCT te.exeId)')
            ->innerJoin(CQuizQuestion::class, 'qq', 'WITH', 'qq.iid = ta.questionId')
            ->andWhere('ta.marks < qq.ponderation')
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * Id of the most recent attempt of a user at a test that is still open (empty status) in a course and session
     * (my_space/myStudents.php), or null when there is none.
     */
    public static function getLastOpenAttemptId(int $exerciseId, int $userId, int $courseId, int $sessionId): ?int
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('te.exeId')
            ->from(TrackEExercise::class, 'te')
            ->where('IDENTITY(te.quiz) = :exerciseId')
            ->andWhere('IDENTITY(te.user) = :userId')
            ->andWhere('IDENTITY(te.course) = :courseId')
            ->andWhere("te.status = ''")
            ->orderBy('te.exeDate', 'DESC')
            ->addOrderBy('te.exeId', 'DESC')
            ->setMaxResults(1)
            ->setParameter('exerciseId', $exerciseId)
            ->setParameter('userId', $userId)
            ->setParameter('courseId', $courseId)
        ;
        if ($sessionId > 0) {
            $qb->andWhere('IDENTITY(te.session) = :sessionId')->setParameter('sessionId', $sessionId);
        } else {
            $qb->andWhere('te.session IS NULL');
        }
        $exeId = $qb->getQuery()->getOneOrNullResult();

        return null === $exeId ? null : (int) $exeId['exeId'];
    }

    /**
     * @param int[] $userIds
     */
    private static function attemptsOfQuestionQueryBuilder(
        int $courseId,
        int $exerciseId,
        int $questionId,
        int $sessionId,
        array $userIds
    ): QueryBuilder {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->from(TrackEAttempt::class, 'ta')
            ->innerJoin('ta.trackExercise', 'te')
            ->where('IDENTITY(te.course) = :courseId')
            ->andWhere('IDENTITY(te.quiz) = :exerciseId')
            ->andWhere('ta.questionId = :questionId')
            ->andWhere('te.status <> :incomplete')
            ->setParameter('courseId', $courseId)
            ->setParameter('exerciseId', $exerciseId)
            ->setParameter('questionId', $questionId)
            ->setParameter('incomplete', 'incomplete')
        ;
        if ($sessionId > 0) {
            $qb->andWhere('IDENTITY(te.session) = :sessionId')->setParameter('sessionId', $sessionId);
        } else {
            $qb->andWhere('te.session IS NULL');
        }
        if (!empty($userIds)) {
            $qb->andWhere('IDENTITY(te.user) IN (:userIds)')
                ->setParameter('userIds', array_map('intval', $userIds))
            ;
        }

        return $qb;
    }

    /**
     * Tells whether an attempt (track_e_exercises row) belongs to the given course (the current one by default).
     * Pages taking an exe_id from the request must call this before reading or writing through it.
     * When $sessionId is given, the attempt must also belong to that session (0 = no session); when $exerciseId is
     * given, to that test. Null (default) skips the check, so existing callers keep the course-only behaviour.
     */
    public static function attemptBelongsToCourse(
        int $exeId,
        ?int $courseId = null,
        ?int $sessionId = null,
        ?int $exerciseId = null
    ): bool {
        $courseId = null === $courseId ? (int) api_get_course_int_id() : $courseId;
        if ($exeId <= 0 || $courseId <= 0) {
            return false;
        }

        $sql = 'SELECT exe_id FROM track_e_exercises WHERE exe_id = :exe AND c_id = :cid';
        $params = ['exe' => $exeId, 'cid' => $courseId];
        if (null !== $sessionId) {
            $sql .= ' AND COALESCE(session_id, 0) = :sid';
            $params['sid'] = $sessionId;
        }
        if (null !== $exerciseId) {
            $sql .= ' AND exe_exo_id = :quiz';
            $params['quiz'] = $exerciseId;
        }

        $found = Database::getManager()->getConnection()->fetchOne($sql.' LIMIT 1', $params);

        return false !== $found;
    }

    /**
     * The session whose attempts the current page may open, for attemptBelongsToCourse(): null means any session,
     * when the report of the base course also lists the attempts of the sessions.
     */
    public static function getSessionIdOfListedAttempts(): ?int
    {
        $sessionId = api_get_session_id();
        if (empty($sessionId)
            && 'true' === api_get_setting('exercise.show_exercise_session_attempts_in_base_course')
        ) {
            return null;
        }

        return $sessionId;
    }

    /**
     * The session whose attempts the current user can delete or close, null for any session. The report of the base
     * course can list the attempts of the sessions, but only a platform admin removes them from there.
     */
    public static function getSessionIdOfManageableAttempts(): ?int
    {
        return api_is_platform_admin() ? self::getSessionIdOfListedAttempts() : api_get_session_id();
    }

    /**
     * Tells whether a student's own in-progress attempt (track_e_exercises row) may still be written
     * through the student-facing save flow (save_exercise_by_now, exercise_result.php,
     * exercise_submit_modal.php). Once an attempt is no longer 'incomplete', does not belong to the
     * given user, or does not match the exercise/course/session currently held in session, it must
     * never be re-scored. The owner check lives here (not at each call site) so a future caller
     * cannot forget it.
     *
     * @param array<string, mixed> $exerciseStatInfo     the row from get_stat_track_exercise_info_by_exe_id()
     * @param int[]                $submittedQuestionIds question ids about to be saved; when given, each one
     *                                                    must belong to the attempt's own data_tracking
     */
    public static function attemptCanBeSaved(
        array $exerciseStatInfo,
        int $exerciseId,
        int $courseId,
        int $sessionId,
        int $userId,
        array $submittedQuestionIds = []
    ): bool {
        if (empty($exerciseStatInfo)) {
            return false;
        }

        if ((int) ($exerciseStatInfo['exe_user_id'] ?? 0) !== $userId) {
            return false;
        }

        if ('incomplete' !== (string) ($exerciseStatInfo['status'] ?? '')) {
            return false;
        }

        if ((int) ($exerciseStatInfo['exe_exo_id'] ?? 0) !== $exerciseId
            || (int) ($exerciseStatInfo['c_id'] ?? 0) !== $courseId
            || (int) ($exerciseStatInfo['session_id'] ?? 0) !== $sessionId
        ) {
            return false;
        }

        if (!empty($submittedQuestionIds)) {
            $allowedQuestionIds = array_map(
                'intval',
                array_filter(explode(',', (string) ($exerciseStatInfo['data_tracking'] ?? '')))
            );
            foreach (array_map('intval', $submittedQuestionIds) as $questionId) {
                if (!in_array($questionId, $allowedQuestionIds, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Stores the total score of an attempt (track_e_exercises) after a manual correction.
     */
    public static function updateAttemptScore(int $exeId, float $score): void
    {
        Database::getManager()->createQueryBuilder()
            ->update(TrackEExercise::class, 'e')
            ->set('e.score', ':score')
            ->where('e.exeId = :exeId')
            ->setParameter('score', $score)
            ->setParameter('exeId', $exeId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Closes an attempt left pending ("incomplete") of the given course. Returns the number of attempts closed.
     */
    public static function closeIncompleteAttempt(int $exeId, int $courseId): int
    {
        return (int) Database::getManager()->createQueryBuilder()
            ->update(TrackEExercise::class, 'e')
            ->set('e.status', ':closed')
            ->where('e.exeId = :exeId')
            ->andWhere('e.status = :incomplete')
            ->andWhere('IDENTITY(e.course) = :courseId')
            ->setParameter('closed', '')
            ->setParameter('incomplete', 'incomplete')
            ->setParameter('exeId', $exeId)
            ->setParameter('courseId', $courseId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Stores the score (and the status, when given) of a learning path item view after a test was corrected.
     */
    public static function updateLpItemViewScore(int $lpItemViewId, float $score, ?string $status = null): void
    {
        $qb = Database::getManager()->createQueryBuilder()
            ->update(CLpItemView::class, 'v')
            ->set('v.score', ':score')
            ->where('v.iid = :iid')
            ->setParameter('score', $score)
            ->setParameter('iid', $lpItemViewId)
        ;
        if (null !== $status) {
            $qb->set('v.status', ':status')->setParameter('status', $status);
        }
        $qb->getQuery()->execute();
    }

    /**
     * Tells whether a test is published (resource link not deleted) in the given course, and session when given.
     * Exercise::read() does not scope by course, so pages taking an exerciseId from the request must call this.
     */
    public static function exerciseBelongsToCourse(int $exerciseId, int $courseId, ?int $sessionId = null): bool
    {
        return self::resourceLinkedToCourse('c_quiz', $exerciseId, $courseId, $sessionId);
    }

    /**
     * Same as exerciseBelongsToCourse() for a question (c_quiz_question), which carries its own resource link.
     */
    public static function questionBelongsToCourse(int $questionId, int $courseId, ?int $sessionId = null): bool
    {
        return self::resourceLinkedToCourse('c_quiz_question', $questionId, $courseId, $sessionId);
    }

    /**
     * Tells whether a question is one of those the learner got in an attempt (track_e_exercises row).
     * Old attempts may have no question list (data_tracking): for them, any question of the test is accepted.
     */
    public static function questionBelongsToAttempt(int $questionId, array $attemptInfo): bool
    {
        if ($questionId <= 0) {
            return false;
        }

        if (!empty($attemptInfo['data_tracking'])) {
            return in_array($questionId, array_map('intval', explode(',', (string) $attemptInfo['data_tracking'])), true);
        }

        $found = Database::getManager()->getConnection()->fetchOne(
            'SELECT 1 FROM c_quiz_rel_question WHERE quiz_id = :quiz AND question_id = :question LIMIT 1',
            ['quiz' => (int) ($attemptInfo['exe_exo_id'] ?? 0), 'question' => $questionId]
        );

        return false !== $found;
    }

    /**
     * Same as exerciseBelongsToCourse() for a question category (c_quiz_question_category).
     */
    public static function questionCategoryBelongsToCourse(int $categoryId, int $courseId, ?int $sessionId = null): bool
    {
        return self::resourceLinkedToCourse('c_quiz_question_category', $categoryId, $courseId, $sessionId);
    }

    private static function resourceLinkedToCourse(string $table, int $iid, int $courseId, ?int $sessionId): bool
    {
        if ($iid <= 0 || $courseId <= 0 || !in_array($table, ['c_quiz', 'c_quiz_question', 'c_quiz_question_category'], true)) {
            return false;
        }

        $sessionId = (int) $sessionId;
        $sessionCondition = $sessionId > 0
            ? 'AND (link.session_id IS NULL OR link.session_id = :sid)'
            : 'AND (link.session_id IS NULL OR link.session_id = 0)';
        $params = ['iid' => $iid, 'cid' => $courseId];
        if ($sessionId > 0) {
            $params['sid'] = $sessionId;
        }

        $found = Database::getManager()->getConnection()->fetchOne(
            'SELECT t.iid
             FROM '.$table.' t
             INNER JOIN resource_link link ON link.resource_node_id = t.resource_node_id
             WHERE t.iid = :iid AND link.c_id = :cid AND link.deleted_at IS NULL '.$sessionCondition.'
             LIMIT 1',
            $params
        );

        return false !== $found;
    }

    /**
     * Whether the current user may change a test (c_quiz) or a question (c_quiz_question) itself. In a session, what
     * is shared with the base course or another session is only for the teachers of the course.
     */
    public static function canModifyInCurrentSession(string $table, int $iid): bool
    {
        $sessionId = api_get_session_id();
        if (empty($sessionId)
            || api_is_platform_admin()
            || CourseManager::is_course_teacher(api_get_user_id(), api_get_course_id())
        ) {
            return true;
        }

        if ($iid <= 0 || !in_array($table, ['c_quiz', 'c_quiz_question'], true)) {
            return false;
        }

        $shared = Database::getManager()->getConnection()->fetchOne(
            'SELECT t.iid
             FROM '.$table.' t
             INNER JOIN resource_link link ON link.resource_node_id = t.resource_node_id
             WHERE t.iid = :iid AND link.deleted_at IS NULL
                AND (link.c_id IS NULL OR link.c_id <> :cid OR link.session_id IS NULL OR link.session_id <> :sid)
             LIMIT 1',
            ['iid' => $iid, 'cid' => api_get_course_int_id(), 'sid' => $sessionId]
        );

        return false === $shared;
    }

    public static function scorePassed($score, $total)
    {
        $compareResult = bccomp($score, $total, 3);
        $scorePassed = 1 === $compareResult || 0 === $compareResult;
        if (false === $scorePassed) {
            $epsilon = 0.00001;
            if (abs($score - $total) < $epsilon) {
                $scorePassed = true;
            }
        }

        return $scorePassed;
    }

    /**
     * Returns the HTML for a specific exercise attempt, ready for PDF generation.
     */
    public static function getAttemptPdfHtml(int $exeId, int $courseId, int $sessionId): string
    {
        $_GET = [
            'id'           => $exeId,
            'action'       => 'export',
            'export_type'  => 'all_results',
            'cid'          => $courseId,
            'sid'          => $sessionId,
            'gid'          => 0,
            'gradebook'    => 0,
            'origin'       => '',
        ];
        $_REQUEST = $_GET + $_REQUEST;

        self::$internalAttemptExport = true;
        ob_start();
        try {
            include __DIR__ . '/../../exercise/exercise_show.php';
        } finally {
            self::$internalAttemptExport = false;
        }

        return ob_get_clean();
    }

    /**
     * Generates and saves a PDF for a single exercise attempt
     */
    public static function saveFileExerciseResultPdfDirect(
        int    $exeId,
        int    $courseId,
        int    $sessionId,
        string $exportFolderPath
    ): void {
        // Retrieve the HTML for this attempt and convert it to PDF
        $html = self::getAttemptPdfHtml($exeId, $courseId, $sessionId);

        // Determine filename and path based on user information
        $track   = self::get_exercise_track_exercise_info($exeId);
        $userId  = $track['exe_user_id'] ?? 0;
        $user    = api_get_user_info($userId);
        $pdfName = api_replace_dangerous_char(
            ($user['firstname'] ?? 'user') . '_' .
            ($user['lastname']  ?? 'unknown') .
            '_attemptId' . $exeId . '.pdf'
        );
        $filePath = rtrim($exportFolderPath, '/') . '/' . $pdfName;

        if (file_exists($filePath)) {
            return;
        }

        // Ensure the directory exists
        $dir = dirname($filePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // Use Chamilo's PDF class to generate and save the file
        $params = [
            'filename'    => $pdfName,
            'course_code' => api_get_course_id(),
        ];
        $pdf = new PDF('A4', 'P', $params);
        $pdf->html_to_pdf_with_template(
            $html,
            true,
            false,
            true,
            [],
            'F',
            $filePath
        );
    }

    /**
     * Exports all results of an exercise to a ZIP archive by generating PDFs on disk and then sending the ZIP to the browser.
     */
    public static function exportExerciseAllResultsZip(
        int   $sessionId,
        int   $courseId,
        int   $exerciseId,
        array $filterDates = [],
        string $mainPath    = ''
    ) {
        $em = Container::getEntityManager();

        /** @var CourseEntity|null $course */
        $course = $em->getRepository(CourseEntity::class)->find($courseId);
        /** @var CQuiz|null $quiz */
        $quiz   = $em->getRepository(CQuiz::class)->findOneBy(['iid' => $exerciseId]);
        $session = null;

        if (!$course) {
            Display::addFlash(Display::return_message(get_lang('Course not found'), 'warning', false));
            return false;
        }
        if (!$quiz) {
            Display::addFlash(Display::return_message(get_lang('Test not found or not visible'), 'warning', false));
            return false;
        }
        if ($sessionId > 0) {
            $session = $em->getRepository(SessionEntity::class)->find($sessionId);
            if (!$session) {
                Display::addFlash(Display::return_message(get_lang('Session not found'), 'warning', false));
                return false;
            }
        }

        // Fetch exe_ids with Doctrine, accepting NULL/0 session when $sessionId == 0
        $exeIds = self::findAttemptExeIdsForExport($course, $quiz, $session, $filterDates);

        // Optional: hard fallback with native SQL to catch legacy session_id=0 rows if needed
        if (empty($exeIds) && $sessionId === 0) {
            $exeIds = self::findAttemptExeIdsFallbackSql($courseId, $exerciseId, $filterDates);
        }

        if (empty($exeIds)) {
            Display::addFlash(
                Display::return_message(
                    get_lang('No result found for export in this test.'),
                    'warning',
                    false
                )
            );
            return false;
        }

        // Prepare a temporary folder for the PDFs
        $exportName       = 'S' . (int)($sessionId) . '-C' . (int)($courseId) . '-T' . (int)($exerciseId);
        $baseDir          = api_get_path(SYS_ARCHIVE_PATH);
        $exportFolderPath = $baseDir . 'pdfexport-' . $exportName;
        if (is_dir($exportFolderPath)) {
            rmdirr($exportFolderPath);
        }
        mkdir($exportFolderPath, 0755, true);

        // Generate a PDF for each attempt
        foreach ($exeIds as $exeId) {
            self::saveFileExerciseResultPdfDirect(
                (int)$exeId,
                (int)$courseId,
                (int)$sessionId,
                $exportFolderPath
            );
        }

        // Create the ZIP archive containing all generated PDFs
        $zipFilePath = $baseDir . 'pdfexport-' . $exportName . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($zipFilePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \Exception('Failed to create ZIP file');
        }
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($exportFolderPath),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($files as $file) {
            if (!$file->isDir()) {
                $filePath     = $file->getRealPath();
                $relativePath = substr($filePath, strlen($exportFolderPath) + 1);
                $zip->addFile($filePath, $relativePath);
            }
        }
        $zip->close();
        rmdirr($exportFolderPath);

        // Send the ZIP file to the browser or move it to mainPath
        if (!empty($mainPath)) {
            @rename($zipFilePath, $mainPath . '/pdfexport-' . $exportName . '.zip');
            return true;
        }

        session_write_close();
        while (ob_get_level()) {
            @ob_end_clean();
        }

        header('Content-Description: File Transfer');
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="pdfexport-' . $exportName . '.zip"');
        header('Content-Transfer-Encoding: binary');
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . filesize($zipFilePath));

        readfile($zipFilePath);
        @unlink($zipFilePath);
        exit;
    }

    /**
     * Return exe_ids for export using Doctrine (handles NULL/0 sessions safely).
     */
    private static function findAttemptExeIdsForExport(
        CourseEntity $course,
        CQuiz $quiz,
        ?SessionEntity $session,
        array $filterDates
    ): array {
        $em = Container::getEntityManager();

        $qb = $em->createQueryBuilder()
            ->select('te.exeId AS exeId')
            ->from(TrackEExercise::class, 'te')
            ->where('te.course = :course')
            ->andWhere('te.quiz = :quiz')
            ->setParameter('course', $course)
            ->setParameter('quiz', $quiz);

        // Session filter:
        if ($session) {
            $qb->andWhere('te.session = :session')->setParameter('session', $session);
        } else {
            // Accept both NULL and legacy "0" values
            // IDENTITY() extracts the FK raw value to match 0 if present
            $qb->andWhere('(te.session IS NULL OR IDENTITY(te.session) = 0)');
        }

        // Date filters on exeDate
        if (!empty($filterDates['start_date'])) {
            $qb->andWhere('te.exeDate >= :start')
                ->setParameter('start', new DateTime($filterDates['start_date']));
        }
        if (!empty($filterDates['end_date'])) {
            $qb->andWhere('te.exeDate <= :end')
                ->setParameter('end', new DateTime($filterDates['end_date']));
        }

        $qb->orderBy('te.exeDate', 'DESC')->setMaxResults(5000);

        $rows = $qb->getQuery()->getScalarResult();
        $exeIds = array_map(static fn($r) => (int)$r['exeId'], $rows);


        return array_values(array_unique($exeIds));
    }

    /**
     * Fallback with native SQL for very legacy rows (session_id=0 and column names).
     */
    private static function findAttemptExeIdsFallbackSql(
        int $courseId,
        int $quizIid,
        array $filterDates
    ): array {
        $conn = Container::getEntityManager()->getConnection();

        $sql = 'SELECT te.exe_id
            FROM track_e_exercises te
            WHERE te.c_id = :cid
              AND te.exe_exo_id = :iid
              AND (te.session_id IS NULL OR te.session_id = 0)';

        $params = ['cid' => $courseId, 'iid' => $quizIid];
        $types  = [];

        if (!empty($filterDates['start_date'])) {
            $sql .= ' AND te.exe_date >= :start';
            $params['start'] = $filterDates['start_date'];
        }
        if (!empty($filterDates['end_date'])) {
            $sql .= ' AND te.exe_date <= :end';
            $params['end'] = $filterDates['end_date'];
        }

        $sql .= ' ORDER BY te.exe_date DESC LIMIT 5000';

        $rows = $conn->fetchAllAssociative($sql, $params, $types);
        $exeIds = array_map(static fn($r) => (int)$r['exe_id'], $rows);

        return $exeIds;
    }

    /**
     * Calculates the overall score for Combination-type questions.
     */
    public static function getUserQuestionScoreGlobal(
        int   $answerType,
        array $listCorrectAnswers,
        int   $exeId,
        int   $questionId,
        float $questionWeighting,
        array $choice = [],
        int $nbrAnswers = 0
    ): float
    {
        $nbrCorrect = 0;
        $nbrOptions = 0;
        $choice = is_array($choice) ? $choice : [];
        switch ($answerType) {
            case FILL_IN_BLANKS_COMBINATION:
                if (!empty($listCorrectAnswers)) {
                    if (!empty($listCorrectAnswers['student_score']) && is_array($listCorrectAnswers['student_score'])) {
                        foreach ($listCorrectAnswers['student_score'] as $val) {
                            if ((int) $val === 1) {
                                $nbrCorrect++;
                            }
                        }
                    }
                    if (!empty($listCorrectAnswers['words_count'])) {
                        $nbrOptions = (int) $listCorrectAnswers['words_count'];
                    } elseif (!empty($listCorrectAnswers['words']) && is_array($listCorrectAnswers['words'])) {
                        $nbrOptions = count($listCorrectAnswers['words']);
                    }
                }
                break;

            case HOT_SPOT_COMBINATION:
                if (!empty($listCorrectAnswers) && is_array($listCorrectAnswers) && is_array($choice)) {
                    foreach ($listCorrectAnswers as $idx => $val) {
                        if (isset($choice[$idx]) && (int) $choice[$idx] === 1) {
                            $nbrCorrect++;
                        }
                    }
                } else {
                    $nbrCorrect = (int) Container::getEntityManager()->createQueryBuilder()
                        ->select('COUNT(h.hotspotId)')
                        ->from(TrackEHotspot::class, 'h')
                        ->where('h.hotspotExeId = :exeId')
                        ->andWhere('h.hotspotQuestionId = :questionId')
                        ->andWhere('h.hotspotCorrect = true')
                        ->setParameter('exeId', (int) $exeId)
                        ->setParameter('questionId', (int) $questionId)
                        ->getQuery()
                        ->getSingleScalarResult()
                    ;
                }
                $nbrOptions = (int) $nbrAnswers;
                break;

            case MATCHING_COMBINATION:
            case MATCHING_DRAGGABLE_COMBINATION:
                if (isset($listCorrectAnswers['form_values'])) {
                    if (isset($listCorrectAnswers['form_values']['correct'])) {
                        $nbrCorrect = count($listCorrectAnswers['form_values']['correct']);
                        $nbrOptions = (int) $listCorrectAnswers['form_values']['count_options'];
                    }
                } else {
                    if (isset($listCorrectAnswers['from_database'])) {
                        if (isset($listCorrectAnswers['from_database']['correct'])) {
                            $nbrCorrect = count($listCorrectAnswers['from_database']['correct']);
                            $nbrOptions = (int) $listCorrectAnswers['from_database']['count_options'];
                        }
                    }
                }
                break;
        }

        $questionScore = 0.0;
        if ($nbrOptions > 0 && $nbrCorrect === $nbrOptions) {
            $questionScore = (float) $questionWeighting;
        }

        return $questionScore;
    }

    /**
     * Build a public URL for a ResourceNode file used in exercises.
     * Returns an empty string when the node is null or when the underlying
     * file/route cannot be resolved (we do not want to break the exercise view).
     *
     * @param ResourceNode|null $resourceNode
     * @param array                                        $extraParams
     *
     * @return string
     */
    public static function getPublicUrlForResourceNode(?ResourceNode $resourceNode): string
    {
        if (null === $resourceNode) {
            return '';
        }

        try {
            /** @var ResourceNodeRepository $resourceNodeRepo */
            $resourceNodeRepo = Container::getResourceNodeRepository();
            $resourceType = $resourceNode->getResourceType();
            $tool         = $resourceType?->getTool();
            $url = $resourceNodeRepo->getResourceFileUrl($resourceNode);

            return $url;
        } catch (Throwable $e) {
            error_log(sprintf(
                '[ORAL_FILE_AUDIO][node=%s] Exception in getPublicUrlForResourceNode(): %s (%s) at %s:%d',
                $resourceNode?->getId() ?? 'null',
                $e->getMessage(),
                get_class($e),
                $e->getFile(),
                $e->getLine()
            ));

            return '';
        }
    }

    /**
     * Normalize the attempt question list:
     * - Media questions are containers and must NOT be counted as real questions.
     * - When random questions are enabled ($objExercise->random > 0),
     *   ensure we have exactly N answerable questions by topping up from the exercise pool.
     *
     * @param Exercise $objExercise
     * @param int[]    $ids
     *
     * @return int[]
     */
    public static function normalizeAttemptQuestionList(Exercise $objExercise, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        $randomCount = isset($objExercise->random) ? (int) $objExercise->random : 0;

        // Remove media questions from the list (and page breaks only in random mode).
        $normalized = [];
        foreach ($ids as $qid) {
            $q = Question::read((int) $qid);
            if (!$q) {
                continue;
            }

            // Media questions are not answerable.
            if ((int) $q->type === MEDIA_QUESTION) {
                continue;
            }

            // Random selection applies to answerable questions, not structural breaks.
            if ($randomCount > 0 && (int) $q->type === PAGE_BREAK) {
                continue;
            }

            $normalized[] = (int) $qid;
        }

        if ($randomCount <= 0) {
            return $normalized;
        }

        // Trim if we somehow have too many.
        if (count($normalized) > $randomCount) {
            return array_slice($normalized, 0, $randomCount);
        }

        // Top up if we have too few after removing media questions.
        if (count($normalized) < $randomCount) {
            $pool = [];
            foreach ((array) $objExercise->getQuestionOrderedList() as $qid) {
                $qid = (int) $qid;
                $q = Question::read($qid);
                if (!$q) {
                    continue;
                }

                if ((int) $q->type === MEDIA_QUESTION || (int) $q->type === PAGE_BREAK) {
                    continue;
                }

                $pool[] = $qid;
            }

            // Remove already selected.
            $pool = array_values(array_diff($pool, $normalized));

            if (!empty($pool)) {
                shuffle($pool);
            }

            $needed = $randomCount - count($normalized);
            if ($needed > 0) {
                $normalized = array_merge($normalized, array_slice($pool, 0, $needed));
            }
        }

        return $normalized;
    }

    /**
     * Persist corrected data_tracking back to DB so the attempt stays stable.
     *
     * @param int   $exeId
     * @param int[] $questionList
     * @param array $exerciseStatInfo
     */
    public static function updateAttemptDataTrackingIfNeeded(int $exeId, array $questionList, array &$exerciseStatInfo): void
    {
        if ($exeId <= 0) {
            return;
        }

        $newTracking = implode(',', array_map('intval', $questionList));
        $oldTracking = isset($exerciseStatInfo['data_tracking']) ? (string) $exerciseStatInfo['data_tracking'] : '';

        if ($newTracking === $oldTracking) {
            return;
        }

        Container::getEntityManager()->createQueryBuilder()
            ->update(TrackEExercise::class, 'e')
            ->set('e.dataTracking', ':tracking')
            ->where('e.exeId = :exeId')
            ->setParameter('tracking', $newTracking)
            ->setParameter('exeId', (int) $exeId)
            ->getQuery()
            ->execute()
        ;

        $exerciseStatInfo['data_tracking'] = $newTracking;
    }


    private static function getCourseResourceNodeId(int $courseId): int
    {
        if ($courseId <= 0) {
            return 0;
        }

        $course = Container::getEntityManager()->getRepository(CourseEntity::class)->find($courseId);
        if (!$course instanceof CourseEntity) {
            return 0;
        }

        $resourceNode = $course->getResourceNode();

        return null !== $resourceNode ? (int) $resourceNode->getId() : 0;
    }

    /**
     * Build the modern Vue create URL for an exercise when a legacy integration
     * still needs to create a test without showing legacy exercise UI.
     */
    public static function buildVueCreateUrl(
        array $extraParams = [],
        ?int $courseId = null,
        ?int $sessionId = null,
        ?int $groupId = null
    ): ?string {
        $courseId = $courseId ?? (int) api_get_course_int_id();
        if ($courseId <= 0) {
            return null;
        }

        $nodeId = self::getCourseResourceNodeId($courseId);
        if ($nodeId <= 0) {
            return null;
        }

        $sessionId = $sessionId ?? (int) api_get_session_id();
        $groupId = $groupId ?? (int) api_get_group_id();
        $params = [
            'cid' => $courseId,
            'sid' => max(0, $sessionId),
            'gid' => max(0, $groupId),
        ];

        foreach ($extraParams as $key => $value) {
            if (null === $value || '' === (string) $value) {
                continue;
            }
            $params[$key] = $value;
        }

        return rtrim(api_get_path(WEB_PATH), '/').'/resources/exercise/'.$nodeId.'/create?'.http_build_query($params);
    }

    /**
     * URL of a page of the tests tool in Vue, such as "import/aiken" or "question-categories", for the current course.
     */
    public static function buildVueToolUrl(string $page): string
    {
        return api_get_path(WEB_PATH).'resources/exercise/'.self::getCourseResourceNodeId((int) api_get_course_int_id())
            .'/'.$page.'?'.http_build_query([
                'cid' => (int) api_get_course_int_id(),
                'sid' => (int) api_get_session_id(),
                'gid' => (int) api_get_group_id(),
            ]);
    }

    /**
     * Build the modern Vue overview URL for an exercise when a legacy integration
     * still needs to point to a test.
     */
    public static function buildVueOverviewUrl(
        int $exerciseId,
        array $extraParams = [],
        ?int $courseId = null,
        ?int $sessionId = null,
        ?int $groupId = null
    ): ?string {
        if ($exerciseId <= 0) {
            return null;
        }

        $courseId = $courseId ?? (int) api_get_course_int_id();
        if ($courseId <= 0) {
            return null;
        }

        $nodeId = self::getCourseResourceNodeId($courseId);
        if ($nodeId <= 0) {
            return null;
        }

        $sessionId = $sessionId ?? (int) api_get_session_id();
        $groupId = $groupId ?? (int) api_get_group_id();
        $params = [
            'cid' => $courseId,
            'sid' => max(0, $sessionId),
            'gid' => max(0, $groupId),
        ];

        foreach ($extraParams as $key => $value) {
            if (null === $value || '' === (string) $value) {
                continue;
            }
            $params[$key] = $value;
        }

        return rtrim(api_get_path(WEB_PATH), '/').'/resources/exercise/'.$nodeId.'/'.$exerciseId.'/overview?'.http_build_query($params);
    }

    /**
     * Mirrors what api_get_session_condition() used to append as SQL text: a session id of 0 also matches the
     * results stored without session (NULL).
     *
     * @param int|string|null $sessionId
     */
    private static function restrictToSession(
        QueryBuilder $qb,
        $sessionId,
        string $field,
        string $nullField
    ): void {
        $sessionId = (int) $sessionId;
        if (empty($sessionId)) {
            $qb->andWhere("($field = 0 OR $nullField IS NULL)");

            return;
        }

        $qb->andWhere($field.' = :sessionId')->setParameter('sessionId', $sessionId);
    }

    /**
     * The SELECT expressions of every column of an entity table, aliased to the column names.
     *
     * @return array{0: string[], 1: array<string, string>} the expressions and the Doctrine type of each column
     */
    private static function entityColumns(string $class, string $alias): array
    {
        $metadata = Container::getEntityManager()->getClassMetadata($class);
        $selects = [];
        $types = [];
        foreach ($metadata->getFieldNames() as $field) {
            $column = $metadata->getColumnName($field);
            $selects[] = $alias.'.'.$field.' AS '.$column;
            $types[$column] = $metadata->getTypeOfField($field);
        }
        foreach ($metadata->getAssociationNames() as $association) {
            if ($metadata->isAssociationInverseSide($association) || !$metadata->isSingleValuedAssociation($association)) {
                continue;
            }
            $selects[] = 'IDENTITY('.$alias.'.'.$association.') AS '.$metadata->getSingleAssociationJoinColumnName($association);
        }

        return [$selects, $types];
    }

    /**
     * The raw table row carried the database representation of every value (dates as strings, flags as 0/1).
     *
     * @param array<string, string> $types Doctrine type of the columns that are entity fields
     */
    private static function toLegacyRow(array $row, array $types): array
    {
        $platform = Container::getEntityManager()->getConnection()->getDatabasePlatform();
        foreach ($types as $column => $type) {
            if (isset($row[$column])) {
                $row[$column] = Type::getType($type)->convertToDatabaseValue($row[$column], $platform);
            }
        }

        return $row;
    }

    /**
     * The marks of the first stored row (lowest id) of every question of an attempt. An attempt keeps one row
     * per answer of a question, the legacy "GROUP BY question_id" picked one of them without saying which.
     *
     * @return array<int, float> marks by question id
     */
    public static function getFirstAttemptMarksPerQuestion(int $exeId): array
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('a.questionId AS questionId', 'a.marks AS marks')
            ->from(TrackEAttempt::class, 'a')
            ->where('IDENTITY(a.trackExercise) = :exeId')
            ->orderBy('a.id')
            ->setParameter('exeId', $exeId)
            ->getQuery()
            ->getArrayResult();

        $marks = [];
        foreach ($rows as $row) {
            $marks[(int) $row['questionId']] ??= (float) $row['marks'];
        }

        return $marks;
    }

    /**
     * The questions answered in an attempt, in the order of the quiz, with the answer of the first stored row
     * (lowest id) of each. One entry per (question order, question).
     *
     * @param int|null $userId restrict the rows to this attempt owner (null: no restriction)
     *
     * @return array<int, array{question_id: int, answer: string}>
     */
    public static function getAttemptAnswersInQuizOrder(int $exeId, ?int $userId = null): array
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('a.questionId AS questionId', 'a.answer AS answer', 'rq.questionOrder AS questionOrder')
            ->from(TrackEAttempt::class, 'a')
            ->innerJoin('a.trackExercise', 'te')
            ->innerJoin(CQuizRelQuestion::class, 'rq', 'WITH', 'rq.quiz = te.quiz AND IDENTITY(rq.question) = a.questionId')
            ->where('IDENTITY(a.trackExercise) = :exeId')
            ->orderBy('rq.questionOrder')
            ->addOrderBy('a.questionId')
            ->addOrderBy('a.id')
            ->setParameter('exeId', $exeId);
        if (null !== $userId) {
            $qb->andWhere('IDENTITY(a.user) = :userId')->setParameter('userId', $userId);
        }

        $seen = [];
        $result = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $key = $row['questionOrder'].'-'.$row['questionId'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $result[] = ['question_id' => (int) $row['questionId'], 'answer' => (string) $row['answer']];
        }

        return $result;
    }

    /**
     * The live monitor of a test: one row per user that has an unfinished (outside a learning path) attempt started
     * after $since. A user with several unfinished attempts is listed with the latest one (highest exe_id), the one
     * they are working on; the legacy "GROUP BY exe_user_id" picked one without saying which.
     *
     * @param int    $sortColumn 1 attempt id, 2 user id, 3 first name, 4 last name, 5 status, 6 start date,
     *                           7 max score, 8 score ratio; anything else sorts by attempt id
     * @param string $direction  'asc' or 'desc'
     *
     * @return array<int, array{exe_id: int, exe_user_id: int, firstname: string, lastname: string, status: string, start_date: string, max_score: float, score: float|null, count_questions: int}>
     */
    public static function getLiveAttemptRows(int $exerciseId, DateTime $since, int $sortColumn, string $direction): array
    {
        $em = Container::getEntityManager();
        $attempts = $em->createQueryBuilder()
            ->select('te.exeId AS exe_id', 'IDENTITY(te.user) AS exe_user_id', 'u.firstname', 'u.lastname', 'te.status', 'te.startDate AS start_date', 'te.maxScore AS max_score', 'te.score AS raw_score')
            ->from(TrackEExercise::class, 'te')
            ->innerJoin('te.user', 'u')
            ->where('IDENTITY(te.quiz) = :exerciseId')
            ->andWhere('te.origLpId = 0')
            ->andWhere('te.status = :incomplete')
            ->andWhere('te.startDate > :since')
            ->andWhere('u.active <> :deleted')
            ->orderBy('te.exeId', 'DESC')
            ->setParameter('exerciseId', $exerciseId)
            ->setParameter('incomplete', 'incomplete')
            ->setParameter('since', $since)
            ->setParameter('deleted', USER_SOFT_DELETED)
            ->getQuery()
            ->getArrayResult();

        $rows = [];
        foreach ($attempts as $attempt) {
            $userId = (int) $attempt['exe_user_id'];
            if (isset($rows[$userId])) {
                continue;
            }
            $maxScore = (float) $attempt['max_score'];
            $rows[$userId] = [
                'exe_id' => (int) $attempt['exe_id'],
                'exe_user_id' => $userId,
                'firstname' => (string) $attempt['firstname'],
                'lastname' => (string) $attempt['lastname'],
                'status' => (string) $attempt['status'],
                'start_date' => $attempt['start_date']->format('Y-m-d H:i:s'),
                'max_score' => $maxScore,
                'score' => 0.0 === $maxScore ? null : (float) $attempt['raw_score'] / $maxScore,
                'count_questions' => 0,
            ];
        }
        if ([] === $rows) {
            return [];
        }

        $exeIds = array_column($rows, 'exe_id');
        $counts = $em->createQueryBuilder()
            ->select('IDENTITY(a.trackExercise) AS exe_id', 'IDENTITY(a.user) AS user_id', 'COUNT(DISTINCT a.questionId) AS nb')
            ->from(TrackEAttempt::class, 'a')
            ->where('IDENTITY(a.trackExercise) IN (:exeIds)')
            ->groupBy('a.trackExercise')
            ->addGroupBy('a.user')
            ->setParameter('exeIds', $exeIds)
            ->getQuery()
            ->getArrayResult();
        $byAttempt = [];
        foreach ($counts as $count) {
            $byAttempt[(int) $count['exe_id'].'-'.(int) $count['user_id']] = (int) $count['nb'];
        }
        foreach ($rows as $userId => $row) {
            $rows[$userId]['count_questions'] = $byAttempt[$row['exe_id'].'-'.$userId] ?? 0;
        }

        $keys = [1 => 'exe_id', 2 => 'exe_user_id', 3 => 'firstname', 4 => 'lastname', 5 => 'status', 6 => 'start_date', 7 => 'max_score', 8 => 'score'];
        $key = $keys[$sortColumn] ?? 'exe_id';
        $sign = 'asc' === $direction ? 1 : -1;
        $rows = array_values($rows);
        usort(
            $rows,
            static fn (array $a, array $b): int => $sign * ($a[$key] <=> $b[$key]) ?: $a['exe_id'] <=> $b['exe_id']
        );

        return $rows;
    }

    /**
     * The attempts of the results report of a course (ExerciseResult): one row per attempt of the tests that are
     * still published (a link of the test that is not deleted), with the user and learning path of the attempt.
     * The keys are the aliases the report has always used.
     *
     * @param int|null $userId          only the attempts of this user (the report of one student is ordered by name)
     * @param bool     $allSessions     do not restrict the attempts to the session (base course shows all)
     * @param bool     $westernNameOrder order of the first/last name sort of the one-student report
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getAttemptReportRows(
        int $courseId,
        int $sessionId,
        bool $allSessions,
        int $exerciseId = 0,
        ?int $userId = null,
        bool $westernNameOrder = true
    ): array {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'u.firstname AS firstname',
                'u.lastname AS lastname',
                'u.officialCode AS official_code',
                'ce.title AS extitle',
                'te.score AS exresult',
                'te.maxScore AS exweight',
                'te.exeDate AS exdate',
                'te.exeId AS exid',
                'u.email AS exemail',
                'te.startDate AS exstart',
                'te.stepsCounter AS exstep',
                'u.id AS excruid',
                'te.exeDuration AS duration',
                'ce.resultsDisabled AS exdisabled',
                'te.origLpId AS orig_lp_id',
                'lp.title AS lp_name',
                'u.username AS username',
                'te.status AS exstatus'
            )
            ->from(TrackEExercise::class, 'te')
            ->innerJoin('te.quiz', 'ce')
            ->innerJoin('te.user', 'u')
            ->leftJoin(CLp::class, 'lp', 'WITH', 'lp.iid = te.origLpId')
            ->where('IDENTITY(te.course) = :courseId')
            ->andWhere(
                'EXISTS (SELECT 1 FROM '.ResourceLink::class.' rl WHERE rl.resourceNode = ce.resourceNode AND rl.deletedAt IS NULL)'
            )
            ->setParameter('courseId', $courseId);

        if (!$allSessions) {
            self::restrictToSession($qb, $sessionId, 'IDENTITY(te.session)', 'te.session');
        }
        if ($exerciseId > 0) {
            $qb->andWhere('IDENTITY(te.quiz) = :exerciseId')->setParameter('exerciseId', $exerciseId);
        }
        if (null !== $userId && $userId > 0) {
            $qb->andWhere('IDENTITY(te.user) = :userId')->setParameter('userId', $userId);
            $qb->orderBy($westernNameOrder ? 'u.firstname' : 'u.lastname')
                ->addOrderBy('te.course')
                ->addOrderBy('ce.title')
                ->addOrderBy('te.exeDate', 'DESC');
        }
        $qb->addOrderBy('te.exeId');

        $rows = $qb->getQuery()->getArrayResult();
        foreach ($rows as &$row) {
            $row['exdate'] = $row['exdate']->format('Y-m-d H:i:s');
            $row['exstart'] = $row['exstart']->format('Y-m-d H:i:s');
        }
        unset($row);

        return $rows;
    }

    /**
     * Among the given attempts, the ids of the ones a teacher has validated (a final qualification with an author).
     *
     * @param int[] $exeIds
     *
     * @return array<int, true> keyed by attempt id
     */
    public static function getRevisedAttemptIds(array $exeIds): array
    {
        if ([] === $exeIds) {
            return [];
        }
        $ids = Container::getEntityManager()->createQueryBuilder()
            ->select('DISTINCT IDENTITY(q.trackExercise) AS exe_id')
            ->from(TrackEAttemptQualify::class, 'q')
            ->where('q.author > 0')
            ->andWhere('q.final = true')
            ->andWhere('IDENTITY(q.trackExercise) IN (:ids)')
            ->setParameter('ids', array_map('intval', $exeIds))
            ->getQuery()
            ->getSingleColumnResult();

        return array_fill_keys(array_map('intval', $ids), true);
    }
}
