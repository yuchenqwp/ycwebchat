/**
 * Cloudflare Workers 适配器
 * 运行方式：`npx wrangler dev` / `npx wrangler deploy`
 *
 * 需要的绑定：
 *   DB = D1 数据库
 *   IMG = R2 图片桶（图片保存）
 * 环境变量：
 *   SESSION_SECRET（强烈建议设置，否则重启后登录态失效）
 *   ADMIN_PASS（后台密码，默认 Xjs20120707）
 *   R2_PUBLIC_URL（R2 公共访问域名，例如 https://img.example.com）
 */
import wasm from './main.wasm';
import './wasm_exec.js';

let go;
let ready;

async function initGo() {
  if (!ready) {
    ready = (async () => {
      go = new globalThis.Go();
      const result = await WebAssembly.instantiate(wasm, go.importObject);
      const instance = result.instance || result; // 兼容 Node 24 / 不同运行时
      go.run(instance); // 不 await：Go 程序会常驻
    })();
  }
  await ready;
}

function bytesToBase64(bytes) {
  let bin = '';
  const chunk = 0x8000;
  for (let i = 0; i < bytes.length; i += chunk) {
    bin += String.fromCharCode.apply(null, bytes.subarray(i, i + chunk));
  }
  return btoa(bin);
}

function base64ToBytes(b64) {
  const bin = atob(b64);
  const bytes = new Uint8Array(bin.length);
  for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
  return bytes;
}

async function initDB(env) {
  const stmts = [
    `CREATE TABLE IF NOT EXISTS users (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      contact TEXT NOT NULL UNIQUE,
      password TEXT NOT NULL,
      nickname TEXT NOT NULL,
      created_at INTEGER NOT NULL,
      last_ip TEXT,
      last_seen INTEGER,
      reg_ip TEXT
    )`,
    `CREATE TABLE IF NOT EXISTS messages (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      user_id INTEGER NOT NULL,
      type TEXT NOT NULL DEFAULT 'text',
      content TEXT,
      recalled INTEGER NOT NULL DEFAULT 0,
      deleted INTEGER NOT NULL DEFAULT 0,
      created_at INTEGER NOT NULL
    )`,
    `CREATE INDEX IF NOT EXISTS idx_messages_created ON messages(created_at)`,
    `CREATE INDEX IF NOT EXISTS idx_messages_user ON messages(user_id)`,
    `CREATE TABLE IF NOT EXISTS bans (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      type TEXT NOT NULL,
      target TEXT NOT NULL,
      reason TEXT,
      banned_at INTEGER NOT NULL,
      until INTEGER,
      UNIQUE(type, target)
    )`,
    `CREATE TABLE IF NOT EXISTS forbidden_words (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      word TEXT NOT NULL UNIQUE
    )`,
    `CREATE TABLE IF NOT EXISTS announcements (
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      content TEXT NOT NULL,
      created_at INTEGER NOT NULL
    )`,
    `CREATE TABLE IF NOT EXISTS friends (
      user_id INTEGER NOT NULL,
      friend_id INTEGER NOT NULL,
      created_at INTEGER NOT NULL,
      PRIMARY KEY (user_id, friend_id)
    )`,
    `CREATE TABLE IF NOT EXISTS settings (
      key TEXT PRIMARY KEY,
      value TEXT
    )`,
  ];
  for (const sql of stmts) {
    await env.DB.prepare(sql).run();
  }
  return { ok: true };
}

async function dbAll(env, sql, paramsJSON) {
  const params = JSON.parse(paramsJSON || '[]');
  let stmt = env.DB.prepare(sql);
  if (params.length) stmt = stmt.bind(...params);
  const res = await stmt.all();
  return (res.results || []);
}

async function dbExec(env, sql, paramsJSON) {
  const params = JSON.parse(paramsJSON || '[]');
  let stmt = env.DB.prepare(sql);
  if (params.length) stmt = stmt.bind(...params);
  const res = await stmt.run();
  const meta = res.meta || {};
  return { changes: meta.changes || meta.rows_written || 0, lastId: meta.last_row_id || 0 };
}

async function filePutBytes(env, name, mime, data) {
  await env.IMG.put(name, data, { httpMetadata: { contentType: mime } });
  const base = (env.R2_PUBLIC_URL || '').replace(/\/$/, '');
  return { url: base ? `${base}/${name}` : name };
}

async function filePut(env, name, mime, base64) {
  return filePutBytes(env, name, mime, base64ToBytes(base64));
}

async function fileDelete(env, url) {
  if (!url || url.startsWith('data:')) return { ok: true };
  const key = url.split('/').pop();
  if (!key) return { ok: true };
  await env.IMG.delete(key);
  return { ok: true };
}

async function geoLookup(ip) {
  try {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 2000);
    const res = await fetch(`https://ipapi.co/${ip}/json/`, {
      headers: { 'User-Agent': 'chat/1.0' },
      signal: controller.signal,
    });
    clearTimeout(timer);
    if (!res.ok) return {};
    const j = await res.json();
    return { country: j.country_code || '', proxy: !!(j.proxy || j.hosting) };
  } catch (e) {
    return {};
  }
}

