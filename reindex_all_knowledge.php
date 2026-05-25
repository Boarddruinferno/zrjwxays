<?php
/**
 * reindex_all_knowledge.php — Retroactive cleanup & re-embedding utility.
 *
 * Passes ALL existing ai_knowledge_base entries through the new
 * DocumentCleaner pipeline and performs a clean upsert to Qdrant,
 * replacing corrupted/XML-polluted vectors with clean ones.
 *
 * Usage:
 *   php reindex_all_knowledge.php [--dry-run] [--user-id=N] [--category=X] [--batch-size=N]
 *
 * Options:
 *   --dry-run       Show what would be changed without writing to DB/Qdrant
 *   --user-id=N     Only reindex entries for a specific user
 *   --category=X    Only reindex entries for a specific category
 *   --batch-size=N  Process N entries per batch (default: 50)
 */

require_once __DIR__ . '/panel/config.php';

use BotSecrets\Services\DocumentCleaner;

// --- Parse CLI arguments ---
$dryRun    = in_array('--dry-run', $argv ?? []);
$batchSize = 50;
$filterUserId   = null;
$filterCategory = null;

foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--user-id=')) {
        $filterUserId = (int)substr($arg, 10);
    }
    if (str_starts_with($arg, '--category=')) {
        $filterCategory = substr($arg, 11);
    }
    if (str_starts_with($arg, '--batch-size=')) {
        $batchSize = max(1, (int)substr($arg, 13));
    }
}

echo "=== REINDEX ALL KNOWLEDGE BASE ===\n";
echo "Mode: " . ($dryRun ? "DRY RUN (no changes)" : "LIVE") . "\n";
if ($filterUserId)   echo "Filter: user_id=$filterUserId\n";
if ($filterCategory) echo "Filter: category=$filterCategory\n";
echo "Batch size: $batchSize\n\n";

$cleaner = new DocumentCleaner();

// Ensure Qdrant collection exists
if (!$dryRun && function_exists('ensureQdrantCollection')) {
    ensureQdrantCollection();
}

// --- Count total entries ---
$where  = [];
$params = [];
if ($filterUserId) {
    $where[]  = 'user_id = ?';
    $params[] = $filterUserId;
}
if ($filterCategory) {
    $where[]  = 'category = ?';
    $params[] = $filterCategory;
}
$whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

$countStmt = $pdo->prepare("SELECT COUNT(*) as total FROM ai_knowledge_base $whereSql");
$countStmt->execute($params);
$total = (int)$countStmt->fetch()['total'];
echo "Total entries to process: $total\n\n";

if ($total === 0) {
    echo "Nothing to reindex. Exiting.\n";
    exit(0);
}

// --- Process in batches ---
$processed  = 0;
$cleaned    = 0;
$unchanged  = 0;
$embedded   = 0;
$errors     = 0;
$offset     = 0;

$stmtUpdate = $pdo->prepare(
    "UPDATE ai_knowledge_base SET content = ? WHERE id = ?"
);

while ($offset < $total) {
    $fetchParams = $params;
    $fetchParams[] = $batchSize;
    $fetchParams[] = $offset;

    $stmt = $pdo->prepare(
        "SELECT id, user_id, category, content, source
         FROM ai_knowledge_base $whereSql
         ORDER BY id ASC LIMIT ? OFFSET ?"
    );
    $stmt->execute($fetchParams);
    $rows = $stmt->fetchAll();

    if (empty($rows)) break;

    foreach ($rows as $row) {
        $processed++;
        $id       = (int)$row['id'];
        $userId   = (int)$row['user_id'];
        $category = $row['category'];
        $original = $row['content'];
        $source   = $row['source'] ?? '';

        // Detect source type from file extension
        $sourceType = 'txt';
        $ext = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        if (in_array($ext, ['pdf', 'docx'])) {
            $sourceType = $ext;
        }

        // Run through the cleaning pipeline
        $cleanedContent = $cleaner->clean($original, $sourceType);
        $quality = $cleaner->assessQuality($cleanedContent);

        $changed = ($cleanedContent !== $original);

        if ($changed) {
            $cleaned++;
            $oldLen = mb_strlen($original);
            $newLen = mb_strlen($cleanedContent);
            $diff   = $oldLen - $newLen;

            if (!$dryRun) {
                // Update the content in MySQL
                $stmtUpdate->execute([$cleanedContent, $id]);
            }

            echo sprintf(
                "  [%d/%d] ID=%d cleaned: %d → %d chars (-%d), quality=%.2f %s\n",
                $processed, $total, $id, $oldLen, $newLen, $diff, $quality,
                $dryRun ? '[DRY RUN]' : '[UPDATED]'
            );
        } else {
            $unchanged++;
        }

        // Re-embed in Qdrant (whether content changed or not, to ensure clean vectors)
        if (!$dryRun && function_exists('getEmbedding') && function_exists('upsertQdrantPoint')) {
            $textForEmbedding = $changed ? $cleanedContent : $original;
            if (mb_strlen($textForEmbedding) >= 10) {
                $vector = getEmbedding($textForEmbedding);
                if ($vector !== null) {
                    $pointId = 'kb_' . $id;
                    $ok = upsertQdrantPoint($pointId, $vector, [
                        'user_id'  => $userId,
                        'category' => $category,
                        'text'     => $textForEmbedding,
                        'source'   => $source,
                        'type'     => 'knowledge_base',
                        'kb_id'    => $id,
                    ]);
                    if ($ok) {
                        $embedded++;
                    } else {
                        $errors++;
                        echo "  WARNING: Qdrant upsert failed for ID=$id\n";
                    }
                }
            }
        }

        // Progress indicator every 100 entries
        if ($processed % 100 === 0) {
            echo "  Progress: $processed / $total\n";
        }
    }

    $offset += $batchSize;
}

echo "\n=== REINDEX COMPLETE ===\n";
echo "Processed:  $processed\n";
echo "Cleaned:    $cleaned (content changed)\n";
echo "Unchanged:  $unchanged\n";
if (!$dryRun) {
    echo "Embedded:   $embedded (Qdrant vectors updated)\n";
    echo "Errors:     $errors\n";
}
if ($dryRun) {
    echo "\nThis was a DRY RUN. No changes were made.\n";
    echo "Run without --dry-run to apply changes.\n";
}
