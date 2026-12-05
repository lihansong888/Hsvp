<?php
declare(strict_types=1);

session_set_cookie_params([
    'httponly' => true,
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'samesite' => 'Strict',
]);
session_start();

require_once dirname(__DIR__) . '/lib/wg_easy.php';

function h(string $v): string { return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function redirect_self(): never {
    header('Location: ' . strtok($_SERVER['REQUEST_URI'] ?? 'admin.php', '?'));
    exit;
}
function admin_db(): PDO {
    $path = getenv('HSVP_DB_PATH') ?: dirname(__DIR__) . '/data/hsvp.sqlite';
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0700, true)) throw new RuntimeException('数据库目录不可用');
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE IF NOT EXISTS devices (
        id TEXT PRIMARY KEY, public_key TEXT NOT NULL, fingerprint TEXT NOT NULL,
        display_name TEXT NOT NULL, platform TEXT NOT NULL, token_hash TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT "pending", config_json TEXT,
        wg_client_id INTEGER,
        created_at TEXT NOT NULL, updated_at TEXT NOT NULL
    )');
    $columns = $pdo->query('PRAGMA table_info(devices)')->fetchAll(PDO::FETCH_ASSOC);
    if (!in_array('wg_client_id', array_column($columns, 'name'), true)) {
        $pdo->exec('ALTER TABLE devices ADD COLUMN wg_client_id INTEGER');
    }
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_devices_public_key ON devices(public_key)');
    return $pdo;
}

$error = '';
$adminPassword = getenv('HSVP_ADMIN_PASSWORD') ?: '';
if ($adminPassword === '') {
    http_response_code(503);
    exit('请先在 PHP-FPM 环境中设置 HSVP_ADMIN_PASSWORD。');
}

if (isset($_POST['logout'])) {
    if (empty($_SESSION['hsvp_admin']) || empty($_SESSION['csrf'])
        || !hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('CSRF 校验失败');
    }
    $_SESSION = [];
    session_destroy();
    redirect_self();
}

