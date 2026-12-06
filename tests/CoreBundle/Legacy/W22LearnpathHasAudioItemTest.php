<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Database;
use Doctrine\DBAL\Connection;
use learnpath;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * learnpath::hasAudioItem(): lp_view.php shows its audio player only when an item of that learning path has audio.
 */
final class W22LearnpathHasAudioItemTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/lp/lp_view.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    private function lp(string $title): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO c_lp (lp_type, title, path, force_commit, content_maker, content_license, js_lib, debug, theme,
                author, prerequisite, hide_toc_frame, seriousgame_mode, autolaunch, max_attempts, subscribe_users,
                created_on, modified_on)
             VALUES (1, ?, '', 0, '', '', '', 0, '', '', 0, 0, 0, 0, 0, 0, '2030-01-01 00:00:00', '2030-01-01 00:00:00')",
            [$title]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function item(int $lpId, ?string $audio): void
    {
        $this->conn()->executeStatement(
            "INSERT INTO c_lp_item (lp_id, title, item_type, ref, path, min_score, display_order, launch_data, audio, lvl, export_allowed)
             VALUES (?, 'i', 'document', '', '', 0, 1, '', ?, 0, 0)",
            [$lpId, $audio]
        );
    }

    public function testALearningPathWithAnAudioItemHasAudio(): void
    {
        $lp = $this->lp('w22audio-yes');
        $this->item($lp, null);
        $this->item($lp, '');
        $this->item($lp, 'song.mp3');

        $this->assertTrue(learnpath::hasAudioItem($lp));
    }

    public function testNullAndEmptyAudioMeanNoAudio(): void
    {
        $lp = $this->lp('w22audio-no');
        $this->item($lp, null);
        $this->item($lp, '');
        $this->item($lp, '0');

        $this->assertFalse(learnpath::hasAudioItem($lp));
    }

    public function testTheAudioOfAnotherLearningPathDoesNotCount(): void
    {
        $withAudio = $this->lp('w22audio-other');
        $without = $this->lp('w22audio-empty');
        $this->item($withAudio, 'song.mp3');

        $this->assertFalse(learnpath::hasAudioItem($without));
        $this->assertFalse(learnpath::hasAudioItem($without + 99999));
        $this->assertTrue(learnpath::hasAudioItem($withAudio));
    }
}
