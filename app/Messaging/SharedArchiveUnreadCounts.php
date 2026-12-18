<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use SmsApp\Support\HttpException;
use Throwable;

/** Fixture-only aggregate; not a live notification count or a route. */
final class SharedArchiveUnreadCounts
{
    private const MAX_CONVERSATIONS = 1000;
    private readonly SharedArchiveDirectory $directory;

    public function __construct(private readonly PDO $pdo)
    {
        $this->directory = new SharedArchiveDirectory($pdo);
    }

    /**
     * Count currently accessible unread conversations per system folder in one
     * read transaction. This is not a message count. The directory may refuse
     * the scan; no partial counts are returned if any limit is exceeded.
     * @return array{inbox:int,spam:int,deleted:int}
     */
    public function counts(int $actorId, ?int $numberId = null): array
    {
        $owns = !$this->pdo->inTransaction();
        if ($owns) $this->pdo->beginTransaction();
        try {
            $result = ['inbox'=>0, 'spam'=>0, 'deleted'=>0];
            $total = 0;
            foreach (array_keys($result) as $folder) {
                $cursor = null;
                do {
                    $page = $this->directory->page($actorId, $folder, 'unread', $numberId, $cursor, 50);
                    $count = count($page['sessions']);
                    $total += $count;
                    if ($total > self::MAX_CONVERSATIONS) {
                        throw new HttpException(503, 'shared_unread_count_limit', 'Unread counts cannot be safely calculated yet.');
                    }
                    $result[$folder] += $count;
                    $cursor = $page['next_cursor'];
                } while ($page['has_more']);
            }
            if ($owns) $this->pdo->commit();
            return $result;
        } catch (Throwable $exception) {
            if ($owns && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }
}
