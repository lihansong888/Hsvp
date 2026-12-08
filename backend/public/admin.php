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
    header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'admin.php'));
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
    if (!in_array('note', array_column($columns, 'name'), true)) {
        $pdo->exec('ALTER TABLE devices ADD COLUMN note TEXT NOT NULL DEFAULT ""');
    }
    if (!in_array('device_hint', array_column($columns, 'name'), true)) {
        $pdo->exec('ALTER TABLE devices ADD COLUMN device_hint TEXT NOT NULL DEFAULT ""');
    }
    if (!in_array('owner_name', array_column($columns, 'name'), true)) {
        $pdo->exec('ALTER TABLE devices ADD COLUMN owner_name TEXT NOT NULL DEFAULT ""');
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
        // 5 tries per address in 15 minutes; a successful login resets the count.
        $loginDb = admin_db();
        if (!hsvp_take_attempt($loginDb, 'login', 5, 900)) {
            http_response_code(429);
            $error = '尝试次数过多，请 15 分钟后再试';
        } elseif (hash_equals($adminPassword, (string)$_POST['password'])) {
            hsvp_clear_attempts($loginDb, 'login');
            session_regenerate_id(true);
            $_SESSION['hsvp_admin'] = true;
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            redirect_self();
        } else {
            $error = '密码不正确';
        }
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
    if ($action === 'note') {
        // One line, at most 60 characters.
        $note = trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['note'] ?? '')));
        $note = preg_match('/^.{0,60}/u', $note, $m) ? $m[0] : '';
        $pdo->prepare('UPDATE devices SET note = ? WHERE id = ?')->execute([$note, $id]);
        redirect_self();
    } elseif ($action === 'replace') {
        $result = hsvp_replace_device($pdo, $id);
        if ($result === 'replaced') redirect_self();
        $error = ['failed'=>'WireGuard 服务端创建连接失败，设备状态未改变',
            'old_kept'=>'新设备已批准，但旧记录未能删除，请手动删除'][$result] ?? '无法替换：需要刚好有一条旧记录';
    } elseif ($action === 'approve') {
        $result = hsvp_approve_device($pdo, $id);
        if ($result === 'approved') redirect_self();
        $error = $result === 'failed'
            ? 'WireGuard 服务端创建连接失败，设备状态未改变'
            : '设备不存在或已经处理';
    } elseif ($action === 'suspend') {
        $find = $pdo->prepare('SELECT wg_client_id FROM devices WHERE id = ? AND status = "approved" LIMIT 1');
        $find->execute([$id]);
        $device = $find->fetch(PDO::FETCH_ASSOC);
        if (!$device) {
            $error = '设备不存在或不是已授权状态';
        } else {
            try {
                if (!empty($device['wg_client_id'])) {
                    hsvp_set_device_peer_enabled((int)$device['wg_client_id'], false);
                }
                $update = $pdo->prepare('UPDATE devices
                    SET status = "suspended", config_json = NULL, updated_at = ? WHERE id = ? AND status = "approved"');
                $update->execute([gmdate('c'), $id]);
                redirect_self();
            } catch (Throwable $e) {
                error_log('HSVP admin peer disable failed: ' . $e->getMessage());
                $error = 'WireGuard 服务端停用失败，设备授权状态未改变';
            }
        }
    } elseif ($action === 'delete') {
        $result = hsvp_delete_device($pdo, $id);
        if ($result === 'deleted') redirect_self();
        $error = $result === 'failed'
            ? 'WireGuard 服务端断开失败，设备记录未删除'
            : '设备不存在';
    }
}
$statusFilter = (string)($_GET['status'] ?? 'pending');
if (!in_array($statusFilter,['pending','approved','suspended','all'],true)) $statusFilter='pending';
$sql='SELECT id,public_key,fingerprint,display_name,owner_name,note,platform,status,created_at FROM devices';
$args=[];
$where=[];
if($statusFilter!=='all'){ $where[]='status=?'; $args[]=$statusFilter; }
$search=trim((string)($_GET['q'] ?? ''));
if(mb_strlen($search)>60) $search=mb_substr($search,0,60);
if($search!==''){
    $like='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$search).'%';
    $cols=['note','owner_name','display_name','fingerprint','public_key','platform'];
    $where[]='('.implode(' OR ',array_map(fn($c)=>"$c LIKE ? ESCAPE '\\'",$cols)).')';
    foreach($cols as $_) $args[]=$like;
}
if($where) $sql.=' WHERE '.implode(' AND ',$where);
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
label{display:block;font-weight:600;margin-top:8px}.actions{display:flex;gap:8px}.actions button{width:auto;white-space:nowrap}
@media(max-width:560px){header{padding:16px}.actions{flex-wrap:wrap}}
</style><header><strong>HS飞速 · 设备管理</strong><form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><button name="logout" value="1" style="width:auto;background:#ffffff22">退出</button></form></header>
<main><nav class="tabs">
<?php foreach(['pending'=>'待审批','approved'=>'已授权','suspended'=>'已停用','all'=>'全部设备'] as $key=>$label): ?>
<a href="?status=<?=h($key)?>"><?=h($label)?></a><?php endforeach; ?>
</nav>
<form method="get" class="actions" style="margin-bottom:8px"><input type="hidden" name="status" value="<?=h($statusFilter)?>"><input name="q" value="<?=h($search)?>" placeholder="搜索备注、名称、指纹、公钥、平台" maxlength="60"><button style="width:auto">搜索</button><?php if($search!==''): ?><a href="?status=<?=h($statusFilter)?>" style="align-self:center;white-space:nowrap">清除</a><?php endif; ?></form>
<?php if($error!==''): ?><p style="color:#b42318"><?=h($error)?></p><?php endif; ?>
<?php if(!$devices): ?><div class="card"><?=$search!==''?'没有找到匹配的设备。':'当前没有设备记录。'?></div><?php endif; ?>
<?php foreach($devices as $d): ?><section class="card">
<div class="grid"><div><?php $platformName = ['android'=>'Android','windows'=>'Windows','macos'=>'macOS','linux'=>'Linux'][$d['platform']] ?? $d['platform']; ?><strong><?=h($d['note'] !== '' ? $d['note'] : ($d['owner_name'] !== '' ? $d['owner_name'] : $d['display_name']))?></strong><p class="muted"><?=h(implode(' · ', array_filter([$d['note'] !== '' ? $d['owner_name'] : '', $platformName, $d['display_name']], 'strlen')))?></p><p class="muted"><?=h(['pending'=>'待审批','provisioning'=>'处理中','approved'=>'已授权','suspended'=>'已停用','revoked'=>'已撤销'][$d['status']] ?? $d['status'])?> · <?=h($d['created_at'])?></p><p>密钥指纹：<b><?=h($d['fingerprint'])?></b></p><p class="key">设备公钥：<?=h($d['public_key'])?></p></div>
<div><p>设备 ID</p><p class="key"><?=h($d['id'])?></p></div></div>
<?php if($d['status']==='pending'): $same = hsvp_matching_devices($pdo, $d['id']); if($same): ?>
<p style="color:#b45309">这部手机已有 <?=count($same)?> 条记录（可能是重装 App）：</p>
<?php foreach($same as $o): ?><p class="muted"><?=h(($o['note'] !== '' ? $o['note'] : ($o['owner_name'] !== '' ? $o['owner_name'] : $o['display_name'])) . ' · ' . $o['display_name'] . ' · 指纹 ' . $o['fingerprint'] . ' · ' . ['pending'=>'待审批','provisioning'=>'处理中','approved'=>'已授权','suspended'=>'已停用','revoked'=>'已撤销'][$o['status']] . ' · 登记于 ' . $o['created_at'])?></p><?php endforeach; ?>
<?php if(count($same)===1): ?><form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="device_id" value="<?=h($d['id'])?>"><button type="submit" name="action" value="replace" onclick="return confirm('批准这台设备，并删除上面那条旧记录？')">批准并替换旧的</button></form><?php endif; ?>
<?php endif; endif; ?>
<form method="post" class="actions"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="device_id" value="<?=h($d['id'])?>"><input name="note" maxlength="60" value="<?=h($d['note'])?>" placeholder="备注，例如：爸爸的手机" style="flex:1;min-width:0"><button type="submit" name="action" value="note">保存备注</button></form>
<?php if(in_array($d['status'],['pending','suspended'],true)): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="device_id" value="<?=h($d['id'])?>"><button type="submit" name="action" value="approve">批准</button></form>
<?php endif; ?>
<?php if($d['status']==='approved'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="device_id" value="<?=h($d['id'])?>"><button type="submit" name="action" value="suspend">停用</button></form>
<?php endif; ?>
<form method="post" class="actions"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="device_id" value="<?=h($d['id'])?>"><button class="danger" name="action" value="delete" onclick="return confirm('确定删除该设备？删除后它将无法连接')">删除</button></form>
</section><?php endforeach; ?>
<p class="muted">设备批准、停用和删除会同步到 wg-easy 服务端。管理密钥仅保存在 PHP 服务端，不会下发到手机。</p>
</main></html>
