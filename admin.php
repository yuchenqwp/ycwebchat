<?php
/**
 * 后台管理（单入口）
 * 访问 https://你的域名/admin.php（或 /admin），密码 Xjs20120707
 * POST action 提供 JSON 接口；否则渲染页面。
 */
require_once __DIR__ . '/config.php';

/* ===================== 后台 API ===================== */
if (isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    $action = $_POST['action'];

    // 登录（每分钟每 IP 最多 5 次）
    if ($action === 'login') {
        $ip = get_client_ip();
        if (!check_admin_rate($ip)) {
            echo json_encode(['ok' => false, 'msg' => '密码错误次数过多，请 1 分钟后再试']);
            exit;
        }
        if (($_POST['pass'] ?? '') === ADMIN_PASS) {
            reset_admin_rate($ip);
            $_SESSION['admin'] = true;
            echo json_encode(['ok' => true]);
        } else {
            echo json_encode(['ok' => false, 'msg' => '密码错误']);
        }
        exit;
    }

    // 以下均要求管理员登录
    if (empty($_SESSION['admin'])) {
        echo json_encode(['ok' => false, 'msg' => '未登录或登录已失效']);
        exit;
    }

    $pdo = db_connect();

    if ($action === 'logout') {
        unset($_SESSION['admin']);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'list_users') {
        $rows = $pdo->query("SELECT id, contact, nickname, last_ip, reg_ip, last_seen,
            (SELECT 1 FROM bans b WHERE b.type='account' AND b.target=u.contact
                     AND (b.until IS NULL OR b.until > NOW())) AS banned
            FROM users u ORDER BY id DESC")->fetchAll();
        echo json_encode(['ok' => true, 'users' => $rows]);
        exit;
    }

    if ($action === 'list_bans') {
        $rows = $pdo->query("SELECT id, type, target, reason, until, banned_at
            FROM bans ORDER BY id DESC")->fetchAll();
        echo json_encode(['ok' => true, 'bans' => $rows]);
        exit;
    }

    if ($action === 'ban') {
        $type   = $_POST['type'] ?? '';
        $target = trim($_POST['target'] ?? '');
        $hours  = (int)($_POST['hours'] ?? 0);
        $reason = trim($_POST['reason'] ?? '');
        if (!in_array($type, ['account', 'ip'], true)) { echo json_encode(['ok' => false, 'msg' => '类型错误']); exit; }
        if ($target === '') { echo json_encode(['ok' => false, 'msg' => '目标不能为空']); exit; }
        $until = $hours > 0 ? date('Y-m-d H:i:s', time() + $hours * 3600) : null;
        $pdo->prepare("INSERT INTO bans (type, target, reason, until) VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE reason=VALUES(reason), until=VALUES(until), banned_at=NOW()")
            ->execute([$type, $target, $reason, $until]);
        echo json_encode(['ok' => true, 'msg' => '已封禁']);
        exit;
    }

    if ($action === 'unban') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("DELETE FROM bans WHERE id = ?")->execute([$id]);
        echo json_encode(['ok' => true, 'msg' => '已解封']);
        exit;
    }

    if ($action === 'list_words') {
        $rows = $pdo->query("SELECT id, word FROM forbidden_words ORDER BY id DESC")->fetchAll();
        echo json_encode(['ok' => true, 'words' => $rows]);
        exit;
    }

    if ($action === 'add_word') {
        $word = trim($_POST['word'] ?? '');
        if ($word === '') { echo json_encode(['ok' => false, 'msg' => '词不能为空']); exit; }
        $pdo->prepare("INSERT IGNORE INTO forbidden_words (word) VALUES (?)")->execute([$word]);
        echo json_encode(['ok' => true, 'msg' => '已添加']);
        exit;
    }

    if ($action === 'del_word') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("DELETE FROM forbidden_words WHERE id = ?")->execute([$id]);
        echo json_encode(['ok' => true, 'msg' => '已删除']);
        exit;
    }

    if ($action === 'list_msgs') {
        $rows = $pdo->query("SELECT m.id, m.user_id, m.type, m.content, m.recalled, m.created_at, u.nickname
            FROM messages m JOIN users u ON u.id = m.user_id
            ORDER BY m.id DESC LIMIT 200")->fetchAll();
        echo json_encode(['ok' => true, 'messages' => $rows]);
        exit;
    }

    if ($action === 'del_msg') {
        $id = (int)($_POST['id'] ?? 0);
        // 软删除：标记为已删除，用户端会显示「管理员已删除一条消息」
        $pdo->prepare("UPDATE messages SET deleted = 1 WHERE id = ?")->execute([$id]);
        echo json_encode(['ok' => true, 'msg' => '已删除（用户端显示：管理员已删除一条消息）']);
        exit;
    }

    if ($action === 'del_user') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) { echo json_encode(['ok' => false, 'msg' => '参数错误']); exit; }
        // 删除账号（其消息随外键 ON DELETE CASCADE 一并清除）
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM friends WHERE user_id = ? OR friend_id = ?")->execute([$id, $id]);
        echo json_encode(['ok' => true, 'msg' => '已删除该账号及其消息']);
        exit;
    }

    if ($action === 'close_site') {
        set_site_closed(true);
        echo json_encode(['ok' => true, 'msg' => '已闭关锁国：站点已关闭，仅后台可访问']);
        exit;
    }
    if ($action === 'open_site') {
        set_site_closed(false);
        echo json_encode(['ok' => true, 'msg' => '已解除闭关锁国：站点恢复服务']);
        exit;
    }

    if ($action === 'add_ann') {
        $content = trim($_POST['content'] ?? '');
        if ($content === '') { echo json_encode(['ok' => false, 'msg' => '公告内容不能为空']); exit; }
        $pdo->prepare("INSERT INTO announcements (content) VALUES (?)")->execute([$content]);
        echo json_encode(['ok' => true, 'msg' => '公告已发布']);
        exit;
    }

    if ($action === 'init_db') {
        try {
            $log = [];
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
            // messages 增补字段（幂等）
            $colsM = array_column($pdo->query("SHOW COLUMNS FROM messages")->fetchAll(PDO::FETCH_ASSOC), 'Field');
            if (!in_array('deleted', $colsM, true)) {
                $pdo->exec("ALTER TABLE messages ADD COLUMN deleted TINYINT(1) NOT NULL DEFAULT 0 COMMENT '管理员是否删除'");
                $log[] = 'messages 表已增加 deleted 字段';
            }
            if (!in_array('recalled', $colsM, true)) {
                $pdo->exec("ALTER TABLE messages ADD COLUMN recalled TINYINT(1) NOT NULL DEFAULT 0 COMMENT '是否已撤回'");
                $log[] = 'messages 表已增加 recalled 字段';
            }
            // users 增补字段（幂等）
            $cols = array_column($pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_ASSOC), 'Field');
            if (!in_array('last_ip', $cols, true)) {
                $pdo->exec("ALTER TABLE users ADD COLUMN last_ip VARCHAR(45) NULL COMMENT '最近登录IP'");
                $log[] = 'users 表已增加 last_ip 字段';
            }
            if (!in_array('last_seen', $cols, true)) {
                $pdo->exec("ALTER TABLE users ADD COLUMN last_seen DATETIME NULL COMMENT '最近活跃时间'");
                $log[] = 'users 表已增加 last_seen 字段';
            }
            if (!in_array('reg_ip', $cols, true)) {
                $pdo->exec("ALTER TABLE users ADD COLUMN reg_ip VARCHAR(45) NULL COMMENT '注册IP（每IP限3账号）'");
                $log[] = 'users 表已增加 reg_ip 字段';
            }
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
            echo json_encode(['ok' => true, 'log' => $log]);
        } catch (Throwable $e) {
            echo json_encode(['ok' => false, 'msg' => '初始化失败：' . $e->getMessage()]);
        }
        exit;
    }

    echo json_encode(['ok' => false, 'msg' => '未知操作']);
    exit;
}

