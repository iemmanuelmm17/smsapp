<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

use PDO;
use RuntimeException;
use SmsApp\Support\HttpException;
use Throwable;

/** Fixture-only shared archive actions. Not routed and never calls the provider. */
final class SharedArchiveBulkActions
{
    private const MAX_SELECTION = 100;
    private readonly SharedArchiveReader $reader;

    public function __construct(private readonly PDO $pdo)
    {
        $this->reader = new SharedArchiveReader($pdo);
    }

    /** @param list<int> $conversationIds @return int Number of distinct conversations updated. */
    public function setReadStatus(int $actorId, array $conversationIds, bool $unread): int
    {
        return $this->apply($actorId, $conversationIds,
            fn (int $id) => $this->reader->setReadStatus($actorId, $id, $unread));
    }

    /** @param list<int> $conversationIds @return int Number of distinct conversations updated. */
    public function moveToFolder(int $actorId, array $conversationIds, string $folder): int
    {
        if (!in_array($folder, ['inbox', 'spam', 'deleted'], true)) {
            throw new HttpException(422, 'invalid_inbox_action', 'Choose a valid conversation action.');
        }
        return $this->apply($actorId, $conversationIds,
            fn (int $id) => $this->reader->moveToFolder($actorId, $id, $folder));
    }

    /** @param list<int> $conversationIds */
    private function apply(int $actorId, array $conversationIds, callable $action): int
    {
        if ($actorId < 1 || !array_is_list($conversationIds) || $conversationIds === [] || count($conversationIds) > self::MAX_SELECTION) {
            throw new HttpException(422, 'invalid_conversation_selection', 'Choose between 1 and 100 valid conversations.');
        }
        $unique = [];
        foreach ($conversationIds as $id) {
            if (!is_int($id) || $id < 1) {
                throw new HttpException(422, 'invalid_conversation_selection', 'Choose between 1 and 100 valid conversations.');
            }
            $unique[$id] = true;
        }
        $owns = !$this->pdo->inTransaction();
        $savepoint = null;
        if ($owns) {
            $this->pdo->beginTransaction();
        } else {
            // Isolate failures without rolling back unrelated caller changes.
            $savepoint = 'archive_bulk_' . bin2hex(random_bytes(8));
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            foreach (array_keys($unique) as $id) {
                // The reader rechecks active user, membership, assignment,
                // number ambiguity and deletion inside this transaction.
                $action($id);
            }
            if ($owns) {
                $this->pdo->commit();
            } else {
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return count($unique);
        } catch (Throwable $exception) {
            if ($owns) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            } else {
                try {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
                } catch (Throwable $rollbackError) {
                    // SQLite may have aborted the entire outer transaction.
                    // The caller must discard it rather than assume isolation.
                    throw new RuntimeException('Bulk action savepoint rollback failed; discard the caller transaction.', 0, $exception);
                }
            }
            throw $exception;
        }
    }
}
