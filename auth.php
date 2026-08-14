<?php
/**
 * 注册 / 登录 接口
 * action=register | login
 */
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

$action = $_POST['action'] ?? '';
$pdo    = db_connect();
$ip     = get_client_ip();

// 地理围栏：仅中国大陆（不含港澳台），拦截代理（查询失败放行）
if ($reason = geo_guard($ip)) {
    echo json_encode(['ok' => false, 'msg' => $reason]); exit;
}
// 闭关锁国：站点关闭后，前台注册/登录一并停用（仅后台可访问）
if (is_site_closed()) {
    echo json_encode(['ok' => false, 'msg' => '站点已关闭，暂停所有服务']); exit;
}

if ($action === 'register') {
    $contact  = trim($_POST['contact']  ?? '');
    $password = $_POST['password']      ?? '';
    $nickname = trim($_POST['nickname'] ?? '');

    if ($contact === '' || $password === '' || $nickname === '') {
        echo json_encode(['ok' => false, 'msg' => '联系方式、密码、昵称都必须填写']); exit;
    }
    // 长度限制，防止超长输入
    if (mb_strlen($contact)  > 120) { echo json_encode(['ok' => false, 'msg' => '联系方式过长（最多 120 字）']); exit; }
    if (mb_strlen($nickname) > 60)  { echo json_encode(['ok' => false, 'msg' => '昵称过长（最多 60 字）']);     exit; }
    if (mb_strlen($password) > 72)  { echo json_encode(['ok' => false, 'msg' => '密码过长（最多 72 字）']);     exit; }

    // 每个 IP 最多注册 3 个账号
    $c = $pdo->prepare('SELECT COUNT(*) FROM users WHERE reg_ip = ?');
    $c->execute([$ip]);
    if ((int)$c->fetchColumn() >= 3) {
        echo json_encode(['ok' => false, 'msg' => '当前 IP 注册账号已达上限（3 个）']); exit;
    }
    $stmt = $pdo->prepare('SELECT id FROM users WHERE contact = ?');
    $stmt->execute([$contact]);
    if ($stmt->fetch()) {
        echo json_encode(['ok' => false, 'msg' => '该联系方式已注册，请直接登录']); exit;
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $pdo->prepare('INSERT INTO users (contact, nickname, password, reg_ip, last_ip) VALUES (?, ?, ?, ?, ?)')
        ->execute([$contact, $nickname, $hash, $ip, $ip]);
    echo json_encode(['ok' => true, 'msg' => '注册成功，请登录']); exit;
}

if ($action === 'login') {
    $contact  = trim($_POST['contact']  ?? '');
    $password = $_POST['password']      ?? '';
    if ($contact === '' || $password === '') {
        echo json_encode(['ok' => false, 'msg' => '请填写联系方式和密码']); exit;
    }
    // 封禁校验：账号被封 或 当前 IP 被封，均拒绝登录
    if ($ban = get_active_ban($contact, $ip)) {
        $msg = $ban['type'] === 'account' ? '该账号已被封禁，无法登录' : '您的 IP 已被封禁，无法登录';
        echo json_encode(['ok' => false, 'msg' => $msg]); exit;
    }
    $stmt = $pdo->prepare('SELECT * FROM users WHERE contact = ?');
    $stmt->execute([$contact]);
    $user = $stmt->fetch();
    if (!$user || !password_verify($password, $user['password'])) {
        echo json_encode(['ok' => false, 'msg' => '联系方式或密码错误']); exit;
    }
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['user'] = ['id' => $user['id'], 'contact' => $user['contact'], 'nickname' => $user['nickname']];
    $pdo->prepare('UPDATE users SET last_ip = ?, last_seen = NOW() WHERE id = ?')
        ->execute([$ip, $user['id']]);
    echo json_encode(['ok' => true, 'msg' => '登录成功']); exit;
}

echo json_encode(['ok' => false, 'msg' => '未知操作']);
