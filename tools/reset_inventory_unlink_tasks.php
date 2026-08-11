<?php
/**
 * เคลียร์ listing + lead ของ user แล้วตัดการเชื่อม task ↔ lead/listing
 * ไม่ลบ tasks (เก็บไว้ให้เคลียร์ทีหลัง)
 *
 * Usage: php tools/reset_inventory_unlink_tasks.php [user_id]
 */
require_once dirname(__DIR__) . '/config.php';

$userId = (int)($argv[1] ?? 8);
if ($userId <= 0) {
    fwrite(STDERR, "Usage: php tools/reset_inventory_unlink_tasks.php <user_id>\n");
    exit(1);
}

$stmt = $conn->prepare('SELECT id, user_name FROM users WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$user) {
    fwrite(STDERR, "user_id=$userId not found\n");
    exit(1);
}

function count_sql(mysqli $conn, string $sql, int $userId): int {
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $c = (int)$stmt->get_result()->fetch_assoc()['c'];
    $stmt->close();
    return $c;
}

$before = [
    'owners' => count_sql($conn, 'SELECT COUNT(*) c FROM owners WHERE user_id = ?', $userId),
    'leads' => count_sql($conn, 'SELECT COUNT(*) c FROM leads WHERE user_id = ?', $userId),
    'tasks' => count_sql($conn, 'SELECT COUNT(*) c FROM tasks WHERE user_id = ?', $userId),
    'linked_tasks' => count_sql(
        $conn,
        "SELECT COUNT(*) c FROM tasks WHERE user_id = ? AND (
            (lead_code IS NOT NULL AND lead_code != '') OR (owner_code IS NOT NULL AND owner_code != '')
         )",
        $userId
    ),
];

echo "=== Reset inventory: {$user['user_name']} (user_id=$userId) ===\n";
echo "Before: owners={$before['owners']} leads={$before['leads']} tasks={$before['tasks']} linked_tasks={$before['linked_tasks']}\n";

$conn->begin_transaction();
try {
    // ตัดการเชื่อม task ↔ lead/listing ก่อน (ไม่ลบ task)
    $stmt = $conn->prepare(
        "UPDATE tasks
         SET lead_code = NULL, owner_code = NULL
         WHERE user_id = ?
           AND (
             (lead_code IS NOT NULL AND lead_code != '')
             OR (owner_code IS NOT NULL AND owner_code != '')
           )"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $tasksUnlinked = $stmt->affected_rows;
    $stmt->close();

    // lead related (ถ้าไม่มี FK cascade ก็ลบตรง)
    foreach (['lead_stage_events', 'lead_status_logs'] as $table) {
        $exists = $conn->query("SHOW TABLES LIKE '$table'");
        if ($exists && $exists->num_rows > 0) {
            $stmt = $conn->prepare("DELETE FROM `$table` WHERE user_id = ?");
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $stmt->close();
        }
    }

    $stmt = $conn->prepare('DELETE FROM leads WHERE user_id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $leadsDel = $stmt->affected_rows;
    $stmt->close();

    // owners — child tables มี ON DELETE CASCADE
    $stmt = $conn->prepare('DELETE FROM owners WHERE user_id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $ownersDel = $stmt->affected_rows;
    $stmt->close();

    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    fwrite(STDERR, 'FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}

$after = [
    'owners' => count_sql($conn, 'SELECT COUNT(*) c FROM owners WHERE user_id = ?', $userId),
    'leads' => count_sql($conn, 'SELECT COUNT(*) c FROM leads WHERE user_id = ?', $userId),
    'tasks' => count_sql($conn, 'SELECT COUNT(*) c FROM tasks WHERE user_id = ?', $userId),
    'linked_tasks' => count_sql(
        $conn,
        "SELECT COUNT(*) c FROM tasks WHERE user_id = ? AND (
            (lead_code IS NOT NULL AND lead_code != '') OR (owner_code IS NOT NULL AND owner_code != '')
         )",
        $userId
    ),
];

echo "Done: owners_deleted=$ownersDel leads_deleted=$leadsDel tasks_unlinked=$tasksUnlinked\n";
echo "After:  owners={$after['owners']} leads={$after['leads']} tasks={$after['tasks']} linked_tasks={$after['linked_tasks']}\n";
echo "OK — พร้อมยัด listing ใหม่ได้ (lead ค่อยใส่ทีหลัง / tasks ยังอยู่ แค่ตัดลิงก์แล้ว)\n";
