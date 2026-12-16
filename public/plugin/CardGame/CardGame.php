<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Helpers\PluginSchemaHelper;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;

/**
 * CardGame plugin service class.
 */
class CardGame extends Plugin
{
    public const TOTAL_PARTS = 15;
    public const TABLE = 'plugin_card_game';

    /**
     * CardGame constructor.
     */
    protected function __construct()
    {
        parent::__construct(
            '2.1.0',
            'Damien Renou / C2 adaptation'
        );
    }

    public static function create()
    {
        static $result = null;

        return $result ?: $result = new self();
    }

    public function install()
    {
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();

        $table = new Table(self::TABLE);
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('user_id', Types::INTEGER);
        $table->addColumn('pan', Types::INTEGER, ['default' => 1]);
        $table->addColumn('access_date', Types::DATE_MUTABLE, ['notnull' => false, 'default' => null]);
        $table->addColumn('parts', Types::TEXT, ['length' => 65535]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['user_id'], 'idx_card_game_user_id');
        $table->addIndex(['access_date'], 'idx_card_game_access_date');
        $table->addOption('engine', 'InnoDB');
        $table->addOption('charset', 'utf8mb4');

        if (!$schemaManager->tablesExist([self::TABLE])) {
            PluginSchemaHelper::createTable(Database::getManager()->getConnection(), $table);

            return;
        }

        // A table of an older install: bring its columns to the current definitions.
        try {
            PluginSchemaHelper::alterTable(Database::getManager()->getConnection(), $schemaManager->createComparator()->compareTables(
                $schemaManager->introspectTable(self::TABLE),
                $table
            ));
        } catch (Exception $exception) {
            // Ignore migration errors to keep install idempotent.
        }
    }

    public function uninstall()
    {
        $schemaManager = Database::getManager()->getConnection()->createSchemaManager();
        if ($schemaManager->tablesExist([self::TABLE])) {
            $schemaManager->dropTable(self::TABLE);
        }
    }

    public function getOrCreateProgress(int $userId): array
    {
        $userId = (int) $userId;
        $connection = Database::getManager()->getConnection();
        $row = $this->fetchProgressRow($userId);

        if (!$row) {
            $yesterday = date('Y-m-d', strtotime('-1 day'));
            $connection->createQueryBuilder()
                ->insert('plugin_card_game')
                ->values([
                    'user_id' => ':userId',
                    'pan' => '1',
                    'access_date' => ':accessDate',
                    'parts' => ':parts',
                ])
                ->setParameter('userId', $userId)
                ->setParameter('accessDate', $yesterday)
                ->setParameter('parts', '')
                ->executeStatement();
            $row = $this->fetchProgressRow($userId);
        }

        $pan = max(1, (int) ($row['pan'] ?? 1));
        $accessDate = $row['access_date'] ?? null;
        $parts = self::parseParts((string) ($row['parts'] ?? ''));
        $serializedParts = self::serializeParts($parts);

        if ($serializedParts !== (string) ($row['parts'] ?? '')) {
            $this->updateUserState($userId, $pan, $accessDate, $serializedParts);
        }

        return [
            'id' => (int) ($row['id'] ?? 0),
            'user_id' => $userId,
            'pan' => $pan,
            'access_date' => $accessDate,
            'parts' => $parts,
        ];
    }

    public function canPlayToday(array $progress): bool
    {
        return ($progress['access_date'] ?? null) !== $this->getTodayDate();
    }

