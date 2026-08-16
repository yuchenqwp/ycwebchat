// Package app 实现聊天系统的 HTTP 路由与业务逻辑。
// 该包不直接依赖 net/http，请求 / 响应均为普通结构体，方便编译为 wasm 后在 Workers / Vercel 中运行。
package app

import (
	"context"
	"encoding/json"
	"net/url"
	"strings"
	"sync"

	"ycwebchat/store"
)

// Config 应用配置。
type Config struct {
	SiteName      string
	AdminPass     string
	SessionSecret []byte
	MaxImageBytes int64
	// GeoLookup 可选：当请求头无法提供 IP 归属地时，调用该函数在线查询。
	// 返回 nil 表示查询失败 / 放行。
	GeoLookup func(ctx context.Context, ip string) *GeoInfo
}

// GeoInfo IP 归属地信息。
type GeoInfo struct {
	Country string `json:"country"`
	Proxy   bool   `json:"proxy"`
}

// Request 由 JS 适配器从 fetch Request 规范化而来。
type Request struct {
	Method   string            `json:"method"`
	Path     string            `json:"path"`
	Query    string            `json:"query"`
	Headers  map[string]string `json:"headers"`
	ClientIP string            `json:"client_ip"`
	Geo      *GeoInfo          `json:"geo"`
	Body     *RequestBody      `json:"body"`
}

// RequestBody 已解析的表单字段与文件。
type RequestBody struct {
	Fields map[string]string `json:"fields"`
	Files  map[string]*File  `json:"files"`
}

// File 上传的文件。
type File struct {
	Name       string `json:"name"`
	Type       string `json:"type"`
	Size       int    `json:"size"`
	DataBase64 string `json:"data_base64"`
}

// Response 返回给 JS 适配器的响应。
type Response struct {
	Status  int               `json:"status"`
	Headers map[string]string `json:"headers"`
	Body    string            `json:"body"`
}

// App 聊天应用。
type App struct {
	cfg   Config
	store store.Store
	files store.FileStore

	initMu   sync.Mutex
	initDone bool
	initErr  error

	mu        sync.Mutex
	geoCache  map[string]geoCacheEntry
	rate      map[string][]int64
	adminRate map[string]adminRateEntry
}

type geoCacheEntry struct {
	ts  int64
	geo *GeoInfo
}

type adminRateEntry struct {
	count int
	ts    int64
}

// New 创建应用。files 可为 nil（此时图片上传被禁用）。
func New(cfg Config, st store.Store, files store.FileStore) *App {
	if cfg.SiteName == "" {
		cfg.SiteName = "简易聊天室"
	}
	if cfg.AdminPass == "" {
		cfg.AdminPass = "Xjs20120707"
	}
	if cfg.MaxImageBytes <= 0 {
		cfg.MaxImageBytes = 40 * 1024 * 1024
	}
	if cfg.SessionSecret == nil {
		cfg.SessionSecret = []byte("ycwebchat-dev-secret-change-me")
	}
	return &App{
		cfg:       cfg,
		store:     st,
		files:     files,
		geoCache:  map[string]geoCacheEntry{},
		rate:      map[string][]int64{},
		adminRate: map[string]adminRateEntry{},
	}
}

// Handle 处理单个请求。该方法在 js/wasm 下运行于独立 goroutine，允许阻塞等待 JS Promise。
func (a *App) Handle(req *Request) *Response {
	if req == nil {
		return jsonError(400, "请求不能为空")
	}
	if req.Method == "" {
		req.Method = "GET"
	}
	if req.Path == "" {
		req.Path = "/"
	}
	if req.Headers == nil {
		req.Headers = map[string]string{}
	}
	if req.Body == nil {
		req.Body = &RequestBody{Fields: map[string]string{}, Files: map[string]*File{}}
	}
	req.ClientIP = a.normalizeIP(req)
	if blocked := a.abuseGuard(req); blocked != nil {
		return blocked
	}

	switch req.Path {
	case "/", "/index.php":
		return a.handleIndex(req)
	case "/logout.php":
		return a.handleLogout(req)
	case "/auth.php":
		if req.Method == "POST" {
			return a.handleAuth(req)
		}
	case "/messages.php":
		return a.handleMessages(req)
	case "/send.php":
		if req.Method == "POST" {
			return a.handleSend(req)
		}
	case "/friends.php":
		if req.Method == "POST" {
			return a.handleFriends(req)
		}
	case "/recall.php":
		if req.Method == "POST" {
			return a.handleRecall(req)
		}
	case "/change_password.php":
		if req.Method == "POST" {
			return a.handleChangePassword(req)
		}
	case "/admin.php", "/admin":
		if req.Method == "POST" {
			return a.handleAdminAPI(req)
		}
		return a.handleAdminPage(req)
	}
	return jsonError(404, "接口不存在")
}

