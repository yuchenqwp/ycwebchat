package app

import (
	"context"
	"unicode/utf8"

	"golang.org/x/crypto/bcrypt"
)

// handleIndex 渲染登录 / 聊天单入口页面。
func (a *App) handleIndex(req *Request) *Response {
	if reason := a.geoGuard(req); reason != "" {
		return htmlResponse(200, geoBlockPage(reason))
	}
	ctx := context.Background()
	siteClosed := a.isSiteClosed(ctx)

	data := map[string]any{
		"SiteName":   a.cfg.SiteName,
		"MeID":       0,
		"MyNick":     "",
		"MyContact":  "",
		"SiteClosed": siteClosed,
		"LoggedIn":   false,
	}
	if p, row, ok := a.currentUser(req); ok {
		data["MeID"] = p.UID
		data["MyNick"] = rowString(row, "nickname")
		data["MyContact"] = rowString(row, "contact")
		data["LoggedIn"] = true
	}
	html, err := renderIndex(data)
	if err != nil {
		return htmlResponse(500, "<!DOCTYPE html><meta charset=utf-8><h1>页面渲染失败</h1>")
	}
	return htmlResponse(200, html)
}

// handleLogout 退出登录。
func (a *App) handleLogout(req *Request) *Response {
	resp := redirectResponse("/")
	a.clearSessionCookie(resp)
	return resp
}

// handleAuth 注册 / 登录接口。
func (a *App) handleAuth(req *Request) *Response {
	ctx := context.Background()

	if reason := a.geoGuard(req); reason != "" {
		return jsonError(200, reason)
	}
	if a.isSiteClosed(ctx) {
		return jsonError(200, "站点已关闭，暂停所有服务")
	}

	action := a.field(req, "action")
	contact := a.field(req, "contact")
	password := a.fieldRaw(req, "password")
	nickname := a.field(req, "nickname")

	if contact == "" || password == "" {
		return jsonError(200, "请填写联系方式和密码")
	}
	if utf8.RuneCountInString(contact) > maxContactLen {
		return jsonError(200, "联系方式过长（最多 120 字）")
	}
	if utf8.RuneCountInString(password) > maxPasswordLen {
		return jsonError(200, "密码过长（最多 72 字）")
	}

	switch action {
	case "register":
		return a.register(ctx, req, contact, password, nickname)
	case "login":
		return a.login(ctx, req, contact, password)
	default:
		return jsonError(200, "未知操作")
	}
}

func (a *App) register(ctx context.Context, req *Request, contact, password, nickname string) *Response {
	if nickname == "" {
		return jsonError(200, "联系方式、密码、昵称都必须填写")
	}
	if utf8.RuneCountInString(nickname) > maxNickLen {
		return jsonError(200, "昵称过长（最多 60 字）")
	}

	// 同一 IP 最多注册 3 个账号。
	row, err := a.queryOne(ctx, "SELECT COUNT(*) AS n FROM users WHERE reg_ip = ?", req.ClientIP)
	if err != nil {
		return jsonError(200, "注册失败："+err.Error())
	}
	if rowInt(row, "n") >= maxRegisterPerIP {
		return jsonError(200, "当前 IP 注册账号已达上限（3 个）")
	}

	exists, err := a.queryOne(ctx, "SELECT id FROM users WHERE contact = ?", contact)
	if err != nil {
		return jsonError(200, "注册失败："+err.Error())
	}
	if exists != nil {
		return jsonError(200, "该联系方式已注册，请直接登录")
	}

	hash, err := bcrypt.GenerateFromPassword([]byte(password), bcrypt.DefaultCost)
	if err != nil {
		return jsonError(200, "注册失败：密码加密失败")
	}

	_, err = a.exec(ctx, "INSERT INTO users (contact, nickname, password, reg_ip, last_ip, created_at) VALUES (?, ?, ?, ?, ?, ?)",
		contact, nickname, string(hash), req.ClientIP, req.ClientIP, nowUnix())
	if err != nil {
		return jsonError(200, "注册失败："+err.Error())
	}
	return jsonOK(map[string]any{"msg": "注册成功，请登录"})
}

func (a *App) login(ctx context.Context, req *Request, contact, password string) *Response {
	// 封禁校验：账号或 IP。
	if ban, _ := a.getActiveBan(ctx, contact, req.ClientIP); ban != nil {
		if rowString(ban, "type") == "account" {
			return jsonError(200, "该账号已被封禁，无法登录")
		}
		return jsonError(200, "您的 IP 已被封禁，无法登录")
	}

	user, err := a.queryOne(ctx, "SELECT id, contact, nickname, password FROM users WHERE contact = ?", contact)
	if err != nil {
		return jsonError(200, "登录失败："+err.Error())
	}
	if user == nil || bcrypt.CompareHashAndPassword([]byte(rowString(user, "password")), []byte(password)) != nil {
		return jsonError(200, "联系方式或密码错误")
	}

	uid := rowInt(user, "id")
	_, err = a.exec(ctx, "UPDATE users SET last_ip = ?, last_seen = ? WHERE id = ?", req.ClientIP, nowUnix(), uid)
	if err != nil {
		return jsonError(200, "登录失败："+err.Error())
	}

	resp := jsonOK(map[string]any{"msg": "登录成功"})
	a.setSessionCookie(resp, sessionPayload{
		UID:      uid,
		Contact:  rowString(user, "contact"),
		Nickname: rowString(user, "nickname"),
		Admin:    false,
	})
	return resp
}