/* ===================== 渲染页面 ===================== */
$isAdmin = !empty($_SESSION['admin']);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>聊天室后台管理</title>
<style>
  :root { color-scheme: dark; }
  * { box-sizing: border-box; }
  body { margin: 0; background: #0f1729; color: #e6e9f0;
    font-family: system-ui, "PingFang SC", "Microsoft YaHei", sans-serif; }
  a { color: #8d97b3; text-decoration: none; }

  /* 登录卡片 */
  #loginWrap { min-height: 100vh; display: flex; align-items: center; justify-content: center; }
  .card { width: 340px; max-width: 92vw; background: #1a2238; border: 1px solid #2a3554;
    border-radius: 14px; padding: 28px 26px; }
  .card h1 { font-size: 20px; margin: 0 0 16px; }
  label { display: block; font-size: 13px; color: #aeb6cf; margin: 12px 0 6px; }
  input, select, textarea { width: 100%; padding: 10px 12px; border-radius: 9px;
    border: 1px solid #2f3a5c; background: #0f1729; color: #e6e9f0; font-size: 14px; outline: none; }
  input:focus, select:focus, textarea:focus { border-color: #3b82f6; }
  .btn { width: 100%; margin-top: 18px; padding: 11px; border: none; border-radius: 9px;
    background: #3b82f6; color: #fff; font-size: 15px; font-weight: 600; cursor: pointer; }
  .btn:hover { background: #2f6fd6; }
  .msg { margin-top: 12px; font-size: 13px; color: #f87171; min-height: 16px; }

  /* 后台布局 */
  .topbar { padding: 14px 20px; background: #1a2238; border-bottom: 1px solid #2a3554;
    display: flex; align-items: center; justify-content: space-between; }
  .topbar h1 { font-size: 18px; margin: 0; }
  .tabs { display: flex; gap: 8px; padding: 12px 20px 0; flex-wrap: wrap; }
  .tab { padding: 9px 14px; border-radius: 9px 9px 0 0; cursor: pointer; background: #161e36;
    color: #aeb6cf; font-size: 14px; }
  .tab.active { background: #232c47; color: #fff; font-weight: 600; }
  .panel { padding: 18px 20px 40px; }
  .section { display: none; }
  .section.active { display: block; }
  .sec-title { font-size: 16px; font-weight: 600; margin: 0 0 14px; }
  table { width: 100%; border-collapse: collapse; font-size: 13px; }
  th, td { text-align: left; padding: 9px 10px; border-bottom: 1px solid #232c47; }
  th { color: #8d97b3; font-weight: 500; }
  .bad { color: #f87171; }
  .ok { color: #4ade80; }
  .mini { padding: 5px 10px; font-size: 12px; border: 1px solid #2f3a5c; border-radius: 7px;
    background: #232c47; color: #e6e9f0; cursor: pointer; }
  .mini:hover { background: #2c3658; }
  .mini.danger { color: #f87171; border-color: #5a2a2a; }
  .row-flex { display: flex; gap: 10px; flex-wrap: wrap; align-items: flex-end; margin-bottom: 14px; }
  .row-flex > div { flex: 1; min-width: 160px; }
  .chip { display: inline-flex; align-items: center; gap: 6px; background: #232c47;
    border: 1px solid #2f3a5c; border-radius: 20px; padding: 5px 12px; margin: 4px; font-size: 13px; }
  .chip button { border: none; background: none; color: #f87171; cursor: pointer; font-size: 13px; }
  .msgrow { display: flex; align-items: center; gap: 12px; padding: 10px; border: 1px solid #232c47;
    border-radius: 9px; margin-bottom: 8px; }
  .msgrow .body { flex: 1; min-width: 0; }
  .msgrow .info { font-size: 12px; color: #8d97b3; margin-bottom: 4px; }
  .msgrow .content { font-size: 14px; word-break: break-word; white-space: pre-wrap; }
  .msgrow .content img { max-height: 90px; border-radius: 6px; }
  .empty { color: #8d97b3; font-size: 13px; padding: 10px 0; }

  /* 封禁弹窗 */
  #banModal { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.6);
    align-items: center; justify-content: center; z-index: 99; }
  #banModal .box { width: 360px; max-width: 92vw; background: #1a2238; border: 1px solid #2a3554;
    border-radius: 12px; padding: 20px; }
  #banModal h3 { margin: 0 0 14px; font-size: 16px; }
</style>
</head>
<body>

<?php if (!$isAdmin): ?>
<!-- 登录 -->
<div id="loginWrap">
  <div class="card">
    <h1>后台管理登录</h1>
    <label>管理员密码</label>
    <input id="adminPass" type="password" placeholder="请输入后台密码" autocomplete="current-password">
    <button class="btn" onclick="login()">登录</button>
    <div class="msg" id="adminMsg"></div>
  </div>
</div>
<?php else: ?>
<!-- 后台主体 -->
<div class="topbar">
  <h1>聊天室后台管理</h1>
  <a href="javascript:logout()" style="color:#f87171">退出后台</a>
</div>
<div class="tabs">
  <div class="tab active" onclick="switchTab(this, 'users')">账号管理</div>
  <div class="tab" onclick="switchTab(this, 'bans')">IP / 封禁</div>
  <div class="tab" onclick="switchTab(this, 'words')">违禁词</div>
  <div class="tab" onclick="switchTab(this, 'msgs')">消息管理</div>
  <div class="tab" onclick="switchTab(this, 'anns')">公告</div>
  <div class="tab" onclick="switchTab(this, 'site')">站点</div>
  <div class="tab" onclick="switchTab(this, 'db')">数据库</div>
</div>
<div class="panel">
  <!-- 账号管理 -->
  <div class="section active" id="sec-users">
    <h2 class="sec-title">账号列表（含登录 / 注册 IP）</h2>
    <table>
      <thead><tr><th>昵称</th><th>联系方式</th><th>登录IP</th><th>注册IP</th><th>最近活跃</th><th>状态</th><th>操作</th></tr></thead>
      <tbody id="userRows"></tbody>
    </table>
  </div>
  <!-- 封禁 -->
  <div class="section" id="sec-bans">
    <h2 class="sec-title">封禁 IP</h2>
    <div class="row-flex">
      <div><label>IP 地址</label><input id="ipInput" placeholder="例如 1.2.3.4"></div>
      <div><label>封禁时长</label>
        <select id="ipHours">
          <option value="1">1 小时</option>
          <option value="24">1 天</option>
          <option value="168">7 天</option>
          <option value="720">30 天</option>
          <option value="0">永久</option>
        </select>
      </div>
      <div><label>原因（可选）</label><input id="ipReason" placeholder="违规原因"></div>
      <div style="flex:0"><button class="mini" onclick="banIp()">封禁 IP</button></div>
    </div>
    <h2 class="sec-title">当前封禁列表</h2>
    <div id="banList"></div>
  </div>
  <!-- 违禁词 -->
  <div class="section" id="sec-words">
    <h2 class="sec-title">添加违禁词</h2>
    <div class="row-flex">
      <div><label>违禁词</label><input id="wordInput" placeholder="含此词的消息将被拦截"></div>
      <div style="flex:0"><button class="mini" onclick="addWord()">添加</button></div>
    </div>
    <h2 class="sec-title">已设置违禁词</h2>
    <div id="wordList"></div>
  </div>
  <!-- 消息管理 -->
  <div class="section" id="sec-msgs">
    <h2 class="sec-title">消息列表（最新 200 条）</h2>
    <div id="msgList"></div>
  </div>
  <!-- 公告 -->
  <div class="section" id="sec-anns">
    <h2 class="sec-title">发布新公告</h2>
    <textarea id="annInput" rows="4" placeholder="输入公告内容"></textarea>
    <button class="btn" style="margin-top:10px" onclick="addAnn()">发布公告</button>
    <p class="empty">注：最新一条公告会显示在用户聊天界面顶部。</p>
  </div>
  <!-- 站点开关（闭关锁国） -->
  <div class="section" id="sec-site">
    <h2 class="sec-title">站点开关（闭关锁国）</h2>
    <p class="empty">开启后将关闭所有聊天服务（发消息 / 看消息均不可用），仅后台可访问与操作。再次「解除」即可恢复。</p>
    <div id="siteStatus" style="margin:10px 0;font-size:14px"></div>
    <div style="display:flex;gap:10px">
      <button class="btn" style="width:auto;padding:11px 22px;background:#f87171" onclick="closeSite()">闭关锁国（关闭站点）</button>
      <button class="btn" style="width:auto;padding:11px 22px;background:#4ade80" onclick="openSite()">解除关闭（恢复服务）</button>
    </div>
  </div>
  <!-- 数据库维护 -->
  <div class="section" id="sec-db">
    <h2 class="sec-title">数据库初始化 / 修复</h2>
    <p class="empty">首次安装或页面报错（如字段不存在）时，点击下方按钮创建 / 修复数据表。
      本操作只会创建缺失的表与字段，<b style="color:#f87171">不会删除任何账号或消息</b>。</p>
    <button class="btn" style="width:auto;padding:11px 22px" onclick="initDb()">初始化 / 修复数据库</button>
    <div id="dbResult" style="margin-top:14px"></div>
  </div>
</div>

<!-- 封禁弹窗 -->
<div id="banModal">
  <div class="box">
    <h3>封禁<span id="banTypeText">账号</span>：<span id="banTargetLabel"></span></h3>
    <label>封禁时长</label>
    <select id="banHours">
      <option value="1">1 小时</option>
      <option value="24">1 天</option>
      <option value="168">7 天</option>
      <option value="720">30 天</option>
      <option value="0">永久</option>
    </select>
    <label>原因（可选）</label>
    <input id="banReason" placeholder="违规原因">
    <button class="btn" style="margin-top:14px" onclick="doBan()">确认封禁</button>
    <button class="mini" style="width:100%;margin-top:8px" onclick="closeBan()">取消</button>
  </div>
</div>
<?php endif; ?>

<script>
<?php if ($isAdmin): ?>
const $ = s => document.querySelector(s);
function esc(s) {
  return String(s == null ? '' : s).replace(/[&<>"']/g, c =>
    ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
async function api(action, fields) {
  const fd = new FormData();
  fd.append('action', action);
  if (fields) for (const k in fields) fd.append(k, fields[k]);
  try {
    const res = await fetch('admin.php', { method: 'POST', body: fd });
    return await res.json();
  } catch (e) { return { ok: false, msg: '网络错误' }; }
}
function switchTab(el, name) {
  document.querySelectorAll('.tab').forEach(t => t.classList.remove('active'));
  document.querySelectorAll('.section').forEach(s => s.classList.remove('active'));
  el.classList.add('active');
  document.getElementById('sec-' + name).classList.add('active');
  if (name === 'users') loadUsers();
  if (name === 'bans')  loadBans();
  if (name === 'words') loadWords();
  if (name === 'msgs')  loadMsgs();
  if (name === 'site')  refreshSiteStatus();
  if (name === 'db')    initDb();
}

/* 站点开关 */
async function refreshSiteStatus() {
  const closed = <?php echo is_site_closed() ? 'true' : 'false'; ?>;
  document.getElementById('siteStatus').innerHTML = closed
    ? '<span class="bad">● 当前状态：站点已关闭（闭关锁国中）</span>'
    : '<span class="ok">● 当前状态：站点正常服务中</span>';
}
async function closeSite() {
  if (!confirm('确定关闭站点？关闭后所有用户无法收发消息，仅后台可用。')) return;
  const r = await api('close_site'); alert(r.msg); if (r.ok) refreshSiteStatus();
}
async function openSite() {
  if (!confirm('确定恢复站点服务？')) return;
  const r = await api('open_site'); alert(r.msg); if (r.ok) refreshSiteStatus();
}
async function delUser(id) {
  if (!confirm('确定删除该账号？其所有消息也会一并删除，且不可恢复。')) return;
  const r = await api('del_user', { id }); alert(r.msg); if (r.ok) loadUsers();
}
async function logout() { await api('logout'); location.reload(); }

/* 账号列表 */
async function loadUsers() {
  const r = await api('list_users');
  if (!r.ok) return;
  $('#userRows').innerHTML = r.users.map(u => `
    <tr>
      <td>${esc(u.nickname)}</td>
      <td>${esc(u.contact)}</td>
      <td>${u.last_ip || '-'}</td>
      <td>${u.reg_ip || '-'}</td>
      <td>${u.last_seen || '-'}</td>
      <td>${u.banned ? '<span class="bad">已封禁</span>' : '<span class="ok">正常</span>'}</td>
      <td>
        <button class="mini danger" onclick="openBan('account','${esc(u.contact)}')">封禁</button>
        <button class="mini danger" onclick="delUser(${u.id})">删账号</button>
      </td>
    </tr>`).join('') || '<tr><td colspan="7" class="empty">暂无账号</td></tr>';
}

/* 封禁弹窗 / IP 封禁 */
let banType = 'account';
function openBan(type, target) {
  banType = type;
  document.getElementById('banTypeText').textContent = type === 'account' ? '账号' : 'IP';
  document.getElementById('banTargetLabel').textContent = target;
  document.getElementById('banModal').style.display = 'flex';
}
function closeBan() { document.getElementById('banModal').style.display = 'none'; }
async function doBan() {
  const hours  = parseInt(document.getElementById('banHours').value, 10);
  const reason = document.getElementById('banReason').value.trim();
  const target = document.getElementById('banTargetLabel').textContent;
  const r = await api('ban', { type: banType, target, hours, reason });
  alert(r.msg);
  if (r.ok) { closeBan(); loadUsers(); loadBans(); }
}
async function banIp() {
  const target = document.getElementById('ipInput').value.trim();
  const hours  = parseInt(document.getElementById('ipHours').value, 10);
  const reason = document.getElementById('ipReason').value.trim();
  if (!target) { alert('请输入 IP'); return; }
  const r = await api('ban', { type: 'ip', target, hours, reason });
  alert(r.msg);
  if (r.ok) { document.getElementById('ipInput').value=''; loadBans(); }
}
async function loadBans() {
  const r = await api('list_bans');
  if (!r.ok) return;
  $('#banList').innerHTML = r.bans.map(b => `
    <div class="msgrow">
      <div class="body">
        <div class="info">${b.type === 'account' ? '账号' : 'IP'} · ${esc(b.target)} ·
          ${b.until ? '至 ' + b.until : '永久'} ${b.reason ? '· ' + esc(b.reason) : ''}</div>
      </div>
      <button class="mini" onclick="unban(${b.id})">解封</button>
    </div>`).join('') || '<div class="empty">暂无封禁记录</div>';
}
async function unban(id) {
  if (!confirm('确定解封？')) return;
  const r = await api('unban', { id });
  alert(r.msg);
  if (r.ok) { loadBans(); loadUsers(); }
}

/* 违禁词 */
async function loadWords() {
  const r = await api('list_words');
  if (!r.ok) return;
  $('#wordList').innerHTML = r.words.map(w =>
    `<span class="chip">${esc(w.word)} <button onclick="delWord(${w.id})">✕</button></span>`).join('')
    || '<span class="empty">暂无违禁词</span>';
}
async function addWord() {
  const v = document.getElementById('wordInput').value.trim();
  if (!v) return;
  const r = await api('add_word', { word: v });
  alert(r.msg);
  if (r.ok) { document.getElementById('wordInput').value=''; loadWords(); }
}
async function delWord(id) { const r = await api('del_word', { id }); if (r.ok) loadWords(); }

/* 消息管理 */
async function loadMsgs() {
  const r = await api('list_msgs');
  if (!r.ok) return;
    $('#msgList').innerHTML = r.messages.map(m => `
    <div class="msgrow">
      <div class="body">
        <div class="info">#${m.id} · ${esc(m.nickname)} · ${m.created_at} · ${m.type}${m.recalled ? ' · <span class="bad">已撤回</span>' : ''}</div>
        <div class="content">${m.deleted ? '<i style="color:#8d97b3">（管理员已删除，不显示内容）</i>'
          : (m.recalled ? '<i style="color:#8d97b3">（已撤回，不显示内容）</i>'
          : (m.type === 'image' ? '<img src="' + esc(m.content) + '">' : esc(m.content)))}</div>
      </div>
      <button class="mini danger" onclick="delMsg(${m.id})">删除</button>
    </div>`).join('') || '<div class="empty">暂无消息</div>';
}
async function delMsg(id) {
  if (!confirm('确定删除该消息？删除后不可恢复。')) return;
  const r = await api('del_msg', { id });
  alert(r.msg);
  if (r.ok) loadMsgs();
}

/* 公告 */
async function addAnn() {
  const v = document.getElementById('annInput').value.trim();
  if (!v) { alert('请输入公告内容'); return; }
  const r = await api('add_ann', { content: v });
  alert(r.msg);
  if (r.ok) document.getElementById('annInput').value = '';
}

/* 数据库初始化 / 修复 */
async function initDb() {
  $('#dbResult').innerHTML = '<div class="empty">正在检查 / 修复数据表……</div>';
  const r = await api('init_db');
  if (r.ok) {
    $('#dbResult').innerHTML = '<div class="ok" style="line-height:1.7">'
      + esc(r.log.join('<br>')) + '</div>';
  } else {
    $('#dbResult').innerHTML = '<div class="bad">' + esc(r.msg) + '</div>';
  }
}

/* 初始加载 */
loadUsers();
<?php else: ?>
async function login() {
  const pass = document.getElementById('adminPass').value;
  const fd = new FormData();
  fd.append('action', 'login');
  fd.append('pass', pass);
  try {
    const res = await fetch('admin.php', { method: 'POST', body: fd });
    const data = await res.json();
    if (data.ok) location.reload();
    else document.getElementById('adminMsg').textContent = data.msg;
  } catch (e) {
    document.getElementById('adminMsg').textContent = '网络错误，请重试';
  }
}
<?php endif; ?>
</script>

<footer style="margin-top:32px;padding:14px 18px;text-align:center;font-size:12px;color:#5b648a;border-top:1px solid #2a3554">
  关于作者 · B 站：<b style="color:#8d97b3">雨辰pwp</b> · QQ：<b style="color:#8d97b3">3921175267</b> · 全能开发：<b style="color:#8d97b3">ds-v4f</b>
  <br>觉得好用的话，不妨加作者 QQ 发个红包，请作者吃下一个疯狂星期四 QAQ 🙏
</footer>
</body>
</html>