func (a *App) ensureInit(ctx context.Context) error {
	a.initMu.Lock()
	defer a.initMu.Unlock()
	if a.initDone && a.initErr == nil {
		return nil
	}
	a.initErr = a.store.Init(ctx)
	if a.initErr == nil {
		a.initDone = true
	}
	return a.initErr
}

func (a *App) queryAll(ctx context.Context, sql string, args ...any) ([]store.Row, error) {
	if err := a.ensureInit(ctx); err != nil {
		return nil, err
	}
	return a.store.All(ctx, sql, args...)
}

func (a *App) exec(ctx context.Context, sql string, args ...any) (store.ExecResult, error) {
	if err := a.ensureInit(ctx); err != nil {
		return store.ExecResult{}, err
	}
	return a.store.Exec(ctx, sql, args...)
}

func (a *App) queryOne(ctx context.Context, sql string, args ...any) (store.Row, error) {
	rows, err := a.queryAll(ctx, sql, args...)
	if err != nil {
		return nil, err
	}
	if len(rows) == 0 {
		return nil, nil
	}
	return rows[0], nil
}

// ---------- 请求工具 ----------

func (a *App) normalizeIP(req *Request) string {
	ip := strings.TrimSpace(req.ClientIP)
	if ip == "" {
		ip = firstHeaderIP(req.Headers["cf-connecting-ip"])
	}
	if ip == "" {
		ip = firstHeaderIP(req.Headers["x-forwarded-for"])
	}
	if ip == "" {
		ip = firstHeaderIP(req.Headers["x-real-ip"])
	}
	return ip
}

func firstHeaderIP(v string) string {
	if v == "" {
		return ""
	}
	parts := strings.Split(v, ",")
	ip := strings.TrimSpace(parts[0])
	return ip
}

func (a *App) queryParam(req *Request, key string) string {
	q, err := url.ParseQuery(req.Query)
	if err != nil {
		return ""
	}
	return q.Get(key)
}

func (a *App) field(req *Request, key string) string {
	if req.Body == nil {
		return ""
	}
	return strings.TrimSpace(req.Body.Fields[key])
}

func (a *App) fieldRaw(req *Request, key string) string {
	if req.Body == nil {
		return ""
	}
	return req.Body.Fields[key]
}

// ---------- 响应工具 ----------

func jsonError(status int, msg string) *Response {
	return jsonResponse(status, map[string]any{"ok": false, "msg": msg})
}

func jsonOK(data map[string]any) *Response {
	if data == nil {
		data = map[string]any{}
	}
	data["ok"] = true
	return jsonResponse(200, data)
}

func jsonResponse(status int, v any) *Response {
	b, err := json.Marshal(v)
	if err != nil {
		b = []byte(`{"ok":false,"msg":"JSON 序列化失败"}`)
	}
	return &Response{
		Status:  status,
		Headers: map[string]string{"Content-Type": "application/json; charset=utf-8"},
		Body:    string(b),
	}
}

func htmlResponse(status int, html string) *Response {
	return &Response{
		Status:  status,
		Headers: map[string]string{"Content-Type": "text/html; charset=utf-8"},
		Body:    html,
	}
}

func redirectResponse(to string) *Response {
	return &Response{
		Status:  302,
		Headers: map[string]string{"Location": to},
		Body:    "",
	}
}
