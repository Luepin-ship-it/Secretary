<?php
require dirname(__DIR__) . '/config.php';
$uid = (int)($argv[1] ?? 8);
$before = (int)$conn->query("SELECT COUNT(*) c FROM tasks WHERE user_id = $uid")->fetch_assoc()['c'];
$stmt = $conn->prepare('DELETE FROM tasks WHERE user_id = ?');
$stmt->bind_param('i', $uid);
$stmt->execute();
echo "Deleted tasks={$stmt->affected_rows} (before=$before)\n";
$after = (int)$conn->query("SELECT COUNT(*) c FROM tasks WHERE user_id = $uid")->fetch_assoc()['c'];
echo "After=$after\n";
