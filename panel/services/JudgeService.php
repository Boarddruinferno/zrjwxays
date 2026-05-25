<?php

namespace BotSecrets\Services;

/**
 * JudgeService — Backend for the admin moderation ("Judge") UI.
 *
 * Provides CRUD operations for pending_memory entries:
 * listing, approving, rejecting, editing, and bulk operations.
 *
 * On approval, the entry is:
 *   1. Cleaned via DocumentCleaner
 *   2. Embedded via getEmbedding()
 *   3. Stored in Qdrant
 *   4. Moved to ai_memory (active knowledge)
 */
class JudgeService
{
    private \PDO $pdo;
    private DocumentCleaner $cleaner;

    public function __construct(\PDO $pdo)
    {
        $this->pdo     = $pdo;
        $this->cleaner = new DocumentCleaner();
    }

    /**
     * List pending memory entries with pagination and optional filters.
     */
    public function listEntries(
        ?int    $userId   = null,
        ?string $category = null,
        ?string $status   = null,
        int     $page     = 1,
        int     $perPage  = 20
    ): array {
        $where  = [];
        $params = [];

        if ($userId !== null) {
            $where[]  = 'pm.user_id = ?';
            $params[] = $userId;
        }
        if ($category !== null && $category !== '') {
            $where[]  = 'pm.category = ?';
            $params[] = $category;
        }
        if ($status !== null && $status !== '') {
            $where[]  = 'pm.status = ?';
            $params[] = $status;
        }

        $whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
        $offset   = max(0, ($page - 1) * $perPage);

        // Total count
        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*) as total FROM pending_memory pm $whereSql"
        );
        $countStmt->execute($params);
        $total = (int)$countStmt->fetch()['total'];

        // Paginated results
        $sql = "SELECT pm.*, u.username as owner_name
                FROM pending_memory pm
                LEFT JOIN users u ON u.id = pm.user_id
                $whereSql
                ORDER BY pm.created_at DESC
                LIMIT ? OFFSET ?";
        $params[] = $perPage;
        $params[] = $offset;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        return [
            'items'    => $rows,
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
            'pages'    => (int)ceil($total / $perPage),
        ];
    }

    /**
     * Get a single pending memory entry by ID with full context.
     */
    public function getEntry(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT pm.*, u.username as owner_name
             FROM pending_memory pm
             LEFT JOIN users u ON u.id = pm.user_id
             WHERE pm.id = ?"
        );
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Approve a pending memory entry.
     * Optionally use an edited answer. Cleans text, embeds, and stores in Qdrant.
     */
    public function approve(int $id, string $reviewerName, ?string $editedAnswer = null): array
    {
        $entry = $this->getEntry($id);
        if (!$entry) {
            return ['status' => 'error', 'message' => 'Entry not found'];
        }
        if ($entry['status'] !== 'pending') {
            return ['status' => 'error', 'message' => 'Entry already processed (status: ' . $entry['status'] . ')'];
        }

        $userId   = (int)$entry['user_id'];
        $category = $entry['category'];
        $question = $entry['question'];
        $answer   = ($editedAnswer !== null && trim($editedAnswer) !== '')
                    ? $editedAnswer
                    : $entry['answer'];

        // Clean the text before embedding
        $cleanedText = $this->cleaner->clean("Q: $question\nA: $answer", 'txt');

        try {
            $this->pdo->beginTransaction();

            // Move to active memory
            $this->pdo->prepare(
                "INSERT INTO ai_memory (user_id, category, question, answer) VALUES (?, ?, ?, ?)"
            )->execute([$userId, $category, $question, $answer]);

            // Update pending_memory status
            $this->pdo->prepare(
                "UPDATE pending_memory
                 SET status = 'approved',
                     judge_comment = 'Approved by admin',
                     edited_answer = ?,
                     cleaned_text = ?,
                     reviewed_by = ?,
                     reviewed_at = NOW()
                 WHERE id = ?"
            )->execute([$editedAnswer, $cleanedText, $reviewerName, $id]);

            $this->pdo->commit();
        } catch (\PDOException $e) {
            $this->pdo->rollBack();
            return ['status' => 'error', 'message' => 'DB error: ' . $e->getMessage()];
        }

        // Embed and store in Qdrant
        $qdrantOk = false;
        if (function_exists('getEmbedding') && function_exists('upsertQdrantPoint')) {
            $vector = getEmbedding($cleanedText);
            if ($vector !== null) {
                $pointId = 'mem_' . $id;
                $qdrantOk = upsertQdrantPoint($pointId, $vector, [
                    'user_id'  => $userId,
                    'category' => $category,
                    'text'     => $cleanedText,
                    'type'     => 'approved_memory',
                    'pm_id'    => $id,
                ]);
                if ($qdrantOk) {
                    $this->pdo->prepare(
                        "INSERT INTO qdrant_sync_log (pending_memory_id, qdrant_point_id, user_id, category) VALUES (?, ?, ?, ?)"
                    )->execute([$id, $pointId, $userId, $category]);
                }
            }
        }

        return [
            'status'  => 'success',
            'message' => 'Entry approved' . ($qdrantOk ? ' and embedded in Qdrant' : ''),
            'qdrant'  => $qdrantOk,
        ];
    }

    /**
     * Reject a pending memory entry.
     */
    public function reject(int $id, string $reviewerName, string $reason = ''): array
    {
        $entry = $this->getEntry($id);
        if (!$entry) {
            return ['status' => 'error', 'message' => 'Entry not found'];
        }
        if ($entry['status'] !== 'pending') {
            return ['status' => 'error', 'message' => 'Entry already processed'];
        }

        $this->pdo->prepare(
            "UPDATE pending_memory
             SET status = 'rejected',
                 judge_comment = ?,
                 reviewed_by = ?,
                 reviewed_at = NOW()
             WHERE id = ?"
        )->execute([$reason ?: 'Rejected by admin', $reviewerName, $id]);

        return ['status' => 'success', 'message' => 'Entry rejected'];
    }

    /**
     * Bulk approve multiple entries.
     */
    public function bulkApprove(array $ids, string $reviewerName): array
    {
        $results = ['approved' => 0, 'errors' => 0, 'details' => []];
        foreach ($ids as $id) {
            $result = $this->approve((int)$id, $reviewerName);
            if ($result['status'] === 'success') {
                $results['approved']++;
            } else {
                $results['errors']++;
                $results['details'][] = "ID $id: " . $result['message'];
            }
        }
        return $results;
    }

    /**
     * Bulk reject multiple entries.
     */
    public function bulkReject(array $ids, string $reviewerName, string $reason = ''): array
    {
        $results = ['rejected' => 0, 'errors' => 0, 'details' => []];
        foreach ($ids as $id) {
            $result = $this->reject((int)$id, $reviewerName, $reason);
            if ($result['status'] === 'success') {
                $results['rejected']++;
            } else {
                $results['errors']++;
                $results['details'][] = "ID $id: " . $result['message'];
            }
        }
        return $results;
    }

    /**
     * Get summary statistics for the judge dashboard.
     */
    public function getStats(?int $userId = null): array
    {
        $where  = $userId !== null ? 'WHERE user_id = ?' : '';
        $params = $userId !== null ? [$userId] : [];

        $stmt = $this->pdo->prepare(
            "SELECT status, COUNT(*) as cnt FROM pending_memory $where GROUP BY status"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $stats = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'total' => 0];
        foreach ($rows as $row) {
            $stats[$row['status']] = (int)$row['cnt'];
            $stats['total'] += (int)$row['cnt'];
        }
        return $stats;
    }
}
