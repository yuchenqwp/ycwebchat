# ycwebchat

一个轻量网页聊天室，已重构为 **Go**，支持三种部署方式：

- **传统服务器**：Go 原生 `net/http` + MySQL + 本地 `uploads/` 目录
- **Cloudflare Workers**：Go 编译为 WASM + D1 数据库 + R2 图片存储
- **Vercel**：Go 编译为 WASM + PostgreSQL + Vercel Blob 图片存储

## 目录结构

```
go/
  main_wasm.go         wasm 入口（仅 js/wasm 构建）
  app/                 业务逻辑：路由、登录注册、消息、好友、后台
  store/               存储抽象（MySQL / JS 桥接 D1 / Postgres）
  jsutil/              syscall/js Promise 等待工具
  cmd/server/          传统服务器部署入口（net/http + MySQL）
workers/               Cloudflare Workers 适配器
vercel/                Vercel 适配器（Node serverless）
build.sh / build.ps1   一键编译并同步 wasm 文件
```

## 一、传统服务器部署（MySQL）

### 1. 准备 MySQL

创建数据库（默认名 `ycwebchat`，可改）：

```sql
CREATE DATABASE ycwebchat DEFAULT CHARSET=utf8mb4;
```

### 2. 运行

```bash
cd go
go build -o ycwebchat-server ./cmd/server
./ycwebchat-server
```

环境变量：

| 变量 | 默认值 | 说明 |
|---|---|---|
| `ADDR` | `:8080` | HTTP 监听地址 |
| `DB_DSN` | 见下方说明 | 完整 MySQL DSN |
| `DB_HOST` | `127.0.0.1` | 未设置 `DB_DSN` 时使用 |
| `DB_PORT` | `3306` | 未设置 `DB_DSN` 时使用 |
| `DB_NAME` | `ycwebchat` | 未设置 `DB_DSN` 时使用 |
| `DB_USER` | `root` | 未设置 `DB_DSN` 时使用 |
| `DB_PASS` | 空 | 未设置 `DB_DSN` 时使用 |
| `UPLOAD_DIR` | `uploads` | 图片保存目录 |
| `SESSION_SECRET` | 开发默认值 | 登录 Cookie 签名密钥，生产务必设置 |
| `ADMIN_PASS` | `Xjs20120707` | 后台 `/admin.php` 管理员密码 |
| `SITE_NAME` | `简易聊天室` | 站点名称 |

`DB_DSN` 示例：

```
DB_DSN='user:pass@tcp(127.0.0.1:3306)/ycwebchat?charset=utf8mb4&parseTime=true'
```

启动后自动建表（幂等），访问 `http://服务器:8080/` 即可。图片保存在本地 `uploads/` 目录，通过 `/uploads/` 路径提供访问。

## 二、编译 WASM（部署 Workers / Vercel 前）

需要本机安装 Go 1.22+：

```bash
./build.sh
# Windows PowerShell:
# ./build.ps1
```

脚本会：
1. `GOOS=js GOARCH=wasm go build` 生成 `workers/main.wasm`
2. 复制 Go 自带的 `wasm_exec.js` 到 `workers/` 和 `vercel/api/`
3. 同步 `main.wasm` 到 `vercel/api/`

## 三、部署到 Cloudflare Workers

1. 安装并登录 wrangler：`npm i -g wrangler`，`wrangler login`
2. 创建 D1 数据库：
   ```bash
   wrangler d1 create ycwebchat
   ```
   把输出的 `database_id` 填入 `workers/wrangler.toml`
3. 创建 R2 图片桶：
   ```bash
   wrangler r2 bucket create ycwebchat-images
   ```
4. 给 R2 桶绑定自定义域名（或设置 `R2_PUBLIC_URL` 为公共访问前缀）
5. 修改 `workers/wrangler.toml` 中的 `SESSION_SECRET` 为随机长字符串
6. 部署：
   ```bash
   cd workers
   wrangler deploy
   ```

**绑定**

| 绑定 | 类型 | 说明 |
|---|---|---|
| `DB` | D1 | 聊天数据库 |
| `IMG` | R2 | 图片存储 |

**环境变量**

| 变量 | 默认值 | 说明 |
|---|---|---|
| `SESSION_SECRET` | 自动随机（重启失效） | 登录 Cookie 签名密钥，务必设置 |
| `ADMIN_PASS` | `Xjs20120707` | 后台密码 |
| `SITE_NAME` | `简易聊天室` | 站点名称 |
| `R2_PUBLIC_URL` | 无 | R2 公共访问域名，如 `https://img.example.com` |

## 四、部署到 Vercel

1. 准备 PostgreSQL 数据库（Vercel Postgres / Neon / Supabase 均可），拿到连接串
2. 准备 Vercel Blob：在 Vercel 项目设置中创建 Blob Store，获得 `BLOB_READ_WRITE_TOKEN`
3. 把 `vercel/` 目录作为 Vercel 项目根目录（或把 `api/` 放到项目根目录）
4. 配置环境变量：
   - `DATABASE_URL` 或 `POSTGRES_URL`：PostgreSQL 连接串
   - `BLOB_READ_WRITE_TOKEN`：Vercel Blob 读写 token
   - `SESSION_SECRET`：随机长字符串
   - `ADMIN_PASS`：后台密码（默认 `Xjs20120707`）
   - `SITE_NAME`：站点名（默认 `简易聊天室`）
5. 部署：`vercel deploy`

## 五、接口与页面

| 路径 | 说明 |
|---|---|
| `/` 或 `/index.php` | 单入口：登录 / 注册 / 聊天室 |
| `/auth.php` | 注册 / 登录接口（POST） |
| `/messages.php` | 消息轮询接口（GET） |
| `/send.php` | 发送文字 / 图片（POST） |
| `/friends.php` | 好友搜索 / 添加 / 列表 / 删除（POST） |
| `/recall.php` | 撤回最新一条消息（POST） |
| `/change_password.php` | 修改密码（POST） |
| `/logout.php` | 退出登录 |
| `/admin.php` | 后台管理（GET 页面，POST 接口） |

## 六、与旧 PHP 版的主要差异

- 语言：PHP + MySQL 已全部替换为 Go
- 会话：由 PHP 服务端 Session 改为 HMAC 签名 Cookie（无状态，适配 serverless）
- 传统服务器：Go `net/http` + MySQL + 本地 `uploads/`
- CF Workers：D1（SQLite）+ R2
- Vercel：PostgreSQL + Vercel Blob
- 站点开关：`settings` 表，不再用文件
- 地理围栏：优先使用平台请求头 `CF-IPCountry` / `x-vercel-ip-country`，取不到时回退到 `ipapi.co`（失败放行）
- 后台限速 / 高频封禁：进程内存实现（serverless 隔离级，尽力而为）

## 七、本地开发

### 传统服务器模式

```bash
cd go
go run ./cmd/server
```

### Workers 模式

```bash
./build.sh
cd workers && wrangler dev
```

### Vercel 模式

```bash
./build.sh
cd vercel && vercel dev
```

> 注意：`vercel dev` 需要本地有 `main.wasm` 与 `wasm_exec.js`（先运行 `./build.sh`）。