if (empty($_SESSION['hsvp_admin'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
        if (hash_equals($adminPassword, (string)$_POST['password'])) {
            session_regenerate_id(true);
            $_SESSION['hsvp_admin'] = true;
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            redirect_self();
        }
        $error = '密码不正确';
    }
    ?><!doctype html><html lang="zh-CN"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>HS飞速管理后台</title><style>
    body{font:16px system-ui;background:#f3f6f4;margin:0;display:grid;place-items:center;min-height:100vh;color:#17211b}
    form{background:white;padding:28px;border-radius:16px;width:min(340px,85vw);box-shadow:0 8px 30px #0001}
    input,button{box-sizing:border-box;width:100%;padding:13px;border-radius:9px;margin-top:12px;border:1px solid #ccd5ce;font-size:16px}
    button{background:#176b45;color:white;border:0;font-weight:600}.error{color:#b42318}
    </style><form method="post"><h2>HS飞速管理后台</h2><p>管理员登录</p>
    <?php if ($error !== ''): ?><p class="error"><?=h($error)?></p><?php endif; ?>
    <input type="password" name="password" placeholder="管理员密码" required autofocus>
    <button type="submit">登录</button></form></html><?php
    exit;
}

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$pdo = admin_db();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['logout'])) {
    if (!hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403); exit('CSRF 校验失败');
    }
    $id = (string)($_POST['device_id'] ?? '');
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'approve') {
        $find = $pdo->prepare('SELECT * FROM devices WHERE id = ? AND status = "pending" LIMIT 1');
        $find->execute([$id]);
        $device = $find->fetch(PDO::FETCH_ASSOC);

        if (!$device) {
            $error = '设备不存在或已经处理';
        } else {
            $reserve = $pdo->prepare('UPDATE devices SET status = "provisioning", updated_at = ? WHERE id = ? AND status = "pending"');
            $reserve->execute([gmdate('c'), $id]);
            if ($reserve->rowCount() !== 1) {
                $error = '设备正在处理中，请稍后刷新';
            } else {
            $provisioned = null;
            try {
                // Approval is complete only after wg-easy has created and synced
                // the real WireGuard peer and returned its device parameters.
                $provisioned = hsvp_create_device_peer(
                    (string)$device['display_name'],
                    (string)$device['public_key'],
                    (string)$device['id']
                );
                $configJson = json_encode(
                    $provisioned['config'],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
                );
                $update = $pdo->prepare('UPDATE devices
                    SET status = "approved", config_json = ?, wg_client_id = ?, updated_at = ?
                    WHERE id = ? AND status = "provisioning"');
                $update->execute([
                    $configJson,
                    $provisioned['wg_client_id'],
                    gmdate('c'),
                    $id,
                ]);

                if ($update->rowCount() === 1) {
                    redirect_self();
                }

                hsvp_set_device_peer_enabled($provisioned['wg_client_id'], false);
                $error = '设备状态已变化，未完成授权';
            } catch (Throwable $e) {
                if (is_array($provisioned) && isset($provisioned['wg_client_id'])) {
                    try {
                        hsvp_set_device_peer_enabled((int)$provisioned['wg_client_id'], false);
                    } catch (Throwable $rollbackError) {
                        error_log('HSVP failed to disable an orphaned peer after admin approval error: ' . $rollbackError->getMessage());
                    }
                }
                $reset = $pdo->prepare('UPDATE devices SET status = "pending", updated_at = ? WHERE id = ? AND status = "provisioning"');
                $reset->execute([gmdate('c'), $id]);
                error_log('HSVP admin approval failed: ' . $e->getMessage());
                $error = 'WireGuard 服务端创建连接失败，设备仍保持待审批状态';
            }
            }
        }
    } elseif ($action === 'delete') {
        if (hsvp_delete_device($pdo, $id)) redirect_self();
        $error = '只能删除待审批或已撤销的设备';
    } elseif ($action === 'restore') {
        $result = hsvp_restore_device($pdo, $id);
        if ($result === 'approved' || $result === 'pending') redirect_self();
        $error = $result === 'failed'
            ? 'WireGuard 服务端恢复失败，设备仍保持停用状态'
            : '设备状态已变化，请刷新后重试';
    } elseif (in_array($action, ['suspend', 'revoke'], true)) {
        $find = $pdo->prepare('SELECT id, status, wg_client_id FROM devices WHERE id = ? LIMIT 1');
        $find->execute([$id]);
        $device = $find->fetch(PDO::FETCH_ASSOC);

        if (!$device) {
            $error = '设备不存在';
        } elseif ($action === 'suspend' && $device['status'] === 'revoked') {
            $error = '设备已撤销，不能改为停用';
        } else {
            try {
                if (!empty($device['wg_client_id'])) {
                    hsvp_set_device_peer_enabled((int)$device['wg_client_id'], false);
                }
                $status = $action === 'suspend' ? 'suspended' : 'revoked';
                $update = $pdo->prepare('UPDATE devices
                    SET status = ?, config_json = NULL, updated_at = ? WHERE id = ?');
                $update->execute([$status, gmdate('c'), $id]);
                redirect_self();
            } catch (Throwable $e) {
                error_log('HSVP admin peer disable failed: ' . $e->getMessage());
                $error = 'WireGuard 服务端停用失败，设备授权状态未改变';
            }
        }
    }
}
$statusFilter = (string)($_GET['status'] ?? 'pending');
if (!in_array($statusFilter,['pending','provisioning','approved','suspended','revoked','all'],true)) $statusFilter='pending';
$sql='SELECT id,public_key,fingerprint,display_name,platform,status,created_at FROM devices';
$args=[];
if($statusFilter!=='all'){ $sql.=' WHERE status=?'; $args[]=$statusFilter; }
$sql.=' ORDER BY created_at DESC LIMIT 500';
$q=$pdo->prepare($sql); $q->execute($args); $devices=$q->fetchAll(PDO::FETCH_ASSOC);
?><!doctype html><html lang="zh-CN"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>HS飞速管理后台</title><style>
*{box-sizing:border-box}body{font:14px system-ui;background:#f3f6f4;color:#17211b;margin:0}
header{background:#176b45;color:white;padding:18px max(18px,calc((100vw - 1050px)/2));display:flex;justify-content:space-between;align-items:center}
main{max-width:1050px;margin:24px auto;padding:0 16px}.tabs a{display:inline-block;padding:9px 13px;margin:0 6px 12px 0;background:white;border-radius:9px;color:#176b45;text-decoration:none}
.card{background:white;border-radius:14px;padding:18px;margin:14px 0;box-shadow:0 3px 16px #00000008;overflow-wrap:anywhere}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px}
input,textarea,button{font:inherit;padding:10px;border:1px solid #ccd5ce;border-radius:8px;width:100%;margin:4px 0}
button{background:#176b45;color:white;border:0;font-weight:600;cursor:pointer}.danger{background:#a52b2b}.muted{color:#68756d}.key{font:12px monospace;word-break:break-all}
label{display:block;font-weight:600;margin-top:8px}.actions{display:flex;gap:8px}.actions button{width:auto}
@media(max-width:560px){header{padding:16px}.actions{flex-wrap:wrap}}
</style><header><strong>HS飞速 · 设备管理</strong><form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><button name="logout" value="1" style="width:auto;background:#ffffff22">退出</button></form></header>
<main><nav class="tabs">
<?php foreach(['pending'=>'待审批','provisioning'=>'授权处理中','approved'=>'已授权','suspended'=>'已停用','revoked'=>'已撤销','all'=>'全部设备'] as $key=>$label): ?>
<a href="?status=<?=h($key)?>"><?=h($label)?></a><?php endforeach; ?>
</nav>
<?php if($error!==''): ?><p style="color:#b42318"><?=h($error)?></p><?php endif; ?>
<?php if(!$devices): ?><div class="card">当前没有设备记录。</div><?php endif; ?>
<?php foreach($devices as $d): ?><section class="card">
<div class="grid"><div><strong><?=h($d['display_name'])?></strong><p class="muted"><?=h($d['status'])?> · <?=h($d['created_at'])?></p><p>密钥指纹：<b><?=h($d['fingerprint'])?></b></p><p class="key">设备公钥：<?=h($d['public_key'])?></p></div>
<div><p>设备 ID</p><p class="key"><?=h($d['id'])?></p><p>平台：<?=h($d['platform'])?></p></div></div>
<?php if($d['status']==='pending'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="device_id" value="<?=h($d['id'])?>"><button type="submit" name="action" value="approve">批准并自动创建连接</button></form>
<p class="muted">批准后由 wg-easy 自动分配设备地址、生成预共享密钥并创建服务端连接。</p>
<?php endif; ?>
<?php if($d['status']==='suspended'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="device_id" value="<?=h($d['id'])?>"><button type="submit" name="action" value="restore">恢复</button></form>
<?php endif; ?>
<?php if($d['status']!=='revoked'): ?><form method="post" class="actions"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="device_id" value="<?=h($d['id'])?>"><?php if($d['status']!=='suspended'): ?><button class="danger" name="action" value="suspend">停用</button><?php endif; ?><button class="danger" name="action" value="revoke" onclick="return confirm('确定永久撤销该设备？')">撤销</button></form><?php endif; ?>
<?php if(in_array($d['status'],['pending','revoked'],true)): ?><form method="post" class="actions"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="device_id" value="<?=h($d['id'])?>"><button class="danger" name="action" value="delete" onclick="return confirm('确定删除这条设备记录？删除后无法找回')">删除记录</button></form><?php endif; ?>
</section><?php endforeach; ?>
<p class="muted">设备批准、停用和撤销会同步到 wg-easy 服务端。管理密钥仅保存在 PHP 服务端，不会下发到手机。</p>
</main></html>
