<?php
/**
 * send.php —— 发送消息接口
 * 支持：文字(text) 与 图片(image)（私聊功能已移除，所有消息对全体可见）
 * 统一用 JSON 返回 {ok:true/false, msg:原因}，失败绝不静默。
 */
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

// 1) 必须登录
if (empty($_SESSION['user_id'])) {
    echo json_encode(['ok' => false, 'msg' => '未登录，请刷新页面重新登录']);
    exit;
}

$pdo     = db_connect();
$userId = (int) $_SESSION['user_id'];
$contact = $_SESSION['user']['contact'] ?? '';
$ip      = get_client_ip();

// 站点关闭（闭关锁国）：仅后台可访问，其余一律拒绝
if (is_site_closed()) {
    echo json_encode(['ok' => false, 'msg' => '站点已关闭，暂停所有服务']);
    exit;
}
// 地理围栏：仅中国大陆（不含港澳台），拦截代理
if ($reason = geo_guard($ip)) {
    echo json_encode(['ok' => false, 'msg' => $reason]);
    exit;
}

try {
    // 封禁校验（账号或 IP）
    if ($ban = get_active_ban($contact, $ip)) {
        $msg = $ban['type'] === 'account' ? '你的账号已被封禁，无法发送' : '你的 IP 已被封禁，无法发送';
        echo json_encode(['ok' => false, 'msg' => $msg]);
        exit;
    }

    // 2) 图片上传分支
    if (!empty($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
        $file    = $_FILES['image'];
        $maxBytes = 40 * 1024 * 1024; // 40MB

        if ($file['size'] > $maxBytes) {
            echo json_encode(['ok' => false, 'msg' => '图片过大（最大 40MB）']);
            exit;
        }
        // 用 finfo 校验真实 MIME，防止伪装后缀
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($file['tmp_name']);
        $extMap = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/gif'  => 'gif',
            'image/webp' => 'webp',
        ];
        if (!isset($extMap[$mime])) {
            echo json_encode(['ok' => false, 'msg' => '仅支持 JPG / PNG / GIF / WEBP 图片']);
            exit;
        }
        // 防重复：5 秒内连发相同图片
        $dst = $pdo->prepare("SELECT created_at FROM messages WHERE user_id=? AND type='image' ORDER BY id DESC LIMIT 1");
        $dst->execute([$userId]);
        $dup = $dst->fetch(PDO::FETCH_ASSOC);
        if ($dup && (time() - strtotime($dup['created_at'])) < 5) {
            echo json_encode(['ok' => false, 'msg' => '请勿重复发送相同图片']);
            exit;
        }

        if (!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR, 0755, true);
        $filename = uniqid('img_', true) . '.' . $extMap[$mime];
        $dest     = UPLOAD_DIR . '/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            echo json_encode(['ok' => false, 'msg' => '图片保存失败，请检查 uploads 目录权限']);
            exit;
        }

        $stmt = $pdo->prepare("INSERT INTO messages (user_id, type, content) VALUES (?, 'image', ?)");
        $stmt->execute([$userId, UPLOAD_URL . '/' . $filename]);
        $pdo->prepare("UPDATE users SET last_seen = NOW() WHERE id = ?")->execute([$userId]);
        trimMessages($pdo);
        trimPhotos($pdo);
        echo json_encode(['ok' => true, 'msg' => '图片已发送']);
        exit;
    }

    // 3) 文字消息分支
    $text = trim($_POST['text'] ?? '');
    if ($text === '') {
        echo json_encode(['ok' => false, 'msg' => '消息不能为空']);
        exit;
    }
    if (mb_strlen($text) > 400) {
        echo json_encode(['ok' => false, 'msg' => '消息过长（最多 400 字）']);
        exit;
    }

    // 3.1) 违禁词过滤
    $words = $pdo->query("SELECT word FROM forbidden_words")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($words as $w) {
        if ($w !== '' && mb_stripos($text, $w) !== false) {
            echo json_encode(['ok' => false, 'msg' => '消息包含违禁词，发送被拦截']);
            exit;
        }
    }

    // 3.2) 去重 + 防刷屏（后端核对）
    $recent = $pdo->prepare("SELECT type, content, created_at FROM messages WHERE user_id=? ORDER BY id DESC LIMIT 5")
                   ->fetchAll(PDO::FETCH_ASSOC);
    if ($recent) {
        $r0 = $recent[0];
        // 5 秒内发送了完全相同的内容 → 视为误重复提交
        if ($r0['type'] === 'text' && $r0['content'] === $text && (time() - strtotime($r0['created_at'])) < 5) {
            echo json_encode(['ok' => false, 'msg' => '请勿重复发送相同内容']);
            exit;
        }
        // 连续 5 条完全相同 → 刷屏
        $cnt = 0;
        foreach ($recent as $r) {
            if ($r['type'] === 'text' && $r['content'] === $text) $cnt++;
            else break;
        }
        if ($cnt >= 5) {
            echo json_encode(['ok' => false, 'msg' => '请勿刷屏，换个消息再发']);
            exit;
        }
    }

    $stmt = $pdo->prepare("INSERT INTO messages (user_id, type, content) VALUES (?, 'text', ?)");
    $stmt->execute([$userId, $text]);
    $pdo->prepare("UPDATE users SET last_seen = NOW() WHERE id = ?")->execute([$userId]);
    trimMessages($pdo);
    echo json_encode(['ok' => true, 'msg' => '已发送']);

} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'msg' => '发送失败：' . $e->getMessage()]);
}

/* ===================== 辅助函数 ===================== */

// 仅保留最新 500 条消息，更旧的删除（同时清理其图片原件）
function trimMessages($pdo) {
    $del = $pdo->query("SELECT id, type, content FROM messages
        WHERE id NOT IN (SELECT id FROM (SELECT id FROM messages ORDER BY id DESC LIMIT 500) t)")
        ->fetchAll(PDO::FETCH_ASSOC);
    if (!$del) return;
    foreach ($del as $d) {
        if ($d['type'] === 'image' && $d['content']) {
            $p = UPLOAD_DIR . '/' . basename($d['content']);
            if (is_file($p)) @unlink($p);
        }
    }
    $ids = array_map('intval', array_column($del, 'id'));
    $pdo->exec("DELETE FROM messages WHERE id IN (" . implode(',', $ids) . ")");
}

// 仅保留最新 50 张图片原件，更旧的图片删除原件（行保留，前端显示“图片已过期”）
function trimPhotos($pdo) {
    $imgs = $pdo->query("SELECT id, content FROM messages WHERE type='image' ORDER BY id DESC")
                ->fetchAll(PDO::FETCH_ASSOC);
    if (count($imgs) <= 50) return;
    foreach (array_slice($imgs, 50) as $o) {
        if ($o['content']) {
            $p = UPLOAD_DIR . '/' . basename($o['content']);
            if (is_file($p)) @unlink($p);
        }
    }
}