async function handleRequest(req, env) {
  const url = new URL(req.url);
  const headers = {};
  for (const [k, v] of req.headers.entries()) headers[k.toLowerCase()] = v;

  const body = { fields: {}, files: {} };
  if (req.method.toUpperCase() === 'POST') {
    const ct = (req.headers.get('content-type') || '').toLowerCase();
    if (ct.includes('application/x-www-form-urlencoded')) {
      const text = await req.text();
      for (const [k, v] of new URLSearchParams(text)) {
        if (['image_url', 'image_size', 'image_type'].includes(k)) continue;
        body.fields[k] = v;
      }
    } else if (ct.includes('multipart/form-data')) {
      const fd = await req.formData();
      for (const [k, v] of fd.entries()) {
        if (v && typeof v === 'object' && typeof v.arrayBuffer === 'function') {
          const buf = new Uint8Array(await v.arrayBuffer());
          if (k === 'image') {
            // 直接上传到 R2，避免把大文件 base64 传进 Go WASM（节省内存）。
            const allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
            if (!allowed.includes(v.type || '')) {
              return new Response(JSON.stringify({ ok: false, msg: '仅支持 JPG / PNG / GIF / WEBP 图片' }), {
                status: 200,
                headers: { 'Content-Type': 'application/json; charset=utf-8' },
              });
            }
            if (buf.length > 40 * 1024 * 1024) {
              return new Response(JSON.stringify({ ok: false, msg: '图片过大（最大 40MB）' }), {
                status: 200,
                headers: { 'Content-Type': 'application/json; charset=utf-8' },
              });
            }
            const name = 'img_' + crypto.randomUUID().replace(/-/g, '') + '.' + (v.type === 'image/jpeg' ? 'jpg' : v.type === 'image/png' ? 'png' : v.type === 'image/gif' ? 'gif' : 'webp');
            let uploaded;
            try {
              uploaded = await filePutBytes(env, name, v.type, buf);
            } catch (e) {
              return new Response(JSON.stringify({ ok: false, msg: '图片保存失败：' + (e && e.message ? e.message : e) }), {
                status: 200,
                headers: { 'Content-Type': 'application/json; charset=utf-8' },
              });
            }
            body.fields['image_url'] = uploaded.url;
            body.fields['image_size'] = String(buf.length);
            body.fields['image_type'] = v.type;
          } else {
            body.files[k] = {
              name: v.name || 'upload',
              type: v.type || 'application/octet-stream',
              size: buf.length,
              data_base64: bytesToBase64(buf),
            };
          }
        } else {
          if (['image_url', 'image_size', 'image_type'].includes(k)) continue;
          body.fields[k] = String(v == null ? '' : v);
        }
      }
    } else {
      const text = await req.text();
      for (const [k, v] of new URLSearchParams(text)) {
        if (['image_url', 'image_size', 'image_type'].includes(k)) continue;
        body.fields[k] = v;
      }
    }
  }

  const ip = (headers['cf-connecting-ip'] || (headers['x-forwarded-for'] || '').split(',')[0] || '').trim();
  const country = headers['cf-ipcountry'] || headers['x-vercel-ip-country'] || '';
  const geo = country ? { country: String(country).toUpperCase(), proxy: false } : null;

  const reqObj = {
    method: req.method.toUpperCase(),
    path: url.pathname,
    query: url.searchParams.toString(),
    headers,
    client_ip: ip,
    geo,
    body,
  };

  const result = await globalThis.__yc_handleRequest(JSON.stringify(reqObj));
  const resp = JSON.parse(result);
  const respHeaders = {};
  for (const [k, v] of Object.entries(resp.headers || {})) respHeaders[k] = v;
  return new Response(resp.body || '', { status: resp.status || 200, headers: respHeaders });
}

export default {
  async fetch(req, env) {
    globalThis.__yc_env = env;
    globalThis.__yc_env_get = (name) => {
      const v = env[name] || globalThis[name];
      return v == null ? '' : String(v);
    };
    await initGo();

    globalThis.__yc_db_init = () => Promise.resolve(initDB(env)).then(r => JSON.stringify(r));
    globalThis.__yc_db_all = (sql, paramsJSON) => dbAll(env, sql, paramsJSON).then(r => JSON.stringify(r));
    globalThis.__yc_db_exec = (sql, paramsJSON) => dbExec(env, sql, paramsJSON).then(r => JSON.stringify(r));
    globalThis.__yc_file_put = (name, mime, b64) => filePut(env, name, mime, b64).then(r => JSON.stringify(r));
    globalThis.__yc_file_delete = (url) => fileDelete(env, url).then(r => JSON.stringify(r));
    globalThis.__yc_geo_lookup = (ip) => geoLookup(ip).then(r => JSON.stringify(r));

    return handleRequest(req, env);
  },
};
