<?php
/**
 * 全局配置 —— 简易网页聊天系统
 * ------------------------------------------------------------------
 * 部署在 InfinityFree 免费主机：
 *   - 仅 htdocs 可写，单独导航子页面（如 chat.php）会触发 403，故采用单入口 index.php
 *   - 数据库首次访问自动建表（auto_ensure_schema，幂等）
 * 本文件被所有页面统一 require，提供：数据库、会话、时区、地理围栏、
 * 滥用防护、闭站开关、后台限速，以及自动建表逻辑。
 */

/* ===================== 数据库（InfinityFree 新库） ===================== */
define('DB_HOST', 'sql107.infinityfree.com');
define('DB_PORT', '3306');
define('DB_NAME', 'if0_42610546_yuchenawa');
define('DB_USER', 'if0_42610546');
define('DB_PASS', 'BaGruaypeQRnl0W');

define('SITE_NAME',  '简易聊天室');
define('UPLOAD_DIR', __DIR__ . '/uploads');
define('UPLOAD_URL', 'uploads');
define('ADMIN_PASS', 'Xjs20120707');   // 后台管理密码（与数据库密码无关）

/* 服务器在海外，所有时间统一使用北京时间 */
date_default_timezone_set('Asia/Shanghai');

/* 运行时数据目录（缓存 / 站点开关 / 限速计数等），与代码分离 */
define('DATA_DIR', __DIR__ . '/data');
if (!is_dir(DATA_DIR)) { @mkdir(DATA_DIR, 0755, true); }

/* ===================== 数据库连接 ===================== */
function db_connect() {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT
             . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        // 连接时区设为北京时间（TIMESTAMP 字段据此存储/返回）。
        // 部分云库可能无 SET time_zone 权限，失败不阻断业务。
        try { $pdo->exec("SET time_zone = '+08:00'"); } catch (\Throwable $e) {}
        // 首次连接自动确保数据表结构（上传即用，无需手动初始化；幂等）
        auto_ensure_schema();
    }
    return $pdo;
}

/* 会话与当前用户 */
if (session_status() === PHP_SESSION_NONE) { session_start(); }

function current_user() {
    return $_SESSION['user'] ?? null;
}