    public function revealPart(int $userId, int $part): array
    {
        $userId = (int) $userId;
        $part = max(1, min(self::TOTAL_PARTS, $part));
        $today = $this->getTodayDate();
        $progress = $this->getOrCreateProgress($userId);

        if (!$this->canPlayToday($progress)) {
            return [
                'success' => false,
                'alreadyPlayed' => true,
                'duplicatePart' => false,
                'completedPan' => false,
                'canPlayToday' => false,
                'pan' => (int) $progress['pan'],
                'parts' => $progress['parts'],
            ];
        }

        $parts = $progress['parts'];
        $pan = (int) $progress['pan'];

        if (in_array($part, $parts, true)) {
            $this->updateUserState($userId, $pan, $today, self::serializeParts($parts));

            return [
                'success' => false,
                'alreadyPlayed' => false,
                'duplicatePart' => true,
                'completedPan' => false,
                'canPlayToday' => false,
                'pan' => $pan,
                'parts' => $parts,
            ];
        }

        $parts[] = $part;
        sort($parts, SORT_NUMERIC);
        $completedPan = count($parts) >= self::TOTAL_PARTS;

        if ($completedPan) {
            $pan++;
            $parts = [];
        }

        $this->updateUserState($userId, $pan, $today, self::serializeParts($parts));

        return [
            'success' => true,
            'alreadyPlayed' => false,
            'duplicatePart' => false,
            'completedPan' => $completedPan,
            'canPlayToday' => false,
            'pan' => $pan,
            'parts' => $parts,
            'revealedPart' => $part,
        ];
    }

    public function markLoss(int $userId): array
    {
        $userId = (int) $userId;
        $today = $this->getTodayDate();
        $progress = $this->getOrCreateProgress($userId);

        if (!$this->canPlayToday($progress)) {
            return [
                'success' => false,
                'alreadyPlayed' => true,
                'duplicatePart' => false,
                'completedPan' => false,
                'canPlayToday' => false,
                'pan' => (int) $progress['pan'],
                'parts' => $progress['parts'],
            ];
        }

        $this->updateUserState(
            $userId,
            (int) $progress['pan'],
            $today,
            self::serializeParts($progress['parts'])
        );

        return [
            'success' => true,
            'alreadyPlayed' => false,
            'duplicatePart' => true,
            'completedPan' => false,
            'canPlayToday' => false,
            'pan' => (int) $progress['pan'],
            'parts' => $progress['parts'],
        ];
    }

    public function getDisplayPan(int $pan): int
    {
        return max(1, min(4, $pan));
    }

    public static function parseParts(string $parts): array
    {
        if ('' === trim($parts)) {
            return [];
        }

        preg_match_all('/(?:^|[^0-9])(1[0-5]|[1-9])(?=[^0-9]|$)/', $parts, $matches);
        $numbers = array_map('intval', $matches[1] ?? []);
        $numbers = array_values(array_unique(array_filter($numbers, static function ($value) {
            return $value >= 1 && $value <= self::TOTAL_PARTS;
        })));
        sort($numbers, SORT_NUMERIC);

        return $numbers;
    }

    public static function serializeParts(array $parts): string
    {
        $parts = array_values(array_unique(array_map('intval', $parts)));
        $parts = array_values(array_filter($parts, static function ($value) {
            return $value >= 1 && $value <= self::TOTAL_PARTS;
        }));
        sort($parts, SORT_NUMERIC);

        return implode(',', $parts);
    }

    private function updateUserState(int $userId, int $pan, ?string $accessDate, string $parts): void
    {
        $userId = (int) $userId;
        $pan = max(1, (int) $pan);

        Database::getManager()->getConnection()->createQueryBuilder()
            ->update('plugin_card_game')
            ->set('pan', ':pan')
            ->set('access_date', ':accessDate')
            ->set('parts', ':parts')
            ->where('user_id = :userId')
            ->setParameter('pan', $pan)
            ->setParameter('accessDate', $accessDate)
            ->setParameter('parts', $parts)
            ->setParameter('userId', $userId)
            ->executeStatement();
    }

    /**
     * @return array<string, mixed>|false
     */
    private function fetchProgressRow(int $userId): array|false
    {
        $qb = Database::getManager()->getConnection()->createQueryBuilder();

        return $qb
            ->select('id', 'user_id', 'pan', 'access_date', 'parts')
            ->from('plugin_card_game')
            ->where('user_id = :userId')
            ->orderBy('id', 'DESC')
            ->setMaxResults(1)
            ->setParameter('userId', $userId)
            ->executeQuery()
            ->fetchAssociative();
    }

    private function getTodayDate(): string
    {
        return date('Y-m-d');
    }
}
