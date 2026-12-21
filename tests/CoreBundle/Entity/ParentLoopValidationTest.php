<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Entity;

use Chamilo\CoreBundle\Entity\SocialPost;
use Chamilo\CourseBundle\Entity\CBlogComment;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * A post, or a blog comment, that is its own ancestor would make the deletion of a thread, and any walk up to its
 * root, never end. The entities refuse such a parent when they are validated, so a write through the API is refused.
 */
class ParentLoopValidationTest extends TestCase
{
    public function testASocialPostCannotBeItsOwnParentNorTheParentOfItsAncestor(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        $root = new SocialPost();
        $child = (new SocialPost())->setParent($root);
        $grandchild = (new SocialPost())->setParent($child);

        $this->assertCount(0, $validator->validateProperty($grandchild, 'parent'), 'A chain that ends at a root is valid.');
        $this->assertCount(0, $this->violations($validator, $grandchild));

        $root->setParent($grandchild);
        $this->assertCount(1, $this->violations($validator, $root), 'The root under its own grandchild is a loop.');

        $self = new SocialPost();
        $self->setParent($self);
        $this->assertCount(1, $this->violations($validator, $self), 'A post is not its own parent.');
    }

    public function testABlogCommentCannotBeItsOwnParentNorTheParentOfItsAncestor(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        $first = new CBlogComment();
        $reply = (new CBlogComment())->setParentComment($first);
        $this->assertCount(0, $this->violations($validator, $reply));

        $first->setParentComment($reply);
        $this->assertCount(1, $this->violations($validator, $first), 'The first comment under its own reply is a loop.');

        $self = new CBlogComment();
        $self->setParentComment($self);
        $this->assertCount(1, $this->violations($validator, $self), 'A comment is not its own parent.');
    }

    private function violations(ValidatorInterface $validator, object $entity): array
    {
        $messages = [];
        foreach ($validator->validate($entity) as $violation) {
            if (str_contains((string) $violation->getMessage(), 'own parent')) {
                $messages[] = $violation;
            }
        }

        return $messages;
    }
}