/* ===================== 封禁查询 ===================== */
// 查询账号或 IP 是否处于生效封禁中；返回封禁记录或 null
function get_active_ban($contact, $ip) {
    $pdo = db_connect();
    $now = date('Y-m-d H:i:s');
    $stmt = $pdo->prepare("SELECT type, target, until FROM bans
        WHERE (until IS NULL OR until > ?)
          AND ((type='account' AND target=?) OR (type='ip' AND target=?))");
    $stmt->execute([$now, $contact, $ip]);
    return $stmt->fetch();
}

/* ===================== 站点开关（闭关锁国） ===================== */
// 关闭后：聊天页只读提示、send/messages 拒绝写入，仅 admin.php 可访问
function is_site_closed() {
    return file_exists(DATA_DIR . '/closed.flag');
}
function set_site_closed($closed) {
    $f = DATA_DIR . '/closed.flag';
    if ($closed) { @file_put_contents($f, date('Y-m-d H:i:s')); }
    else         { @unlink($f); }
}

/* ===================== 后台密码限速（每分钟每 IP 5 次） ===================== */
function check_admin_rate($ip) {
    $file = DATA_DIR . '/admin_attempts.json';
    $now  = time();
    $data = is_file($file) ? (json_decode(file_get_contents($file), true) ?: []) : [];
    $rec  = $data[$ip] ?? ['count' => 0, 'ts' => 0];
    if ($now - $rec['ts'] > 60) { $rec = ['count' => 0, 'ts' => $now]; }
    if ($rec['count'] >= 5) { return false; }
    $rec['count']++; $rec['ts'] = $now;
    $data[$ip] = $rec;
    @file_put_contents($file, json_encode($data));
    return true;
}
function reset_admin_rate($ip) {
    $file = DATA_DIR . '/admin_attempts.json';
    if (!is_file($file)) return;
    $data = json_decode(file_get_contents($file), true) ?: [];
    unset($data[$ip]);
    @file_put_contents($file, json_encode($data));
}

/* ===================== 客户端 IP ===================== */
function get_client_ip() {
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

/* ===================== 地理围栏：仅中国大陆（不含港澳台），拦截代理 ===================== */
// 依赖第三方 IP 库（ipapi.co）。若 API 不可达（海外主机可能被限频），
// 采用「失败放行」策略，避免把全体用户锁死；命中缓存/成功查询时严格拦截。
function get_geo($ip) {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return null; // 内网/保留地址不拦截
    }
    $cacheFile = DATA_DIR . '/geo_cache.json';
    $now  = time();
    $cache = is_file($cacheFile) ? (json_decode(file_get_contents($cacheFile), true) ?: []) : [];
    if (isset($cache[$ip]) && $now - ($cache[$ip]['ts'] ?? 0) < 86400) {
        return $cache[$ip]['geo'];
    }
    $geo = null;
    $ctx = stream_context_create(['http' => [
        'timeout'       => 2,
        'ignore_errors' => true,
        'header'        => "User-Agent: chat/1.0\r\n",
    ]]);
    $raw = @file_get_contents('https://ipapi.co/' . $ip . '/json/', false, $ctx);
    if ($raw) {
        $j = json_decode($raw, true);
        if (is_array($j) && isset($j['country_code'])) {
            $geo = [
                'country' => $j['country_code'] ?? '',
                'proxy'   => !empty($j['proxy']) || !empty($j['hosting']),
            ];
        }
    }
    $cache[$ip] = ['ts' => $now, 'geo' => $geo];
    @file_put_contents($cacheFile, json_encode($cache));
    return $geo;
}
// 返回 null = 放行（查询失败/内网）；string = 拒绝原因
function geo_guard($ip) {
    $geo = get_geo($ip);
    if ($geo === null) return null;                       // 无法判定 → 放行
    if (!empty($geo['proxy']))   return '检测到代理 / 机房 IP，已限制访问';
    if ($geo['country'] !== 'CN') return '仅限中国大陆地区访问（不含港澳台）';
    return null;                                          // 中国大陆 → 允许
}

/* ===================== 高频请求自动封禁（防滥用 / 防刷 / DDoS） ===================== */
// 单 IP 在 60 秒滑动窗口内请求数超阈值则永久封禁该 IP：
//   - 非中国大陆 IP：> 120 即封（更严格）
//   - 中国大陆 IP：> 300 才封（宽松些，避免误伤）
//   - 无法判定地区的 IP：放行（失败放行，不误杀）
define('ABUSE_LIMIT',     120);
define('ABUSE_LIMIT_CN',  300);
define('ABUSE_WINDOW',    60);

function abuse_guard() {
    $ip = get_client_ip();
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return; // 无法获取或内网/保留地址，放行
    }
    $geo = get_geo($ip);
    if ($geo === null) return; // 无法判定地区 → 放行
    $limit = (($geo['country'] ?? '') === 'CN') ? ABUSE_LIMIT_CN : ABUSE_LIMIT;

    $safe  = preg_replace('/[^A-Za-z0-9]/', '_', $ip);
    $file  = DATA_DIR . '/abuse_' . $safe . '.json';
    $now   = time();
    $hits  = is_file($file) ? (json_decode(file_get_contents($file), true) ?: []) : [];
    $hits  = array_filter($hits, fn($t) => $now - $t < ABUSE_WINDOW);
    $hits[] = $now;

    if (count($hits) > $limit) {
        $reason = $geo['country'] === 'CN'
            ? '自动封禁：中国大陆IP每分钟请求超300'
            : '自动封禁：非中国大陆IP每分钟请求超120';
        try {
            $pdo = db_connect();
            $pdo->prepare("INSERT IGNORE INTO bans (type, target, reason, until) VALUES ('ip', ?, ?, NULL)")
                ->execute([$ip, $reason]);
        } catch (\Throwable $e) {}
        @unlink($file);
        http_response_code(429);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'msg' => '您的访问频率过高，已被自动封禁']);
        exit;
    }
    @file_put_contents($file, json_encode($hits));
}
// 对所有请求自动生效（config.php 被各页面统一 require）
abuse_guard();

