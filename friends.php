<?php
/**
 * friends.php —— 好友 / 私聊 接口
 * action=search | add | list | remove
 */
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['ok' => false, 'msg' => '未登录，请刷新页面重新登录']); exit;
}
$ip = get_client_ip();
if (is_site_closed()) { echo json_encode(['ok' => false, 'msg' => '站点已关闭']); exit; }
if ($reason = geo_guard($ip)) { echo json_encode(['ok' => false, 'msg' => $reason]); exit; }

$pdo = db_connect();
$uid = (int) $_SESSION['user_id'];
$action = $_POST['action'] ?? '';

if ($action === 'search') {
    $q = trim($_POST['q'] ?? '');
    if (mb_strlen($q) < 1) { echo json_encode(['ok' => false, 'msg' => '请输入昵称']); exit; }
    $like = '%' . $q . '%';
    $st = $pdo->prepare("SELECT u.id, u.nickname,
        (SELECT 1 FROM friends f WHERE f.user_id=? AND f.friend_id=u.id LIMIT 1) AS is_friend
        FROM users u WHERE u.id<>? AND u.nickname LIKE ? ORDER BY u.nickname ASC LIMIT 20");
    $st->execute([$uid, $uid, $like]);
    echo json_encode(['ok' => true, 'users' => $st->fetchAll(PDO::FETCH_ASSOC)]); exit;
}

if ($action === 'add') {
    $fid = (int)($_POST['friend_id'] ?? 0);
    if ($fid <= 0 || $fid == $uid) { echo json_encode(['ok' => false, 'msg' => '参数错误']); exit; }
    // 互加为好友（双向）
    $pdo->prepare("INSERT IGNORE INTO friends (user_id, friend_id) VALUES (?,?)")->execute([$uid, $fid]);
    $pdo->prepare("INSERT IGNORE INTO friends (user_id, friend_id) VALUES (?,?)")->execute([$fid, $uid]);
    echo json_encode(['ok' => true, 'msg' => '已添加好友']); exit;
}

if ($action === 'remove') {
    $fid = (int)($_POST['friend_id'] ?? 0);
    $pdo->prepare("DELETE FROM friends WHERE (user_id=? AND friend_id=?) OR (user_id=? AND friend_id=?)")
        ->execute([$uid, $fid, $fid, $uid]);
    echo json_encode(['ok' => true, 'msg' => '已删除好友']); exit;
}

if ($action === 'list') {
    $rows = $pdo->prepare("SELECT u.id, u.nickname FROM friends f JOIN users u ON u.id=f.friend_id
        WHERE f.user_id=? ORDER BY u.nickname ASC")->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['ok' => true, 'friends' => $rows]); exit;
}

echo json_encode(['ok' => false, 'msg' => '未知操作']);
