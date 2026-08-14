<?php
/**
 * 撤回本人最新发送的一条消息
 * 采用「标记撤回」而非删除：将 messages.recalled 置 1，
 * 前端据此原地显示「用户 XXX 已撤回消息」，避免删除导致的列表错位/重复。
 */
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['ok' => false, 'msg' => '未登录，请刷新页面重新登录']);
    exit;
}

try {
    $pdo = db_connect();
    $uid = (int) $_SESSION['user_id'];

    // 取本人最新一条「未撤回」的消息
    $stmt = $pdo->prepare("SELECT m.id, u.nickname
                           FROM messages m JOIN users u ON u.id = m.user_id
                           WHERE m.user_id = ? AND m.recalled = 0
                           ORDER BY m.id DESC LIMIT 1");
    $stmt->execute([$uid]);
    $row = $stmt->fetch();
    if (!$row) {
        echo json_encode(['ok' => false, 'msg' => '你还没有可撤回的消息']);
        exit;
    }

    // 标记为已撤回（不删除行，保证列表顺序与 id 稳定，防止错位/重复）
    $pdo->prepare("UPDATE messages SET recalled = 1 WHERE id = ?")->execute([$row['id']]);

    echo json_encode([
        'ok'       => true,
        'msg'      => '已撤回你最新的一条消息',
        'id'       => (int) $row['id'],
        'nickname' => $row['nickname'],
    ]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'msg' => '撤回失败：' . $e->getMessage()]);
}