/* ===================== 自动建表（幂等、可重复执行） ===================== */
// 与后台「数据库初始化」逻辑一致：CREATE TABLE IF NOT EXISTS + 缺失字段 ALTER。
// 老库（已有数据）只会补齐缺失字段，不会删数据、不会重建已有表。
function ensure_schema(array &$log = []) {
    $pdo = db_connect();

    // 用户表
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        contact VARCHAR(120) NOT NULL,
        password VARCHAR(255) NOT NULL,
        nickname VARCHAR(60) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_contact (contact)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $log[] = 'users 表已就绪';

    // 消息表（私聊功能已移除，所有消息对全体可见）
    $pdo->exec("CREATE TABLE IF NOT EXISTS messages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        type ENUM('text','image') NOT NULL DEFAULT 'text',
        content TEXT NULL,
        recalled TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否已撤回',
        deleted TINYINT(1) NOT NULL DEFAULT 0 COMMENT '管理员是否已删除',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (created_at),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $log[] = 'messages 表已就绪';

    // 封禁表
    $pdo->exec("CREATE TABLE IF NOT EXISTS bans (
        id INT AUTO_INCREMENT PRIMARY KEY,
        type ENUM('account','ip') NOT NULL COMMENT '封禁类型',
        target VARCHAR(120) NOT NULL COMMENT '账号(联系方式) 或 IP',
        reason VARCHAR(255) NULL,
        banned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        until DATETIME NULL COMMENT 'NULL=永久封禁',
        UNIQUE KEY uq_type_target (type, target),
        KEY (until)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $log[] = 'bans 表已就绪';

    // 违禁词表
    $pdo->exec("CREATE TABLE IF NOT EXISTS forbidden_words (
        id INT AUTO_INCREMENT PRIMARY KEY,
        word VARCHAR(120) NOT NULL,
        UNIQUE KEY uq_word (word)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $log[] = 'forbidden_words 表已就绪';

    // 公告表
    $pdo->exec("CREATE TABLE IF NOT EXISTS announcements (
        id INT AUTO_INCREMENT PRIMARY KEY,
        content TEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $log[] = 'announcements 表已就绪';

    // 好友表
    $pdo->exec("CREATE TABLE IF NOT EXISTS friends (
        user_id INT NOT NULL,
        friend_id INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, friend_id),
        KEY (friend_id),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (friend_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $log[] = 'friends 表已就绪';

    // 补齐 messages 缺失字段（已存在则跳过，避免 ALTER 报错）
    $colsM = array_column($pdo->query("SHOW COLUMNS FROM messages")->fetchAll(PDO::FETCH_ASSOC), 'Field');
    if (!in_array('deleted', $colsM, true)) {
        $pdo->exec("ALTER TABLE messages ADD COLUMN deleted TINYINT(1) NOT NULL DEFAULT 0 COMMENT '管理员是否已删除'");
        $log[] = 'messages 表已增加 deleted 字段';
    }
    if (!in_array('recalled', $colsM, true)) {
        $pdo->exec("ALTER TABLE messages ADD COLUMN recalled TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否已撤回'");
        $log[] = 'messages 表已增加 recalled 字段';
    }

    // 补齐 users 缺失字段
    $cols = array_column($pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_ASSOC), 'Field');
    foreach ([
        'last_ip'   => "VARCHAR(45) NULL COMMENT '最近登录IP'",
        'last_seen' => "DATETIME NULL COMMENT '最近活跃时间'",
        'reg_ip'    => "VARCHAR(45) NULL COMMENT '注册IP（每IP限3账号）'",
    ] as $col => $def) {
        if (!in_array($col, $cols, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN $col $def");
            $log[] = "users 表已增加 $col 字段";
        }
    }
}

// 自动建表触发器：每次连接首次调用执行一次（幂等）
function auto_ensure_schema() {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $log = [];
        ensure_schema($log);
        @file_put_contents(DATA_DIR . '/.schema_ok', date('Y-m-d H:i:s'));
    } catch (Throwable $e) {
        @file_put_contents(DATA_DIR . '/ensure_error.log', date('Y-m-d H:i:s') . ' ' . $e->getMessage() . "\n");
    }
}
