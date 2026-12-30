<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use learnpath;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The small queries of the learnpath class: the status of an item view, the document title/comment update of
 * create_document(), and the final item lookup, title and ref writes of getFinalItemForm().
 */
final class W25LearnpathQueriesTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $lpA;
    private int $lpB;
    private int $itemA1;
    private int $itemA2;
    private int $itemB1;
    private int $viewA1;
    private int $viewB1;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());

        $conn = $this->getEntityManager()->getConnection();
        $this->lpA = $this->lp($conn, 'w25 lp a');
        $this->lpB = $this->lp($conn, 'w25 lp b');
        $this->itemA1 = $this->item($conn, $this->lpA, 'final', 'Final one');
        $this->itemA2 = $this->item($conn, $this->lpA, 'final', 'Final two');
        $this->item($conn, $this->lpA, 'document', 'Doc');
        $this->itemB1 = $this->item($conn, $this->lpB, 'final', 'Final b');
        $user = (int) $this->createUser('w25lp-u')->getId();
        $viewIdA = $this->lpView($conn, $this->lpA, $user);
        $viewIdB = $this->lpView($conn, $this->lpB, $user);
        $this->viewA1 = $this->itemView($conn, $this->itemA1, $viewIdA, 'completed');
        $this->viewB1 = $this->itemView($conn, $this->itemB1, $viewIdB, 'incomplete');
    }

    private function lp($conn, string $title): int
    {
        $conn->insert('c_lp', [
            'lp_type' => 1, 'title' => $title, 'path' => '', 'force_commit' => 0, 'default_view_mod' => 'embedded',
            'default_encoding' => 'UTF-8', 'content_maker' => '', 'content_local' => 'local', 'content_license' => '',
            'prevent_reinit' => 0, 'js_lib' => '', 'debug' => 0, 'theme' => '', 'author' => '', 'prerequisite' => 0,
            'hide_toc_frame' => 0, 'seriousgame_mode' => 0, 'use_max_score' => 0, 'autolaunch' => 0, 'max_attempts' => 0,
            'subscribe_users' => 0, 'created_on' => '2020-01-01 00:00:00', 'modified_on' => '2020-01-01 00:00:00',
            'accumulate_scorm_time' => 0, 'accumulate_work_time' => 0, 'next_lp_id' => 0, 'subscribe_user_by_date' => 0,
            'auto_forward_video' => 0,
        ]);

        return (int) $conn->lastInsertId();
    }

    private function item($conn, int $lp, string $type, string $title): int
    {
        $conn->insert('c_lp_item', [
            'lp_id' => $lp, 'title' => $title, 'item_type' => $type, 'ref' => 'orig', 'path' => '', 'min_score' => 0,
            'display_order' => 1, 'launch_data' => '', 'lvl' => 0,
        ]);

        return (int) $conn->lastInsertId();
    }

    private function lpView($conn, int $lp, int $user): int
    {
        $conn->insert('c_lp_view', ['lp_id' => $lp, 'user_id' => $user, 'view_count' => 1, 'last_item' => 0]);

        return (int) $conn->lastInsertId();
    }

    private function itemView($conn, int $item, int $view, string $status): int
    {
        $conn->insert('c_lp_item_view', ['lp_item_id' => $item, 'lp_view_id' => $view, 'view_count' => 1, 'start_time' => 0, 'total_time' => 0, 'score' => 0, 'status' => $status]);

        return (int) $conn->lastInsertId();
    }

    private function document(string $title, ?string $comment): int
    {
        $conn = $this->getEntityManager()->getConnection();
        $conn->insert('c_document', ['title' => $title, 'comment' => $comment, 'filetype' => 'file', 'readonly' => 0, 'template' => 0]);

        return (int) $conn->lastInsertId();
    }

    private function docRow(int $id): array
    {
        return $this->getEntityManager()->getConnection()->fetchAssociative('SELECT title, comment FROM c_document WHERE iid = ?', [$id]);
    }

    private function itemRow(int $id): array
    {
        return $this->getEntityManager()->getConnection()->fetchAssociative('SELECT title, ref, item_type, lp_id FROM c_lp_item WHERE iid = ?', [$id]);
    }

    public function testItemViewRowIsReturnedOnlyWhenTheViewBelongsToTheItem(): void
    {
        self::assertSame(['status' => 'completed'], learnpath::getItemViewRow($this->viewA1, $this->itemA1));
        self::assertSame(['status' => 'incomplete'], learnpath::getItemViewRow($this->viewB1, $this->itemB1));
        // The view of another item, an unknown view or item: nothing.
        self::assertSame([], learnpath::getItemViewRow($this->viewA1, $this->itemB1));
        self::assertSame([], learnpath::getItemViewRow($this->viewB1, $this->itemA1));
        self::assertSame([], learnpath::getItemViewRow($this->viewA1 + 1000000, $this->itemA1));
        self::assertSame([], learnpath::getItemViewRow($this->viewA1, $this->itemA1 + 1000000));
    }

    public function testDocumentTitleAndCommentAreWrittenOnlyWhenNotEmpty(): void
    {
        $doc = $this->document('old title', 'old comment');
        $other = $this->document('other title', 'other comment');

        learnpath::updateDocumentTitleAndComment($doc, 'new comment', 'new title');
        self::assertSame(['title' => 'new title', 'comment' => 'new comment'], $this->docRow($doc));
        self::assertSame(['title' => 'other title', 'comment' => 'other comment'], $this->docRow($other));

        learnpath::updateDocumentTitleAndComment($doc, '', 'only title');
        self::assertSame(['title' => 'only title', 'comment' => 'new comment'], $this->docRow($doc));

        learnpath::updateDocumentTitleAndComment($doc, 'only comment', '');
        self::assertSame(['title' => 'only title', 'comment' => 'only comment'], $this->docRow($doc));

        // Nothing to write: untouched. "0" is falsy and also left untouched.
        learnpath::updateDocumentTitleAndComment($doc, '', '');
        learnpath::updateDocumentTitleAndComment($doc, '0', '0');
        self::assertSame(['title' => 'only title', 'comment' => 'only comment'], $this->docRow($doc));

        // Quotes and backslashes are stored verbatim (no injection).
        learnpath::updateDocumentTitleAndComment($doc, "it's a \\ comment' , title='x", "Tom's \"title\" ; DROP");
        self::assertSame(['title' => "Tom's \"title\" ; DROP", 'comment' => "it's a \\ comment' , title='x"], $this->docRow($doc));
        self::assertSame(['title' => 'other title', 'comment' => 'other comment'], $this->docRow($other));
    }

    public function testLastItemIidOfTypeIsTheHighestOfThatLpAndType(): void
    {
        self::assertSame($this->itemA2, learnpath::getLastItemIidOfType($this->lpA, 'final'));
        self::assertSame($this->itemB1, learnpath::getLastItemIidOfType($this->lpB, 'final'));
        self::assertSame(0, learnpath::getLastItemIidOfType($this->lpB, 'document'));
        self::assertSame(0, learnpath::getLastItemIidOfType($this->lpA, 'nothing'));
        self::assertSame(0, learnpath::getLastItemIidOfType($this->lpA + 1000000, 'final'));
        // The type is matched as a value: a quote does not break out.
        self::assertSame(0, learnpath::getLastItemIidOfType($this->lpA, "final' OR '1'='1"));
    }

    public function testTitleIsWrittenOnTheOneItem(): void
    {
        learnpath::setLpItemTitle($this->itemA1, "It's a \\ title' , ref='x");
        self::assertSame("It's a \\ title' , ref='x", $this->itemRow($this->itemA1)['title']);
        self::assertSame('orig', $this->itemRow($this->itemA1)['ref']);
        self::assertSame('Final two', $this->itemRow($this->itemA2)['title']);
        self::assertSame('Final b', $this->itemRow($this->itemB1)['title']);
    }

    public function testRefIsStoredWhenPositiveAndClearedOtherwise(): void
    {
        learnpath::setLpItemRef($this->itemA1, 42);
        self::assertSame('42', $this->itemRow($this->itemA1)['ref']);
        self::assertSame('orig', $this->itemRow($this->itemA2)['ref']);

        self::assertSame('Final one', $this->itemRow($this->itemA1)['title']);
    }

    public function testClearingTheRefStoresTheEmptyStringBecauseTheColumnIsNotNull(): void
    {
        // The old "SET ref = NULL" raised on this NOT NULL column (the page died); no ref is the empty string.
        learnpath::setLpItemRef($this->itemA1, 0);
        self::assertSame($this->rawEmpty(), $this->itemRow($this->itemA1)['ref']);
        learnpath::setLpItemRef($this->itemA2, 7);
        learnpath::setLpItemRef($this->itemA2, -3);
        self::assertSame($this->rawEmpty(), $this->itemRow($this->itemA2)['ref']);
        self::assertSame('orig', $this->itemRow($this->itemB1)['ref']);
        self::assertSame('Final one', $this->itemRow($this->itemA1)['title']);
    }
}
