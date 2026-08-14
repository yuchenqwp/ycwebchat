<?php
/**
 * 单入口聊天系统
 * 未登录 → 登录/注册页；已登录 → 聊天室。退出用 ?logout=1。
 * 全程只访问本文件，避免单独导航 chat.php 触发主机 403。
 */
require_once __DIR__ . '/config.php';

// 退出处理
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: index.php');
    exit;
}

$user = current_user();
$loggedIn = $user !== null;

// 地理围栏：仅中国大陆（不含港澳台），拦截代理（失败放行）
$ip = get_client_ip();
$geoBlock = geo_guard($ip);            // null=放行，string=拒绝原因
$siteClosed = is_site_closed();        // 闭关锁国

// 被地理围栏拦截 → 直接显示拦截页，不渲染聊天/登录
if ($geoBlock !== null) {
    header('Content-Type: text/html; charset=utf-8');
    ?>
    <!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0"><title>访问受限</title>
    <style>body{margin:0;background:#0f1729;color:#e6e9f0;font-family:system-ui,"PingFang SC","Microsoft YaHei",sans-serif;
      display:flex;align-items:center;justify-content:center;min-height:100vh;text-align:center}
      .box{max-width:90vw;padding:30px}</style></head>
    <body><div class="box"><h2 style="color:#f87171">🚫 访问受限</h2>
    <p style="color:#aeb6cf"><?php echo htmlspecialchars($geoBlock); ?></p></div></body></html>
    <?php
    exit;
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>简易聊天室</title>
<style>
  :root { color-scheme: dark; }
  * { box-sizing: border-box; }
  body { margin: 0; background: #0f1729; color: #e6e9f0;
    font-family: system-ui, "PingFang SC", "Microsoft YaHei", sans-serif; }

  /* ---- 登录/注册 ---- */
  #authWrap { min-height: 100vh; display: flex; align-items: center; justify-content: center; }
  .card { width: 360px; max-width: 92vw; background: #1a2238; border: 1px solid #2a3554;
    border-radius: 14px; padding: 28px 26px; box-shadow: 0 10px 40px rgba(0,0,0,.4); }
  h1 { font-size: 22px; margin: 0 0 4px; }
  .sub { color: #8d97b3; font-size: 13px; margin-bottom: 20px; }
  .tabs { display: flex; gap: 8px; margin-bottom: 18px; }
  .tab { flex: 1; text-align: center; padding: 9px; border-radius: 9px; cursor: pointer;
    background: #232c47; color: #aeb6cf; font-size: 14px; }
  .tab.active { background: #3b82f6; color: #fff; font-weight: 600; }
  label { display: block; font-size: 13px; color: #aeb6cf; margin: 12px 0 6px; }
  input { width: 100%; padding: 11px 12px; border-radius: 9px; border: 1px solid #2f3a5c;
    background: #0f1729; color: #e6e9f0; font-size: 14px; outline: none; }
  input:focus { border-color: #3b82f6; }
  .btn { width: 100%; margin-top: 20px; padding: 12px; border: none; border-radius: 9px;
    background: #3b82f6; color: #fff; font-size: 15px; font-weight: 600; cursor: pointer; }
  .btn:hover { background: #2f6fd6; }
  .btn:disabled { opacity: .6; cursor: default; }
  .msg { margin-top: 14px; font-size: 13px; min-height: 18px; }
  .msg.ok { color: #4ade80; }
  .msg.err { color: #f87171; }

  /* ---- 聊天室 ---- */
  #chatWrap { height: 100vh; display: flex; flex-direction: column; }
  header { padding: 13px 18px; background: #1a2238; border-bottom: 1px solid #2a3554;
    display: flex; align-items: center; justify-content: space-between; }
  header .who { font-size: 15px; font-weight: 600; }
  header .who .contact { color: #8d97b3; font-weight: 400; font-size: 13px; margin-left: 6px; }
  header a { color: #8d97b3; text-decoration: none; font-size: 13px; }
  header a:hover { color: #f87171; }
  #messages { flex: 1; overflow-y: auto; padding: 18px; display: flex; flex-direction: column; gap: 12px; }
  .row { display: flex; flex-direction: column; max-width: 78%; }
  .row.me { align-self: flex-end; align-items: flex-end; }
  .row.other { align-self: flex-start; align-items: flex-start; }
  .meta { font-size: 12px; color: #8d97b3; margin: 0 4px 4px; }
  .bubble { padding: 9px 13px; border-radius: 13px; font-size: 14px; line-height: 1.5;
    word-break: break-word; white-space: pre-wrap; }
  .row.me .bubble { background: #3b82f6; color: #fff; border-bottom-right-radius: 4px; }
  .row.other .bubble { background: #232c47; color: #e6e9f0; border-bottom-left-radius: 4px; }
  .row .bubble img { max-width: 260px; max-height: 320px; border-radius: 8px; display: block; cursor: zoom-in; }
  .time { font-size: 11px; color: #5b648a; margin: 2px 4px 0; }
  /* 撤回 / 管理员删除：居中、低调的系统样式 */
  .row.recalled, .row.deleted { align-self: center; max-width: 92%; }
  .row.recalled .bubble, .row.deleted .bubble { background: transparent !important; color: #8d97b3; font-size: 12px;
    text-align: center; box-shadow: none; padding: 2px 8px; }
  .recall-text, .del-text { font-style: normal; }
  /* 加载更多按钮 + 图片占位（点击才加载，避免卡顿） */
  .load-more { align-self: center; margin: 2px auto 10px; padding: 7px 18px; border-radius: 18px;
    border: 1px solid #2f3a5c; background: #232c47; color: #aeb6cf; font-size: 13px; cursor: pointer; }
  .load-more:hover { background: #2c3658; color: #fff; }
  .img-ph { display: block; width: 100%; padding: 14px; border: 1px dashed #3a4a6e;
    border-radius: 8px; background: #1a2238; color: #aeb6cf; font-size: 13px; cursor: pointer; }
  .img-ph:hover { background: #232c47; color: #fff; }
  .img-ph.expired { cursor: not-allowed; color: #5b648a; border-color: #2a3554; }
  /* @提及高亮 */
  .mention { color: #fb923c; font-weight: 600; }
  footer { padding: 12px 14px; background: #1a2238; border-top: 1px solid #2a3554;
    display: flex; gap: 10px; align-items: center; }
  #text { flex: 1; resize: none; height: 42px; padding: 10px 12px; border-radius: 10px;
    border: 1px solid #2f3a5c; background: #0f1729; color: #e6e9f0; font-size: 14px; outline: none; }
  #text:focus { border-color: #3b82f6; }
  #charCount { font-size: 11px; color: #5b648a; margin-left: 8px; }
  .icon-btn { width: 42px; height: 42px; flex: none; border: 1px solid #2f3a5c; border-radius: 10px;
    background: #232c47; color: #aeb6cf; font-size: 20px; cursor: pointer; display: flex;
    align-items: center; justify-content: center; }
  .icon-btn:hover { background: #2c3658; color: #fff; }
  #send { background: #3b82f6; color: #fff; border: none; font-weight: 600; }
  #send:hover { background: #2f6fd6; }
  #send:disabled, .icon-btn:disabled { opacity: .5; cursor: default; }
  #preview { display: none; padding: 8px 14px; background: #161e36; border-top: 1px solid #2a3554;
    align-items: center; gap: 10px; }
  #preview img { max-height: 56px; border-radius: 6px; }
  #preview button { margin-left: auto; background: none; border: none; color: #f87171; cursor: pointer; font-size: 13px; }
  #lightbox { display: none; position: fixed; inset: 0; background: rgba(0,0,0,.85);
    align-items: center; justify-content: center; z-index: 99; cursor: zoom-out; }
  #lightbox img { max-width: 92vw; max-height: 92vh; border-radius: 8px; }
  [hidden] { display: none !important; }

  /* 闭站横幅 */
  .closed-bar { background: #3a1d1d; color: #f87171; padding: 8px 16px; font-size: 13px;
    border-bottom: 1px solid #5a2a2a; text-align: center; }

  /* 公告条：单行省略 */
  .ann-bar { background: #2a2140; color: #d8b4fe; padding: 8px 16px; font-size: 13px;
    border-bottom: 1px solid #3a2a5a; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

  /* ---- 更多按钮 / 弹窗 ---- */
  .more-btn { margin-left: 10px; background: #232c47; color: #aeb6cf; border: 1px solid #2f3a5c;
    border-radius: 8px; padding: 4px 10px; font-size: 13px; cursor: pointer; }
  .more-btn:hover { background: #2c3658; color: #fff; }
  .modal { position: fixed; inset: 0; background: rgba(0,0,0,.6);
    display: flex; align-items: center; justify-content: center; z-index: 100; }
  .modal-box { width: 340px; max-width: 92vw; max-height: 80vh; overflow-y: auto; background: #1a2238; border: 1px solid #2a3554;
    border-radius: 14px; padding: 20px; }
  .modal-head { display: flex; align-items: center; justify-content: space-between;
    margin-bottom: 14px; font-size: 16px; font-weight: 600; }
  .modal-x { background: none; border: none; color: #8d97b3; font-size: 18px; cursor: pointer; }
  .mbtn { display: block; width: 100%; text-align: left; margin: 8px 0; padding: 12px 14px;
    border: 1px solid #2f3a5c; border-radius: 10px; background: #232c47; color: #e6e9f0;
    font-size: 14px; cursor: pointer; }
  .mbtn:hover { background: #2c3658; }
  .mbtn.primary { background: #3b82f6; border-color: #3b82f6; text-align: center; font-weight: 600; }
  .mbtn.primary:hover { background: #2f6fd6; }
  .modal-box label { display: block; font-size: 13px; color: #aeb6cf; margin: 10px 0 6px; }
  .modal-box input { width: 100%; padding: 10px 12px; border-radius: 9px; border: 1px solid #2f3a5c;
    background: #0f1729; color: #e6e9f0; font-size: 14px; outline: none; }
  .online-item { padding: 8px 4px; border-bottom: 1px solid #232c47; font-size: 14px; cursor: pointer; }
  .online-item:hover { color: #3b82f6; }
</style>
</head>
<body>

<!-- ============ 登录 / 注册 ============ -->
<div id="authWrap" <?php echo $loggedIn ? 'hidden' : ''; ?>>
  <div class="card">
    <h1>简易聊天室</h1>
    <div class="sub">一个简单的网页聊天系统</div>
    <div class="tabs">
      <div class="tab active" id="tabLogin" onclick="switchTab('login')">登录</div>
      <div class="tab" id="tabReg" onclick="switchTab('reg')">注册</div>
    </div>
    <form id="form" onsubmit="return submitForm(event)">
      <label>联系方式</label>
      <input id="contact" maxlength="120" placeholder="手机号 / 邮箱" autocomplete="username" required>
      <div id="nickRow" style="display:none">
        <label>昵称</label>
        <input id="nickname" maxlength="60" placeholder="你想显示的称呼" autocomplete="nickname">
      </div>
      <label>密码</label>
      <input id="password" type="password" maxlength="72" placeholder="密码" autocomplete="current-password" required>
      <button class="btn" id="btn" type="submit">登录</button>
      <div class="msg" id="msg"></div>
    </form>
    <div style="margin-top:16px;text-align:center;font-size:12px;color:#5b648a">
      <a href="javascript:void(0)" onclick="openAbout()" style="color:#8d97b3;text-decoration:none">ℹ️ 关于作者</a>
      · 作者 B 站：雨辰pwp · QQ：3921175267
    </div>
  </div>
</div>

<!-- ============ 聊天室 ============ -->
<div id="chatWrap" <?php echo $loggedIn ? '' : 'hidden'; ?>>
  <header>
    <div class="who">
      <?php if ($loggedIn): ?>
        <span class="nick"><?php echo htmlspecialchars($user['nickname']); ?></span>
        <span class="contact"><?php echo htmlspecialchars($user['contact']); ?></span>
        <button id="moreBtn" class="more-btn" onclick="openMore()">更多 ▾</button>
      <?php endif; ?>
    </div>
    <a href="?logout=1">退出</a>
  </header>
  <?php if ($loggedIn && $siteClosed): ?>
  <div class="closed-bar">🔒 站点已关闭（闭关锁国中），暂不可收发消息，仅后台可管理。</div>
  <?php endif; ?>
  <div id="annBar" class="ann-bar" hidden></div>
  <div id="messages"></div>
  <div id="modal" class="modal" hidden>
    <div class="modal-box">
      <div class="modal-head"><span id="modalTitle"></span><button class="modal-x" onclick="closeModal()">✕</button></div>
      <div id="modalBody"></div>
    </div>
  </div>
  <div id="preview">
    <img id="previewImg" alt="预览">
    <span id="previewName" style="font-size:13px;color:#aeb6cf"></span>
    <button onclick="clearImage()">取消</button>
  </div>
  <footer>
    <label class="icon-btn" title="发送图片">🖼️
      <input id="imageInput" type="file" accept="image/*" style="display:none" onchange="onPickImage(event)">
    </label>
    <textarea id="text" maxlength="400" placeholder="输入消息，Enter 发送，Shift+Enter 换行"></textarea>
    <span id="charCount">0/400</span>
    <button class="icon-btn" id="send" title="发送">➤</button>
  </footer>
  <div id="lightbox" onclick="this.style.display='none'"><img id="lightboxImg" alt=""></div>
</div>

<script>
/* ---------- 全局：关于作者弹窗（未登录也可点击） ---------- */
function setModal(title, bodyHtml) {
  document.getElementById('modalTitle').textContent = title;
  document.getElementById('modalBody').innerHTML = bodyHtml;
  document.getElementById('modal').hidden = false;
}
function closeModal() { document.getElementById('modal').hidden = true; }
function openAbout() {
  setModal('关于作者', `
    <div style="line-height:1.8;font-size:14px">
      <p style="margin:0 0 12px;color:#e6e9f0">嗨，这是一套纯 PHP + MySQL 写的轻量网页聊天室。如果你觉得好用的话，不妨加作者 QQ 发个红包，请作者吃下一个疯狂星期四 QAQ 🙏</p>
      <div style="background:#0f1729;border:1px solid #2a3554;border-radius:10px;padding:12px 14px">
        <div style="margin:4px 0"><span style="color:#8d97b3">作者 B 站：</span><b style="color:#3b82f6">雨辰pwp</b></div>
        <div style="margin:4px 0"><span style="color:#8d97b3">作者 QQ：</span><b style="color:#3b82f6">3921175267</b></div>
        <div style="margin:4px 0"><span style="color:#8d97b3">全能开发：</span><b style="color:#3b82f6">ds-v4f</b></div>
      </div>
    </div>
  `);
}
/* ---------- 登录 / 注册 ---------- */
let mode = 'login';
function switchTab(to) {
  mode = to;
  document.getElementById('tabLogin').classList.toggle('active', to === 'login');
  document.getElementById('tabReg').classList.toggle('active', to === 'reg');
  document.getElementById('nickRow').style.display = (to === 'reg') ? 'block' : 'none';
  document.getElementById('btn').textContent = (to === 'login') ? '登录' : '注册';
  document.getElementById('msg').textContent = '';
}
async function submitForm(e) {
  e.preventDefault();
  const btn = document.getElementById('btn');
  const msg = document.getElementById('msg');
  btn.disabled = true; msg.textContent = '处理中…'; msg.className = 'msg';
  const fd = new FormData();
  fd.append('action', mode === 'reg' ? 'register' : 'login');
  fd.append('contact', document.getElementById('contact').value.trim());
  fd.append('password', document.getElementById('password').value);
  if (mode === 'reg') fd.append('nickname', document.getElementById('nickname').value.trim());
  try {
    const data = await api('auth.php', fd);
    msg.textContent = data.msg;
    msg.className = 'msg ' + (data.ok ? 'ok' : 'err');
    if (data.ok) setTimeout(() => location.href = 'index.php', 600);
  } catch (err) {
    msg.textContent = err.message;
    msg.className = 'msg err';
  } finally { btn.disabled = false; }
  return false;
}

/* ---------- 全局请求封装（登录/聊天室都用到，必须始终定义） ---------- */
// 只读取一次响应体：先取 text 再 JSON.parse，避免“body stream already read”
async function parseJson(res) {
  const text = await res.text();
  try { return JSON.parse(text); }
  catch (e) { throw new Error('后端返回非 JSON（可能 403/500 或 PHP 报错）\n' + text); }
}
// 统一的请求封装：所有页面请求都走这里，错误口径一致、只读取一次响应体。
//  - GET：path 直接带参数；POST：传 FormData。
//  - 网络异常 / 解析失败 / HTTP 非 2xx / 业务 ok=false 都抛一个带可读信息的 Error。
async function api(path, fd, method = 'POST') {
  let res;
  try {
    res = await fetch(path, method === 'POST'
      ? { method: 'POST', body: fd || new FormData() }
      : { method: 'GET' });
  } catch (e) {
    throw new Error('无法连接服务器，请确认网址为 ycwebchat.ct.ws 且已联网');
  }
  const data = await parseJson(res);            // 非 JSON 时这里会抛真实错误
  if (!res.ok) {
    throw new Error('服务器返回 ' + res.status + (data && data.msg ? '：' + data.msg : ''));
  }
  if (data && data.ok === false) {
    throw new Error(data.msg || '请求失败');
  }
  return data;
}

/* ---------- 聊天室（仅登录后运行） ---------- */
<?php if ($loggedIn): ?>
const me = <?php echo (int)$user['id']; ?>;
const myNick = <?php echo json_encode($user['nickname'] ?? ''); ?>;
const siteClosed = <?php echo $siteClosed ? 'true' : 'false'; ?>;
let lastId = 0;       // 已加载的最大消息 id（实时轮询用 since=）
let firstId = 0;      // 已加载的最小消息 id（“加载更多”用 before=）
let pendingImage = null;
let currentOnline = [];
let currentAnn = null;
let loadingOlder = false;
const box = document.getElementById('messages');
const rendered = new Map();   // id -> 行 DOM，用于去重与原地更新（防重复/错位）

// 站点关闭 → 禁用输入
if (siteClosed) {
  document.getElementById('text').disabled = true;
  document.getElementById('send').disabled = true;
  document.getElementById('imageInput').disabled = true;
}

/* 顶部“加载更多”按钮 */
function ensureLoadMore() {
  let b = document.getElementById('loadMore');
  if (!b) {
    b = document.createElement('button');
    b.id = 'loadMore'; b.className = 'load-more';
    b.textContent = '点击加载更多';
    b.onclick = loadOlder;
    box.appendChild(b);
  }
  return b;
}
function hideLoadMore() {
  const b = document.getElementById('loadMore');
  if (b) b.style.display = 'none';
}

function escHtml(s) {
  return String(s).replace(/[&<>"']/g, c =>
    ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}
// 把文本中的 @我的昵称 高亮为橙色（仅被@的人会收到 mentioned 标记）
function renderText(content) {
  const safe = escHtml(content);
  if (!myNick) return safe;
  const tok = '@' + escHtml(myNick);
  return safe.split(tok).join('<span class="mention">' + tok + '</span>');
}

function renderMessage(m, prepend) {
  let row = rendered.get(m.id);
  const isNew = !row;
  if (!row) {
    row = document.createElement('div');
    row.dataset.id = m.id;
    const meta = document.createElement('div'); meta.className = 'meta';
    const bubble = document.createElement('div'); bubble.className = 'bubble';
    const time = document.createElement('div'); time.className = 'time';
    row.appendChild(meta); row.appendChild(bubble); row.appendChild(time);
    rendered.set(m.id, row);
    if (prepend) {
      const lm = document.getElementById('loadMore');
      box.insertBefore(row, lm ? lm.nextSibling : box.firstChild);
    } else {
      box.appendChild(row);
    }
    if (m.id > lastId) lastId = m.id;
    if (firstId === 0 || m.id < firstId) firstId = m.id;
  }
  const meta = row.children[0], bubble = row.children[1], time = row.children[2];

  if (m.deleted) {
    row.className = 'row deleted';
    meta.textContent = '';
    bubble.textContent = '管理员已删除一条消息';
    bubble.classList.add('del-text');
    time.textContent = m.created_at;
    return isNew;
  }
  if (m.recalled) {
    row.className = 'row recalled';
    meta.textContent = '';
    bubble.textContent = '用户 ' + m.nickname + ' 已撤回消息';
    bubble.classList.add('recall-text');
    time.textContent = m.created_at;
    return isNew;
  }

  row.className = 'row ' + (m.user_id === me ? 'me' : 'other');
  meta.textContent = m.nickname;
  time.textContent = m.created_at;
  if (m.type === 'image') {
    if (m.expired) {
      // 图片原件已被清理（超过 50 张），无法再加载
      bubble.innerHTML = '';
      const ph = document.createElement('div');
      ph.className = 'img-ph expired';
      ph.textContent = '🖼️ 图片已过期（仅支持查看最新 50 张照片）';
      bubble.appendChild(ph);
    } else if (!row.dataset.imgReady) {
      bubble.innerHTML = '';
      const ph = document.createElement('button');
      ph.className = 'img-ph';
      ph.textContent = '🖼️ 点击加载图片';
      ph.onclick = () => {
        const im = document.createElement('img');
        im.src = m.content; im.loading = 'lazy';
        im.onclick = (e) => { e.stopPropagation(); openLightbox(m.content); };
        ph.replaceWith(im);
        row.dataset.imgReady = '1';
      };
      bubble.appendChild(ph);
    }
  } else {
    if (bubble.innerHTML !== (m.mentioned ? renderText(m.content) : escHtml(m.content))) {
      bubble.innerHTML = m.mentioned ? renderText(m.content) : escHtml(m.content);
    }
  }
  return isNew;
}

async function loadMessages() {
  try {
    const url = lastId > 0 ? 'messages.php?since=' + lastId : 'messages.php';
    const data = await api(url, null, 'GET');
    let added = false;
    if (data.messages.length) data.messages.forEach(m => { if (renderMessage(m, false)) added = true; });
    if (added) box.scrollTop = box.scrollHeight;
    if (typeof data.has_more !== 'undefined') {
      if (data.has_more) {
        const lm = ensureLoadMore();
        box.insertBefore(lm, box.firstChild);
      } else { hideLoadMore(); }
    }
    currentOnline = data.online || [];
    currentAnn = data.announcement || null;
    updateAnnBar();
  } catch (e) {
    showError(e.message);
  }
}

async function loadOlder() {
  if (loadingOlder || firstId === 0) return;
  loadingOlder = true;
  const btn = document.getElementById('loadMore');
  if (btn) btn.textContent = '加载中…';
  const oldH = box.scrollHeight, oldTop = box.scrollTop;
  try {
    const data = await api('messages.php?before=' + firstId, null, 'GET');
    if (!data.messages.length) { hideLoadMore(); }
    else {
      data.messages.slice().reverse().forEach(m => renderMessage(m, true));
      if (data.messages.length < 20) hideLoadMore();
    }
  } catch (e) { showError(e.message); }
  finally {
    loadingOlder = false;
    const b = document.getElementById('loadMore');
    if (b && b.style.display !== 'none') b.textContent = '点击加载更多';
    box.scrollTop = oldTop + (box.scrollHeight - oldH);
  }
}

let _lastErr = '';
function showError(text) {
  if (text === _lastErr) return;
  _lastErr = text;
  let bar = document.getElementById('errBar');
  if (!bar) {
    bar = document.createElement('div');
    bar.id = 'errBar';
    bar.style.cssText = 'position:sticky;top:0;background:#3a1d1d;color:#f87171;'
      + 'padding:8px 14px;font-size:13px;border-bottom:1px solid #5a2a2a;z-index:50;'
      + 'white-space:pre-wrap;';
    box.parentNode.insertBefore(bar, box);
  }
  bar.textContent = '⚠ ' + text;
}
function clearError() { _lastErr = ''; const bar = document.getElementById('errBar'); if (bar) bar.remove(); }
loadMessages();
setInterval(loadMessages, 2500);

async function sendText() {
  const ta = document.getElementById('text');
  const text = ta.value.trim();
  if (!text) return;
  ta.value = '';
  document.getElementById('charCount').textContent = '0/400';
  const fd = new FormData();
  fd.append('text', text);
  try {
    await api('send.php', fd);
    clearError();
    loadMessages();
  } catch (e) { showError(e.message); }
}
function onPickImage(e) {
  const file = e.target.files[0];
  if (!file) return;
  pendingImage = file;
  document.getElementById('previewImg').src = URL.createObjectURL(file);
  document.getElementById('previewName').textContent = file.name;
  document.getElementById('preview').style.display = 'flex';
  e.target.value = '';
}
function clearImage() { pendingImage = null; document.getElementById('preview').style.display = 'none'; }
async function send() {
  if (pendingImage) {
    const fd = new FormData();
    fd.append('image', pendingImage);
    try {
      await api('send.php', fd);
      clearError();
      clearImage();
      loadMessages();
    } catch (e) { showError(e.message); }
  } else { await sendText(); }
}
document.getElementById('send').onclick = send;
document.getElementById('text').addEventListener('keydown', e => {
  if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendText(); }
});
document.getElementById('text').addEventListener('input', e => {
  document.getElementById('charCount').textContent = e.target.value.length + '/400';
});
function openLightbox(src) {
  document.getElementById('lightboxImg').src = src;
  document.getElementById('lightbox').style.display = 'flex';
}

/* ---------- 好友 ---------- */
async function openFriends() {
  setModal('好友', `
    <label>搜索昵称添加好友</label>
    <input id="fSearch" placeholder="输入昵称搜索" oninput="searchFriends()">
    <div id="fResults" style="margin-top:8px;max-height:160px;overflow:auto"></div>
    <h3 style="font-size:14px;margin:16px 0 6px;color:#aeb6cf">我的好友</h3>
    <div id="fList"></div>
  `);
  loadFriends();
}
async function searchFriends() {
  const q = document.getElementById('fSearch').value.trim();
  const boxR = document.getElementById('fResults');
  if (q.length < 1) { boxR.innerHTML = ''; return; }
  const fd = new FormData(); fd.append('action', 'search'); fd.append('q', q);
  let r;
  try { r = await api('friends.php', fd); }
  catch (e) { boxR.innerHTML = '<div class="empty" style="color:#f87171;font-size:13px;padding:8px 0">' + escHtml(e.message) + '</div>'; return; }
  boxR.innerHTML = (r.users || []).map(u =>
    `<div class="online-item">${escHtml(u.nickname)}`
    + (u.is_friend ? ' <span style="color:#4ade80;font-size:12px">已是好友</span>'
       : ` <button class="mini" style="float:right" onclick="addFriend(${u.id})">添加</button>`)
    + `</div>`).join('') || '<div class="empty" style="color:#8d97b3;font-size:13px;padding:8px 0">无结果</div>';
}
async function addFriend(id) {
  const fd = new FormData(); fd.append('action', 'add'); fd.append('friend_id', id);
  try {
    const r = await api('friends.php', fd);
    alert(r.msg);
    if (r.ok) { searchFriends(); loadFriends(); }
  } catch (e) { alert(e.message); }
}
async function loadFriends() {
  const fd = new FormData(); fd.append('action', 'list');
  let r;
  try { r = await api('friends.php', fd); }
  catch (e) { document.getElementById('fList').innerHTML = '<div class="empty" style="color:#f87171;font-size:13px;padding:8px 0">' + escHtml(e.message) + '</div>'; return; }
  document.getElementById('fList').innerHTML = (r.friends || []).map(f =>
    `<div class="online-item">${escHtml(f.nickname)}
       <button class="mini danger" style="float:right" onclick="removeFriend(${f.id})">删除</button>
     </div>`).join('') || '<div class="empty" style="color:#8d97b3;font-size:13px;padding:8px 0">还没有好友</div>';
}
async function removeFriend(id) {
  if (!confirm('确定删除该好友？')) return;
  const fd = new FormData(); fd.append('action', 'remove'); fd.append('friend_id', id);
  try {
    const r = await api('friends.php', fd);
    if (r.ok) loadFriends();
  } catch (e) { alert(e.message); }
}

/* ---------- 更多功能面板（撤回 / 改密 / 公告 / 在线 / 好友 / 关于） ---------- */
function updateAnnBar() {
  const bar = document.getElementById('annBar');
  if (!bar) return;
  if (currentAnn && currentAnn.content) { bar.hidden = false; bar.textContent = '📢 ' + currentAnn.content; }
  else { bar.hidden = true; }
}
function openMore() {
  setModal('更多功能', `
    <button class="mbtn" onclick="recallLatest()">↩ 撤回最新一条消息</button>
    <button class="mbtn" onclick="openPwd()">🔑 修改密码</button>
    <button class="mbtn" onclick="openAnn()">📢 查看公告</button>
    <button class="mbtn" onclick="openOnline()">🟢 在线用户（${currentOnline.length}）</button>
    <button class="mbtn" onclick="openFriends()">👥 好友</button>
    <button class="mbtn" onclick="openAbout()">ℹ️ 关于作者</button>
  `);
}
async function recallLatest() {
  if (!confirm('确定撤回你最新发送的一条消息？')) { closeModal(); return; }
  try {
    const data = await api('recall.php', new FormData());
    alert(data.msg);
    if (data.ok) {
      const row = rendered.get(data.id);
      if (row) {
        row.className = 'row recalled';
        row.children[0].textContent = '';
        row.children[1].textContent = '用户 ' + (data.nickname || myNick) + ' 已撤回消息';
        row.children[1].classList.add('recall-text');
        row.children[2].textContent = '';
      }
      clearError();
    }
  } catch (e) { alert(e.message); }
  closeModal();
}
function openPwd() {
  setModal('修改密码', `
    <label>原密码</label><input id="oldPwd" type="password" autocomplete="current-password">
    <label>新密码（至少 6 位）</label><input id="newPwd" type="password" autocomplete="new-password">
    <button class="mbtn primary" onclick="submitPwd()">提交修改</button>
  `);
}
async function submitPwd() {
  const old = document.getElementById('oldPwd').value;
  const nw = document.getElementById('newPwd').value;
  const fd = new FormData();
  fd.append('old', old); fd.append('new', nw);
  try {
    const data = await api('change_password.php', fd);
    alert(data.msg);
    if (data.ok) closeModal();
  } catch (e) { alert(e.message); }
}
function openAnn() {
  const txt = (currentAnn && currentAnn.content) ? currentAnn.content : '（暂无公告）';
  setModal('公告', `<div style="white-space:pre-wrap;line-height:1.6;font-size:14px">${escHtml(txt)}</div>`);
}
function openOnline() {
  const list = currentOnline.length
    ? currentOnline.map(u => `<div class="online-item" onclick="mentionUser('${escHtml(u.nickname)}')">🟢 ${escHtml(u.nickname)} <span style="float:right;color:#5b648a;font-size:12px">点击@TA</span></div>`).join('')
    : '<div class="empty" style="color:#8d97b3;font-size:13px;padding:8px 0">当前没有在线用户</div>';
  setModal('在线用户（近 5 分钟，点击可@）', list);
}
// 点击在线用户 → 在输入框插入 @昵称 （真正的提及，不是单纯文字）
function mentionUser(nick) {
  const ta = document.getElementById('text');
  ta.value = ta.value + '@' + nick + ' ';
  ta.focus();
  document.getElementById('charCount').textContent = ta.value.length + '/400';
  closeModal();
}
<?php endif; ?>
</script>
</body>
</html>
