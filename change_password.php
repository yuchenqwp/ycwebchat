<?php
/**
 * 修改当前登录账户的密码
 * POST: old(原密码) new(新密码)
 */
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['ok' => false, 'msg' => '未登录，请刷新页面重新登录']);
    exit;
}

$old = $_POST['old'] ?? '';
$new = $_POST['new'] ?? '';
if ($new === '' || mb_strlen($new) < 6) {
    echo json_encode(['ok' => false, 'msg' => '新密码至少 6 位']);
    exit;
}

try {
    $pdo = db_connect();
    $uid = (int) $_SESSION['user_id'];
    $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
    $stmt->execute([$uid]);
    $user = $stmt->fetch();
    if (!$user || !password_verify($old, $user['password'])) {
        echo json_encode(['ok' => false, 'msg' => '原密码不正确']);
        exit;
    }
    $hash = password_hash($new, PASSWORD_DEFAULT);
    $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$hash, $uid]);
    echo json_encode(['ok' => true, 'msg' => '密码修改成功，下次登录生效']);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'msg' => '修改失败：' . $e->getMessage()]);
}
