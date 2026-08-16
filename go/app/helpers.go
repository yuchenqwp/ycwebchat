package app

import (
	"context"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"net"
	"strconv"
	"strings"
	"time"

	"ycwebchat/store"
)

const (
	maxTextLen       = 400
	maxContactLen    = 120
	maxNickLen       = 60
	maxPasswordLen   = 72
	maxRegisterPerIP = 3
	maxMessagesKeep  = 500
	maxPhotosKeep    = 50
	abuseWindow      = 60
	abuseLimit       = 120
	abuseLimitCN     = 300
)

var bjLoc = time.FixedZone("CST", 8*3600)

// ---------- 时间 ----------

func nowUnix() int64 {
	return time.Now().Unix()
}

func formatTime(ts int64) string {
	if ts == 0 {
		return ""
	}
	return time.Unix(ts, 0).In(bjLoc).Format("2006-01-02 15:04:05")
}

func beijingNow() time.Time {
	return time.Now().In(bjLoc)
}

// ---------- 行解析 ----------

func rowString(r store.Row, key string) string {
	if r == nil {
		return ""
	}
	switch v := r[key].(type) {
	case string:
		return v
	case []byte:
		return string(v)
	case nil:
		return ""
	default:
		return fmt.Sprint(v)
	}
}

func rowInt(r store.Row, key string) int64 {
	if r == nil {
		return 0
	}
	switch v := r[key].(type) {
	case float64:
		return int64(v)
	case int64:
		return v
	case int:
		return int64(v)
	case string:
		n, _ := strconv.ParseInt(v, 10, 64)
		return n
	default:
		return 0
	}
}

func rowBool(r store.Row, key string) bool {
	if r == nil {
		return false
	}
	switch v := r[key].(type) {
	case bool:
		return v
	case float64:
		return v != 0
	case int64:
		return v != 0
	case string:
		return v == "1" || v == "true"
	default:
		return false
	}
}

// ---------- 会话（无状态签名 Cookie） ----------

type sessionPayload struct {
	UID      int64  `json:"uid"`
	Contact  string `json:"contact"`
	Nickname string `json:"nickname"`
	Admin    bool   `json:"admin"`
	Exp      int64  `json:"exp"`
}

func (a *App) signSession(p sessionPayload) string {
	payload, _ := json.Marshal(p)
	sig := a.hmacSign(payload)
	return "ycv1." + base64.RawURLEncoding.EncodeToString(payload) + "." + base64.RawURLEncoding.EncodeToString(sig)
}

func (a *App) hmacSign(data []byte) []byte {
	m := hmac.New(sha256.New, a.cfg.SessionSecret)
	m.Write(data)
	return m.Sum(nil)
}

func (a *App) parseSession(cookieHeader string) (sessionPayload, bool) {
	var p sessionPayload
	for _, part := range strings.Split(cookieHeader, ";") {
		part = strings.TrimSpace(part)
		if !strings.HasPrefix(part, "yc_session=") {
			continue
		}
		value := strings.TrimPrefix(part, "yc_session=")
		pieces := strings.Split(value, ".")
		if len(pieces) != 3 || pieces[0] != "ycv1" {
			return p, false
		}
		payload, err1 := base64.RawURLEncoding.DecodeString(pieces[1])
		sig, err2 := base64.RawURLEncoding.DecodeString(pieces[2])
		if err1 != nil || err2 != nil {
			return p, false
		}
		expected := a.hmacSign(payload)
		if !hmac.Equal(sig, expected) {
			return p, false
		}
		if err := json.Unmarshal(payload, &p); err != nil {
			return p, false
		}
		if p.Exp < nowUnix() {
			return p, false
		}
		return p, true
	}
	return p, false
}

func (a *App) cookieHeader(value, path string, maxAge int) string {
	attr := fmt.Sprintf("yc_session=%s; Path=%s; HttpOnly; SameSite=Lax", value, path)
	if maxAge >= 0 {
		attr += fmt.Sprintf("; Max-Age=%d", maxAge)
	}
	return attr
}

func (a *App) setSessionCookie(resp *Response, p sessionPayload) {
	p.Exp = nowUnix() + 7*24*3600
	resp.Headers["Set-Cookie"] = a.cookieHeader(a.signSession(p), "/", 7*24*3600)
}

func (a *App) clearSessionCookie(resp *Response) {
	resp.Headers["Set-Cookie"] = a.cookieHeader("deleted", "/", -1)
}

// currentUser 校验 Cookie 并从数据库加载用户。失败返回 nil。
func (a *App) currentUser(req *Request) (sessionPayload, store.Row, bool) {
	p, ok := a.parseSession(req.Headers["cookie"])
	if !ok || p.UID == 0 {
		return p, nil, false
	}
	ctx := context.Background()
	row, err := a.queryOne(ctx, "SELECT id, contact, nickname FROM users WHERE id = ?", p.UID)
	if err != nil || row == nil {
		return p, nil, false
	}
	if p.Admin {
		// 后台会话不依赖用户表，但登录态仍校验用户是否存在。
		if row == nil {
			return p, nil, false
		}
	}
	return p, row, true
}

