<?php
declare(strict_types=1);

session_set_cookie_params([
    'httponly' => true,
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'samesite' => 'Strict',
]);
session_start();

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
        created_at TEXT NOT NULL, updated_at TEXT NOT NULL
    )');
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
        $address = trim((string)($_POST['interface_address'] ?? ''));
        $serverKey = trim((string)($_POST['server_public_key'] ?? ''));
        $endpoint = trim((string)($_POST['endpoint'] ?? ''));
        $allowedText = trim((string)($_POST['allowed_ips'] ?? ''));
        $dnsText = trim((string)($_POST['dns_servers'] ?? ''));
        $allowed = array_values(array_filter(array_map('trim', explode(',', $allowedText))));
        $dns = array_values(array_filter(array_map('trim', explode(',', $dnsText))));
        $keepalive = (int)($_POST['persistent_keepalive'] ?? 25);
        $preSharedKey = trim((string)($_POST['pre_shared_key'] ?? ''));
        $single = static fn(string $v): bool => $v !== '' && strlen($v) <= 512 && !str_contains($v,"\n") && !str_contains($v,"\r");
        $wireguardKey = static function(string $v): bool {
            if (!preg_match('/^[A-Za-z0-9+\\/]{43}=$/', $v)) return false;
            $decoded = base64_decode($v, true);
            return $decoded !== false && strlen($decoded) === 32 && $decoded !== str_repeat(chr(0), 32);
        };
        if (!$single($address) || !$wireguardKey($serverKey) || !$single($endpoint) || !preg_match('/^[^\\s:]+:\\d{1,5}$/', $endpoint)
            || count($allowed) < 1 || $keepalive < 0 || $keepalive > 65535
            || ($preSharedKey !== '' && !$wireguardKey($preSharedKey))) {
            $error = '配置字段不完整或格式无效';
        } else {
            foreach (array_merge($allowed,$dns) as $v) if (!$single($v)) $error = '网段或 DNS 格式无效';
            if ($error === '') {
                $config = ['device_id'=>$id,'config_version'=>1,
                    'interface'=>['address'=>$address,'dns'=>$dns],
                    'peer'=>['public_key'=>$serverKey,'preshared_key'=>$preSharedKey !== '' ? $preSharedKey : null,
                        'endpoint'=>$endpoint,'allowed_ips'=>$allowed,'persistent_keepalive'=>$keepalive]];
                $q=$pdo->prepare('UPDATE devices SET status="approved",config_json=?,updated_at=? WHERE id=? AND status="pending"');
                $q->execute([json_encode($config,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),gmdate('c'),$id]);
                if ($q->rowCount() !== 1) $error = '设备不存在或已处理';
                else redirect_self();
            }
        }
    } elseif (in_array($action,['suspend','revoke'],true)) {
        $status = $action === 'suspend' ? 'suspended' : 'revoked';
        $q=$pdo->prepare('UPDATE devices SET status=?,config_json=NULL,updated_at=? WHERE id=?');
        $q->execute([$status,gmdate('c'),$id]);
        redirect_self();
    }
}
$statusFilter = (string)($_GET['status'] ?? 'pending');
if (!in_array($statusFilter,['pending','approved','suspended','revoked','all'],true)) $statusFilter='pending';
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
</style><header><strong>HS飞速 · 设备管理</strong><form method="post"><button name="logout" value="1" style="width:auto;background:#ffffff22">退出</button></form></header>
<main><nav class="tabs">
<?php foreach(['pending'=>'待审批','approved'=>'已授权','suspended'=>'已停用','revoked'=>'已撤销','all'=>'全部设备'] as $key=>$label): ?>
<a href="?status=<?=h($key)?>"><?=h($label)?></a><?php endforeach; ?>
</nav>
<?php if($error!==''): ?><p style="color:#b42318"><?=h($error)?></p><?php endif; ?>
<?php if(!$devices): ?><div class="card">当前没有设备记录。</div><?php endif; ?>
<?php foreach($devices as $d): ?><section class="card">
<div class="grid"><div><strong><?=h($d['display_name'])?></strong><p class="muted"><?=h($d['status'])?> · <?=h($d['created_at'])?></p><p>设备指纹：<b><?=h($d['fingerprint'])?></b></p><p class="key">设备公钥：<?=h($d['public_key'])?></p></div>
<div><p>设备 ID</p><p class="key"><?=h($d['id'])?></p><p>平台：<?=h($d['platform'])?></p></div></div>
<?php if($d['status']==='pending'): ?><details><summary>批准设备并填写专属网络参数</summary>
<form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="device_id" value="<?=h($d['id'])?>"><input type="hidden" name="action" value="approve">
<div class="grid"><div><label>设备隧道地址（例如 10.66.0.10/32）</label><input name="interface_address" required></div>
<div><label>服务器 WireGuard 公钥</label><input name="server_public_key" required></div>
<div><label>服务器地址和端口</label><input name="endpoint" placeholder="your-server.example:51820" required></div>
<div><label>允许访问的私人网段（逗号分隔）</label><input name="allowed_ips" placeholder="10.66.0.0/24" required></div>
<div><label>DNS（可选，逗号分隔）</label><input name="dns_servers" placeholder="留空表示不设置"></div>
<div><label>Persistent Keepalive</label><input name="persistent_keepalive" type="number" value="25" min="0" max="65535"></div>
<div><label>预共享密钥（可选，WireGuard PSK）</label><input name="pre_shared_key" placeholder="留空表示不使用 PSK"></div></div>
<p class="muted">批准前，请先在自有 WireGuard 服务器中登记上方显示的设备公钥，并为设备分配唯一地址。</p><button type="submit">批准并下发配置</button></form></details><?php endif; ?>
<?php if(in_array($d['status'],['pending','approved'],true)): ?><form method="post" class="actions"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><input type="hidden" name="device_id" value="<?=h($d['id'])?>"><button class="danger" name="action" value="suspend">停用</button><button class="danger" name="action" value="revoke" onclick="return confirm('确定永久撤销该设备？')">撤销</button></form><?php endif; ?>
</section><?php endforeach; ?>
<p class="muted">安全提示：该版本负责登记、审批和配置下发。停用/撤销后，仍需在 WireGuard 服务端禁用或删除对应 peer。不要将服务器私钥或管理员密码放入客户端。</p>
</main></html>
