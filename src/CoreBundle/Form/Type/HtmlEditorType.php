<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Form\Type;

use Chamilo\CoreBundle\Component\Editor\Tiny\TinyEditor;
use Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;

/**
 * A text with the TinyMCE editor. The submitted HTML is always cleaned.
 *
 * @template-extends AbstractType<string>
 */
class HtmlEditorType extends AbstractType
{
    public function __construct(
        private readonly TinyEditor $editor,
    ) {}

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addModelTransformer(new CallbackTransformer(
            static fn (?string $html): string => (string) $html,
            static fn (?string $html): string => (string) Security::remove_XSS((string) $html)
        ));
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $this->editor->setTextareaId($view->vars['id']);
        $view->vars['editor_script'] = $this->editor->editorReplace();
    }

    public function getParent(): string
    {
        return TextareaType::class;
    }
}
