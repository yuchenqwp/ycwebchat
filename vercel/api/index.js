/**
 * Vercel Node.js 适配器
 * 部署：把整个 vercel/ 目录作为 Vercel 项目根目录（或把 api/ 放到项目根目录）。
 *
 * 需要的环境变量：
 *   DATABASE_URL 或 POSTGRES_URL：PostgreSQL 连接串（Vercel Postgres / Neon / Supabase 均可）
 *   BLOB_READ_WRITE_TOKEN：Vercel Blob 读写 token（图片上传）
 *   SESSION_SECRET（强烈建议设置）
 *   ADMIN_PASS（后台密码，默认 Xjs20120707）
 *   SITE_NAME（站点名，默认 简易聊天室）
 */
const fs = require('fs');
const path = require('path');
const Busboy = require('busboy');
const { Pool } = require('pg');
const { put: blobPut, del: blobDel } = require('@vercel/blob');

// ---------------- Go WASM 启动 ----------------
let go;
let ready;

async function initGo() {
  if (!ready) {
    ready = (async () => {
      require('./wasm_exec.js'); // 会设置 globalThis.Go
      const wasmPath = path.join(__dirname, 'main.wasm');
      const wasmBytes = fs.readFileSync(wasmPath);
      go = new globalThis.Go();
      const result = await WebAssembly.instantiate(wasmBytes, go.importObject);
      const instance = result.instance || result; // 兼容 Node 24 / 不同运行时
      go.run(instance); // 不 await：Go 程序会常驻
    })();
  }
  await ready;
}

// ---------------- PostgreSQL 数据层 ----------------
const pool = new Pool({
  connectionString: process.env.DATABASE_URL || process.env.POSTGRES_URL,
  ssl: process.env.PGSSLMODE === 'disable' ? false : { rejectUnauthorized: false },
  max: 1,
});

function toPg(sql) {
  let i = 0;
  return sql.replace(/\?/g, () => '$' + (++i));
}

async function initDB() {
  const stmts = [
    `CREATE TABLE IF NOT EXISTS users (
      id BIGSERIAL PRIMARY KEY,
      contact TEXT NOT NULL UNIQUE,
      password TEXT NOT NULL,
      nickname TEXT NOT NULL,
      created_at BIGINT NOT NULL,
      last_ip TEXT,
      last_seen BIGINT,
      reg_ip TEXT
    )`,
    `CREATE TABLE IF NOT EXISTS messages (
      id BIGSERIAL PRIMARY KEY,
      user_id BIGINT NOT NULL,
      type TEXT NOT NULL DEFAULT 'text',
      content TEXT,
      recalled INTEGER NOT NULL DEFAULT 0,
      deleted INTEGER NOT NULL DEFAULT 0,
      created_at BIGINT NOT NULL
    )`,
    `CREATE INDEX IF NOT EXISTS idx_messages_created ON messages(created_at)`,
    `CREATE INDEX IF NOT EXISTS idx_messages_user ON messages(user_id)`,
    `CREATE TABLE IF NOT EXISTS bans (
      id BIGSERIAL PRIMARY KEY,
      type TEXT NOT NULL,
      target TEXT NOT NULL,
      reason TEXT,
      banned_at BIGINT NOT NULL,
      until BIGINT
    )`,
    `CREATE UNIQUE INDEX IF NOT EXISTS uq_bans_type_target ON bans(type, target)`,
    `CREATE TABLE IF NOT EXISTS forbidden_words (
      id BIGSERIAL PRIMARY KEY,
      word TEXT NOT NULL UNIQUE
    )`,
    `CREATE TABLE IF NOT EXISTS announcements (
      id BIGSERIAL PRIMARY KEY,
      content TEXT NOT NULL,
      created_at BIGINT NOT NULL
    )`,
    `CREATE TABLE IF NOT EXISTS friends (
      user_id BIGINT NOT NULL,
      friend_id BIGINT NOT NULL,
      created_at BIGINT NOT NULL,
      PRIMARY KEY (user_id, friend_id)
    )`,
    `CREATE TABLE IF NOT EXISTS settings (
      key TEXT PRIMARY KEY,
      value TEXT
    )`,
  ];
  for (const sql of stmts) {
    await pool.query(sql);
  }
  return { ok: true };
}

async function dbAll(sql, paramsJSON) {
  const params = JSON.parse(paramsJSON || '[]');
  const res = await pool.query(toPg(sql), params);
  return res.rows || [];
}

async function dbExec(sql, paramsJSON) {
  const params = JSON.parse(paramsJSON || '[]');
  const res = await pool.query(toPg(sql), params);
  return { changes: res.rowCount || 0, lastId: 0 };
}