func randomHex(n int) string {
	b := make([]byte, n)
	if _, err := rand.Read(b); err != nil {
		return strconv.FormatInt(nowUnix(), 16)
	}
	return hex.EncodeToString(b)
}

// ---------- 站点开关（存放在 settings 表，stateless 环境可用） ----------

func (a *App) isSiteClosed(ctx context.Context) bool {
	row, err := a.queryOne(ctx, "SELECT value FROM settings WHERE key = 'site_closed'")
	if err != nil || row == nil {
		return false
	}
	return rowString(row, "value") == "1"
}

func (a *App) setSiteClosed(ctx context.Context, closed bool) error {
	value := "0"
	if closed {
		value = "1"
	}
	_, err := a.exec(ctx, "INSERT INTO settings (key, value) VALUES ('site_closed', ?)", value)
	if err == nil {
		return nil
	}
	// D1 / Postgres / MySQL 差异较大，这里采用“先检查再更新”的可移植写法。
	_, err = a.exec(ctx, "UPDATE settings SET value = ? WHERE key = 'site_closed'", value)
	return err
}

// ---------- IP 与地理围栏 ----------

func isPrivateOrReservedIP(ip string) bool {
	parsed := net.ParseIP(ip)
	if parsed == nil {
		return true
	}
	if parsed.IsLoopback() || parsed.IsPrivate() || parsed.IsLinkLocalUnicast() || parsed.IsLinkLocalMulticast() || parsed.IsUnspecified() {
		return true
	}
	// 简单拦截保留 / 文档地址
	for _, cidr := range []string{
		"100.64.0.0/10", "192.0.0.0/24", "192.0.2.0/24", "198.18.0.0/15",
		"198.51.100.0/24", "203.0.113.0/24", "240.0.0.0/4",
	} {
		_, ipnet, _ := net.ParseCIDR(cidr)
		if ipnet != nil && ipnet.Contains(parsed) {
			return true
		}
	}
	return false
}

func (a *App) geoForIP(ip string) *GeoInfo {
	if ip == "" || isPrivateOrReservedIP(ip) {
		return nil
	}
	now := nowUnix()
	a.mu.Lock()
	if c, ok := a.geoCache[ip]; ok && now-c.ts < 86400 {
		a.mu.Unlock()
		return c.geo
	}
	a.mu.Unlock()

	var geo *GeoInfo
	if a.cfg.GeoLookup != nil {
		geo = a.cfg.GeoLookup(context.Background(), ip)
	}

	a.mu.Lock()
	a.geoCache[ip] = geoCacheEntry{ts: now, geo: geo}
	a.mu.Unlock()
	return geo
}

// geoForRequest 优先使用 JS 适配器通过请求头提供的归属地，取不到时再在线查询。
func (a *App) geoForRequest(req *Request) *GeoInfo {
	if req.Geo != nil {
		if req.Geo.Proxy || req.Geo.Country != "" {
			return req.Geo
		}
	}
	return a.geoForIP(req.ClientIP)
}

// geoGuard 返回 "" 表示放行，非空为拒绝原因。
func (a *App) geoGuard(req *Request) string {
	geo := a.geoForRequest(req)
	if geo == nil {
		return "" // 查询失败 → 放行
	}
	if geo.Proxy {
		return "检测到代理 / 机房 IP，已限制访问"
	}
	if geo.Country != "CN" {
		return "仅限中国大陆地区访问（不含港澳台）"
	}
	return ""
}

// ---------- 高频请求自动封禁（进程内存版，WASM 隔离级，尽力而为） ----------

func (a *App) abuseGuard(req *Request) *Response {
	ip := req.ClientIP
	if ip == "" || isPrivateOrReservedIP(ip) {
		return nil
	}
	geo := a.geoForRequest(req)
	if geo == nil {
		return nil // 无法判定地区 → 放行
	}
	limit := abuseLimit
	reason := "自动封禁：非中国大陆IP每分钟请求超120"
	if geo.Country == "CN" {
		limit = abuseLimitCN
		reason = "自动封禁：中国大陆IP每分钟请求超300"
	}
	now := nowUnix()

	a.mu.Lock()
	hits := a.rate[ip]
	filtered := hits[:0]
	for _, t := range hits {
		if now-t < abuseWindow {
			filtered = append(filtered, t)
		}
	}
	filtered = append(filtered, now)
	a.rate[ip] = filtered
	a.mu.Unlock()

	if len(filtered) > limit {
		ctx := context.Background()
		_, _ = a.exec(ctx, "INSERT INTO bans (type, target, reason, banned_at, until) VALUES ('ip', ?, ?, ?, ?)",
			ip, reason, now, nil)
		a.mu.Lock()
		delete(a.rate, ip)
		a.mu.Unlock()
		return jsonError(429, "您的访问频率过高，已被自动封禁")
	}
	return nil
}

// getActiveBan 查询账号或 IP 是否处于生效封禁中。
func (a *App) getActiveBan(ctx context.Context, contact, ip string) (store.Row, error) {
	now := nowUnix()
	return a.queryOne(ctx, "SELECT type, target, until FROM bans WHERE (until IS NULL OR until > ?) AND ((type = 'account' AND target = ?) OR (type = 'ip' AND target = ?)) LIMIT 1", now, contact, ip)
}
