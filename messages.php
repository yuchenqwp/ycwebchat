<?php
/**
 * 消息列表接口（轮询拉取）
 * GET since=最后消息id | before=更早消息id
 *
 * 防御式设计：无论 messages 表是否缺字段，都不会因 1054 崩溃——
 *   1) 逐列探测 deleted / recalled，缺失则按默认值降级，杜绝 1054；
 *   2) 首次访问自动补齐缺失字段（幂等，失败不阻断）；
 *   3) 所有消息对全体登录用户可见（私聊功能已移除）。
 */
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['ok' => false, 'msg' => '未登录，请刷新页面重新登录']); exit;
}
$ip = get_client_ip();
if ($reason = geo_guard($ip)) {
    echo json_encode(['ok' => false, 'msg' => $reason]); exit;
}

// 探测某字段是否存在（用 LIMIT 0 的查询，失败即视为缺失）
function col_exists($pdo, $col) {
    try { $pdo->query("SELECT `$col` FROM messages LIMIT 0"); return true; }
    catch (Throwable $e) { return false; }
}

// 自愈：确保 messages 表与关键字段存在（双保险，失败不阻断）
function ensure_msg_cols($pdo) {
    $pdo->exec("CREATE TABLE IF NOT EXISTS messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        type ENUM('text','image') NOT NULL DEFAULT 'text',
        content TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $cols = array_column($pdo->query("SHOW COLUMNS FROM messages")->fetchAll(PDO::FETCH_ASSOC), 'Field');
    $need = [
        'deleted'    => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT '管理员是否已删除'",
        'recalled'   => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否已撤回'",
    ];
    foreach ($need as $c => $def) {
        if (!in_array($c, $cols, true)) {
            try { $pdo->exec("ALTER TABLE messages ADD COLUMN $c $def"); }
            catch (Throwable $e) { /* 失败则下方按缺失降级 */ }
        }
    }
}

// 构建并执行查询，返回 ['rows'=>..., 'has_more'=>?]
function build_and_fetch($pdo, $uid, $before, $since) {
    // 逐列探测（已删除 / 已撤回标记），缺失则按默认值降级，杜绝 1054
    $hasDeleted = col_exists($pdo, 'deleted');
    $hasRecalled= col_exists($pdo, 'recalled');

    $extra = "";
    if ($hasDeleted)  $extra .= ", m.deleted";
    if ($hasRecalled) $extra .= ", m.recalled";

    // 所有消息对全体登录用户可见（私聊功能已移除）
    $select = "SELECT m.id, m.user_id, m.type, m.content, m.created_at $extra, u.nickname
               FROM messages m JOIN users u ON u.id = m.user_id ";

    if ($before > 0) {
        $stmt = $pdo->prepare($select . "WHERE m.id < ? ORDER BY m.id DESC LIMIT 20");
        $stmt->execute([$before]);
        return ['rows' => array_reverse($stmt->fetchAll())];
    }
    if ($since > 0) {
        $stmt = $pdo->prepare($select . "WHERE m.id > ? ORDER BY m.id ASC LIMIT 200");
        $stmt->execute([$since]);
        return ['rows' => $stmt->fetchAll()];
    }
    $stmt = $pdo->prepare($select . "ORDER BY m.id DESC LIMIT 20");
    $stmt->execute();
    $rows = array_reverse($stmt->fetchAll());
    $firstId = $rows ? $rows[0]['id'] : 0;
    $older = $pdo->prepare("SELECT 1 FROM messages WHERE id < ? LIMIT 1");
    $older->execute([$firstId]);
    return ['rows' => $rows, 'has_more' => (bool) $older->fetch()];
}

// 补充展示字段：图片是否过期、是否被 @ 提及；对可能缺失的字段给默认值
function decorate($rows, $uid) {
    $me = $_SESSION['user'] ?? null;
    $myNick = $me['nickname'] ?? '';
    foreach ($rows as &$m) {
        $m['me']        = ($m['user_id'] == $uid);
        $m['recalled']  = (int)($m['recalled'] ?? 0);
        $m['deleted']   = (int)($m['deleted']  ?? 0);
        $m['mentioned'] = false;
        if ($m['type'] === 'image' && !empty($m['content'])) {
            $path = UPLOAD_DIR . '/' . basename($m['content']);
            if (!is_file($path)) { $m['expired'] = true; $m['content'] = ''; }
        }
        if ($m['type'] === 'text' && $myNick !== '' && mb_stripos($m['content'], '@' . $myNick) !== false) {
            $m['mentioned'] = true;
        }
        unset($m);
    }
    return $rows;
}

try {
    $pdo    = db_connect();
    $uid    = (int) $_SESSION['user_id'];
    $before = isset($_GET['before']) ? (int)$_GET['before'] : 0;
    $since  = isset($_GET['since'])  ? (int)$_GET['since']  : 0;

    // 先补列（修复历史旧表缺字段的问题），再查询
    ensure_msg_cols($pdo);

    // 首次尝试；若仍因缺失字段（极少情况）失败，自愈后重试一次
    try {
        $res = build_and_fetch($pdo, $uid, $before, $since);
    } catch (Throwable $e) {
        ensure_msg_cols($pdo);
        $res = build_and_fetch($pdo, $uid, $before, $since);
    }

    $rows    = $res['rows'];
    $hasMore = $res['has_more'] ?? null;

    // 在线用户：最近 5 分钟活跃过
    $online = $pdo->query("SELECT id, nickname FROM users
                           WHERE last_seen > DATE_SUB(NOW(), INTERVAL 5 MINUTE)
                           ORDER BY nickname ASC")->fetchAll();

    // 最新公告
    $ann = $pdo->query("SELECT id, content, created_at FROM announcements
                        ORDER BY id DESC LIMIT 1")->fetch();

    // 刷新当前用户活跃时间（每分钟最多写一次，减轻压力）
    $pdo->prepare("UPDATE users SET last_seen = NOW()
                   WHERE id = ? AND (last_seen IS NULL OR last_seen < DATE_SUB(NOW(), INTERVAL 1 MINUTE))")
        ->execute([$uid]);

    $out = [
        'ok'           => true,
        'messages'     => decorate($rows, $uid),
        'me'           => $uid,
        'online'       => $online,
        'announcement' => $ann,
    ];
    if ($hasMore !== null) $out['has_more'] = $hasMore;
    echo json_encode($out);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'msg' => '拉取失败：' . $e->getMessage()]);
}