// ---------------- Vercel Blob 图片存储 ----------------
async function filePut(name, mime, base64) {
  const data = Buffer.from(base64, 'base64');
  const blob = await blobPut(name, data, { access: 'public', contentType: mime });
  return { url: blob.url };
}

async function fileDelete(url) {
  if (!url || url.startsWith('data:')) return { ok: true };
  try { await blobDel(url); } catch (e) { /* 已删除可忽略 */ }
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

// ---------------- 请求解析 ----------------
function readBody(req) {
  return new Promise((resolve, reject) => {
    const chunks = [];
    req.on('data', c => chunks.push(c));
    req.on('end', () => resolve(Buffer.concat(chunks).toString('utf8')));
    req.on('error', reject);
  });
}

function parseMultipart(req) {
  return new Promise((resolve, reject) => {
    const bb = Busboy({ headers: req.headers, limits: { fileSize: 45 * 1024 * 1024, files: 1 } });
    const fields = {};
    const files = {};
    bb.on('field', (name, val) => {
      if (['image_url', 'image_size', 'image_type'].includes(name)) return;
      fields[name] = val;
    });
    bb.on('file', (name, file, info) => {
      const chunks = [];
      file.on('data', c => chunks.push(c));
      file.on('limit', () => reject(new Error('文件过大')));
      file.on('end', () => {
        const buf = Buffer.concat(chunks);
        files[name] = {
          name: info.filename || 'upload',
          type: info.mimeType || 'application/octet-stream',
          size: buf.length,
          data_base64: buf.toString('base64'),
        };
      });
      file.on('error', reject);
    });
    bb.on('close', () => resolve({ fields, files }));
    bb.on('error', reject);
    req.pipe(bb);
  });
}

// ---------------- 主处理函数 ----------------
module.exports = async function handler(req, res) {
  globalThis.__yc_env_get = (name) => {
    const v = process.env[name];
    return v == null ? '' : String(v);
  };
  await initGo();

  const method = (req.method || 'GET').toUpperCase();
  const url = new URL(req.url, `http://${req.headers.host || 'localhost'}`);
  const headers = {};
  for (const k of Object.keys(req.headers)) headers[k.toLowerCase()] = String(req.headers[k]);

  let body = { fields: {}, files: {} };
  if (method === 'POST') {
    const ct = (req.headers['content-type'] || '').toLowerCase();
    try {
      if (ct.includes('multipart/form-data')) {
        body = await parseMultipart(req);
      } else {
        const text = await readBody(req);
        for (const [k, v] of new URLSearchParams(text)) {
          if (['image_url', 'image_size', 'image_type'].includes(k)) continue;
          body.fields[k] = v;
        }
      }
    } catch (e) {
      res.statusCode = 200;
      res.setHeader('Content-Type', 'application/json; charset=utf-8');
      res.end(JSON.stringify({ ok: false, msg: '请求解析失败：' + (e && e.message ? e.message : e) }));
      return;
    }
  }

  const ip = (headers['x-forwarded-for'] || '').split(',')[0].trim();
  const country = headers['cf-ipcountry'] || headers['x-vercel-ip-country'] || '';
  const geo = country ? { country: String(country).toUpperCase(), proxy: false } : null;

  const reqObj = {
    method,
    path: url.pathname,
    query: url.searchParams.toString(),
    headers,
    client_ip: ip,
    geo,
    body,
  };

  // 把 JS 函数注入 globalThis，供 Go wasm 调用。
  globalThis.__yc_db_init = () => initDB().then(r => JSON.stringify(r));
  globalThis.__yc_db_all = (sql, paramsJSON) => dbAll(sql, paramsJSON).then(r => JSON.stringify(r));
  globalThis.__yc_db_exec = (sql, paramsJSON) => dbExec(sql, paramsJSON).then(r => JSON.stringify(r));
  globalThis.__yc_file_put = (name, mime, b64) => filePut(name, mime, b64).then(r => JSON.stringify(r));
  globalThis.__yc_file_delete = (url) => fileDelete(url).then(r => JSON.stringify(r));
  globalThis.__yc_geo_lookup = (ip) => geoLookup(ip).then(r => JSON.stringify(r));

  const result = await globalThis.__yc_handleRequest(JSON.stringify(reqObj));
  const resp = JSON.parse(result);
  res.statusCode = resp.status || 200;
  for (const [k, v] of Object.entries(resp.headers || {})) {
    res.setHeader(k, v);
  }
  res.end(resp.body || '');
};
