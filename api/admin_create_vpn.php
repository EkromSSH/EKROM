<?php
require_once __DIR__ . '/db.php';
$user = require_auth();
if ($user['role'] !== 'admin') json_response(['status' => 'error', 'message' => 'Admin required'], 403);

$data = get_post_json();
$targetUserId = (int)($data['target_user_id'] ?? 0);
$rawServerId = $data['server_id'] ?? 1;
$serverId = (int)preg_replace('/[^0-9]/', '', (string)$rawServerId);
$days = (int)($data['days'] ?? $data['package'] ?? 30);
if ($days <= 0) $days = 30;

$customName = trim($data['custom_name'] ?? '');
$sshUser = trim($data['ssh_user'] ?? '');
$sshPass = trim($data['ssh_pass'] ?? '');

$db = get_db();
$stmt = $db->prepare('SELECT * FROM servers WHERE id = ?');
$stmt->execute([$serverId]);
$server = $stmt->fetch();

if (!$server) json_response(['status' => 'error', 'message' => 'ไม่พบเซิร์ฟเวอร์']);

$uuid = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
    mt_rand(0, 0xffff), mt_rand(0, 0xffff),
    mt_rand(0, 0xffff),
    mt_rand(0, 0x0fff) | 0x4000,
    mt_rand(0, 0x3fff) | 0x8000,
    mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
);
$expiryTime = date('Y-m-d 23:59:59', strtotime("+{$days} days"));
$displayName = build_vpn_display_name($server['name'], $expiryTime, $customName);

$isSsh = ($server['type'] === 'ssh_script' || $server['type'] === 'udp_custom');
$isXui = (!empty($server['panel_url']) && !empty($server['password']) && !$isSsh);
$xuiEmail = null;

if ($isXui) {
    $xuiEmail = xui_make_client_email($displayName);
    $xuiRes = xui_add_client($server, $uuid, $xuiEmail, $expiryTime, $displayName);
    if (!$xuiRes['success']) {
        json_response([
            'status' => 'error',
            'message' => 'ไม่สามารถสร้างบัญชีบนเซิร์ฟเวอร์ 3x-ui ได้: ' . ($xuiRes['message'] ?? 'เกิดข้อผิดพลาด')
        ]);
    }
    $xuiEmail = $xuiRes['email'];
    $configLink = $xuiRes['config_link'];
    if (!empty($xuiRes['display_name'])) {
        $displayName = $xuiRes['display_name'];
    }
    $protocol = !empty($xuiRes['protocol']) ? $xuiRes['protocol'] : ($server['protocol'] ?: 'vmess');
    $sshUser = null;
    $sshPass = null;
} elseif ($isSsh) {
    $protocol = 'ssh';
    if (!$sshUser) $sshUser = 'u' . strtolower(bin2hex(random_bytes(3)));
    if (!$sshPass) $sshPass = (string)rand(100000, 999999);
    
    $sshRes = ssh_vps_add_user($server, $sshUser, $sshPass, $days);
    if (!$sshRes['success']) {
        json_response([
            'status' => 'error',
            'message' => 'ไม่สามารถเชื่อมต่อเซิร์ฟเวอร์ VPS เพื่อสร้างบัญชี SSH ได้: ' . ($sshRes['message'] ?? 'เกิดข้อผิดพลาด')
        ]);
    }

    $sshPayload = build_ssh_config_payload($server, $sshUser, $sshPass, $displayName);
    $configLink = json_encode($sshPayload, JSON_UNESCAPED_UNICODE);
} else {
    $protocol = $server['protocol'] ?: 'vless';
    $serverType = $server['type'] ?? '';
    $targetAddress = !empty($server['domain']) ? trim($server['domain']) : (!empty($server['host']) ? trim($server['host']) : '127.0.0.1');
    $targetPort = (int)($server['port'] ?: 443);
    $gamingPort = (!empty($server['vless_port']) && (int)$server['vless_port'] > 0) ? (int)$server['vless_port'] : $targetPort;
    $sni = !empty($server['bug_host']) ? trim($server['bug_host']) : 'speedtest.net';
    $pbkParam = !empty($server['pbk']) ? '&pbk=' . urlencode($server['pbk']) : '';
    $sidParam = !empty($server['sids']) ? '&sid=' . urlencode(explode(',', $server['sids'])[0]) : '';

    if ($protocol === 'vmess') {
        $tlsVal = ($serverType === 'vmess_tls') ? 'tls' : 'none';
        $vPort = ($serverType === 'vmess_tls') ? $gamingPort : $targetPort;
        $vmessObj = [
            'v' => '2',
            'ps' => $displayName,
            'add' => $targetAddress,
            'port' => $vPort,
            'id' => $uuid,
            'aid' => 0,
            'scy' => 'auto',
            'net' => ($serverType === 'vmess_tls') ? 'tcp' : 'ws',
            'type' => 'none',
            'host' => ($serverType === 'vmess_tls') ? '' : $sni,
            'path' => ($serverType === 'vmess_tls') ? '' : '/',
            'tls' => $tlsVal
        ];
        if ($tlsVal !== 'none') {
            $vmessObj['sni'] = $sni;
            $vmessObj['fp'] = 'chrome';
            $vmessObj['alpn'] = 'h2,http/1.1';
            $vmessObj['allowInsecure'] = '1';
            $vmessObj['insecure'] = '1';
        }
        $configLink = 'vmess://' . base64_encode(json_encode($vmessObj, JSON_UNESCAPED_UNICODE));
    } else {
        $vPort = ($serverType === 'vless_tls' || !empty($server['vless_port'])) ? $gamingPort : $targetPort;
        if (!empty($server['pbk'])) {
            $configLink = "{$protocol}://{$uuid}@{$targetAddress}:{$vPort}?type=grpc&encryption=none&security=reality&sni={$sni}&fp=chrome&serviceName=grpc{$pbkParam}{$sidParam}#" . rawurlencode($displayName);
        } elseif ($serverType === 'vless_tls') {
            $configLink = "{$protocol}://{$uuid}@{$targetAddress}:{$vPort}?type=tcp&encryption=none&security=tls&sni={$sni}&fp=chrome&alpn=h2,http/1.1&allowInsecure=1&insecure=1#" . rawurlencode($displayName);
        } else {
            $hostParam = !empty($sni) ? "&host=" . urlencode($sni) : '';
            $configLink = "{$protocol}://{$uuid}@{$targetAddress}:{$vPort}?type=ws&encryption=none&path=/&security=none{$hostParam}#" . rawurlencode($displayName);
        }
    }
    $sshUser = null;
    $sshPass = null;
}

$packageName = $customName ? "แอดมินสร้าง ({$customName}) {$days} วัน" : "แอดมินสร้างให้ {$days} วัน";

$ins = $db->prepare("
    INSERT INTO vpn_configs (user_id, server_id, uuid, server_name, package_name, package_val, price_paid, protocol, config_link, ssh_user, ssh_pass, status_real, created_at, expiry_time, xui_email)
    VALUES (?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, 'active', ?, ?, ?)
");
$ins->execute([$targetUserId, $serverId, $uuid, $displayName, $packageName, (string)$days, $protocol, $configLink, $sshUser, $sshPass, date('Y-m-d H:i:s'), $expiryTime, $xuiEmail]);

$db->prepare('UPDATE servers SET user_count = user_count + 1 WHERE id = ?')->execute([$serverId]);

json_response(['status' => 'success', 'message' => 'สร้าง VPN ให้ผู้ใช้สำเร็จแล้ว']);
