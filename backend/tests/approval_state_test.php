<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$files = [
    $root . '/backend/public/index.php',
    $root . '/backend/public/admin.php',
];

foreach ($files as $file) {
    $source = file_get_contents($file);
    if (!is_string($source)) {
        throw new RuntimeException("Cannot read {$file}");
    }
    $checks = [
        'atomic reservation' => '/UPDATE devices SET status = "provisioning", updated_at = \\? WHERE id = \\? AND status = "pending"/s',
        'approval finalization' => '/SET status = "approved", config_json = \\?, wg_client_id = \\?, updated_at = \\?\\s+WHERE id = \\? AND status = "provisioning"/s',
        'failure rollback' => '/UPDATE devices SET status = "pending", updated_at = \\? WHERE id = \\? AND status = "provisioning"/s',
    ];
    foreach ($checks as $label => $pattern) {
        if (!preg_match($pattern, $source)) {
            throw new RuntimeException("Missing {$label} transition in {$file}");
        }
    }
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE devices (id TEXT PRIMARY KEY, status TEXT NOT NULL)');
$db->exec("INSERT INTO devices (id, status) VALUES ('device-1', 'pending')");

$reserve = $db->prepare('UPDATE devices SET status = "provisioning" WHERE id = ? AND status = "pending"');
$reserve->execute(['device-1']);
if ($reserve->rowCount() !== 1) {
    throw new RuntimeException('First approval did not reserve the pending device');
}
$reserve->execute(['device-1']);
if ($reserve->rowCount() !== 0) {
    throw new RuntimeException('Concurrent approval was not rejected');
}

$approve = $db->prepare('UPDATE devices SET status = "approved" WHERE id = ? AND status = "provisioning"');
$approve->execute(['device-1']);
if ($approve->rowCount() !== 1) {
    throw new RuntimeException('Reserved device could not be approved');
}

$db->exec("INSERT INTO devices (id, status) VALUES ('device-2', 'pending')");
$reserve->execute(['device-2']);
$rollback = $db->prepare('UPDATE devices SET status = "pending" WHERE id = ? AND status = "provisioning"');
$rollback->execute(['device-2']);
$status = $db->query("SELECT status FROM devices WHERE id = 'device-2'")->fetchColumn();
if ($status !== 'pending') {
    throw new RuntimeException('Failed approval did not return to pending');
}

echo "Approval state transitions and concurrent reservation checks passed.\\n";
