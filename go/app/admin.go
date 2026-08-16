package app

import (
	"context"
	"strings"
)

// handleAdminPage 渲染后台页面。
func (a *App) handleAdminPage(req *Request) *Response {
	p, ok := a.parseSession(req.Headers["cookie"])
	isAdmin := ok && p.Admin && p.Exp >= nowUnix()
	data := map[string]any{
		"SiteName":   a.cfg.SiteName,
		"IsAdmin":    isAdmin,
		"SiteClosed": a.isSiteClosed(context.Background()),
	}
	html, err := renderAdmin(data)
	if err != nil {
		return htmlResponse(500, "<!DOCTYPE html><meta charset=utf-8><h1>页面渲染失败</h1>")
	}
	return htmlResponse(200, html)
}

// handleAdminAPI 后台 JSON 接口。
func (a *App) handleAdminAPI(req *Request) *Response {
	ctx := context.Background()
	action := a.field(req, "action")

	if action == "login" {
		ip := req.ClientIP
		if !a.checkAdminRate(ip) {
			return jsonError(200, "密码错误次数过多，请 1 分钟后再试")
		}
		if a.fieldRaw(req, "pass") == a.cfg.AdminPass {
			a.resetAdminRate(ip)
			resp := jsonOK(map[string]any{})
			a.setSessionCookie(resp, sessionPayload{UID: 0, Admin: true})
			return resp
		}
		return jsonError(200, "密码错误")
	}

	// 以下操作均要求管理员登录。
	if !a.isAdmin(req) {
		return jsonError(200, "未登录或登录已失效")
	}

	switch action {
	case "logout":
		resp := jsonOK(map[string]any{})
		a.clearSessionCookie(resp)
		return resp

	case "list_users":
		rows, err := a.queryAll(ctx,
			"SELECT u.id, u.contact, u.nickname, u.last_ip, u.reg_ip, u.last_seen, "+
				"CASE WHEN EXISTS(SELECT 1 FROM bans b WHERE b.type = 'account' AND b.target = u.contact AND (b.until IS NULL OR b.until > ?)) THEN 1 ELSE 0 END AS banned "+
				"FROM users u ORDER BY u.id DESC", nowUnix())
		if err != nil {
			return jsonError(200, "加载失败："+err.Error())
		}
		users := make([]map[string]any, 0, len(rows))
		for _, r := range rows {
			users = append(users, map[string]any{
				"id":        rowInt(r, "id"),
				"contact":   rowString(r, "contact"),
				"nickname":  rowString(r, "nickname"),
				"last_ip":   rowString(r, "last_ip"),
				"reg_ip":    rowString(r, "reg_ip"),
				"last_seen": formatTime(rowInt(r, "last_seen")),
				"banned":    rowBool(r, "banned"),
			})
		}
		return jsonOK(map[string]any{"users": users})

	case "list_bans":
		rows, err := a.queryAll(ctx, "SELECT id, type, target, reason, until, banned_at FROM bans ORDER BY id DESC")
		if err != nil {
			return jsonError(200, "加载失败："+err.Error())
		}
		bans := make([]map[string]any, 0, len(rows))
		for _, r := range rows {
			bans = append(bans, map[string]any{
				"id":        rowInt(r, "id"),
				"type":      rowString(r, "type"),
				"target":    rowString(r, "target"),
				"reason":    rowString(r, "reason"),
				"until":     formatTime(rowInt(r, "until")),
				"banned_at": formatTime(rowInt(r, "banned_at")),
			})
		}
		return jsonOK(map[string]any{"bans": bans})

	case "ban":
		banType := a.field(req, "type")
		target := a.field(req, "target")
		hours := parseInt64(a.field(req, "hours"))
		reason := a.field(req, "reason")
		if banType != "account" && banType != "ip" {
			return jsonError(200, "类型错误")
		}
		if target == "" {
			return jsonError(200, "目标不能为空")
		}
		var until any
		if hours > 0 {
			until = nowUnix() + hours*3600
		} else {
			until = nil
		}
		exists, err := a.queryOne(ctx, "SELECT id FROM bans WHERE type = ? AND target = ?", banType, target)
		if err != nil {
			return jsonError(200, "封禁失败："+err.Error())
		}
		if exists == nil {
			_, err = a.exec(ctx, "INSERT INTO bans (type, target, reason, banned_at, until) VALUES (?, ?, ?, ?, ?)",
				banType, target, reason, nowUnix(), until)
		} else {
			_, err = a.exec(ctx, "UPDATE bans SET reason = ?, until = ?, banned_at = ? WHERE type = ? AND target = ?",
				reason, until, nowUnix(), banType, target)
		}
		if err != nil {
			return jsonError(200, "封禁失败："+err.Error())
		}
		return jsonOK(map[string]any{"msg": "已封禁"})

	case "unban":
		id := parseInt64(a.field(req, "id"))
		_, err := a.exec(ctx, "DELETE FROM bans WHERE id = ?", id)
		if err != nil {
			return jsonError(200, "解封失败："+err.Error())
		}
		return jsonOK(map[string]any{"msg": "已解封"})

	case "list_words":
		rows, err := a.queryAll(ctx, "SELECT id, word FROM forbidden_words ORDER BY id DESC")
		if err != nil {
			return jsonError(200, "加载失败："+err.Error())
		}
		words := make([]map[string]any, 0, len(rows))
		for _, r := range rows {
			words = append(words, map[string]any{
				"id":   rowInt(r, "id"),
				"word": rowString(r, "word"),
			})
		}
		return jsonOK(map[string]any{"words": words})

	case "add_word":
		word := a.field(req, "word")
		if word == "" {
			return jsonError(200, "词不能为空")
		}
		exists, err := a.queryOne(ctx, "SELECT id FROM forbidden_words WHERE word = ?", word)
		if err != nil {
			return jsonError(200, "添加失败："+err.Error())
		}
		if exists == nil {
			_, err = a.exec(ctx, "INSERT INTO forbidden_words (word) VALUES (?)", word)
			if err != nil {
				return jsonError(200, "添加失败："+err.Error())
			}
		}
		return jsonOK(map[string]any{"msg": "已添加"})

	case "del_word":
		id := parseInt64(a.field(req, "id"))
		_, err := a.exec(ctx, "DELETE FROM forbidden_words WHERE id = ?", id)
		if err != nil {
			return jsonError(200, "删除失败："+err.Error())
		}
		return jsonOK(map[string]any{"msg": "已删除"})

	case "list_msgs":
		rows, err := a.queryAll(ctx,
			"SELECT m.id, m.user_id, m.type, m.content, m.recalled, m.deleted, m.created_at, u.nickname "+
				"FROM messages m JOIN users u ON u.id = m.user_id ORDER BY m.id DESC LIMIT 200")
		if err != nil {
			return jsonError(200, "加载失败："+err.Error())
		}
		msgs := make([]map[string]any, 0, len(rows))
		for _, r := range rows {
			msgs = append(msgs, map[string]any{
				"id":         rowInt(r, "id"),
				"user_id":    rowInt(r, "user_id"),
				"type":       rowString(r, "type"),
				"content":    rowString(r, "content"),
				"recalled":   rowInt(r, "recalled"),
				"deleted":    rowInt(r, "deleted"),
				"created_at": formatTime(rowInt(r, "created_at")),
				"nickname":   rowString(r, "nickname"),
			})
		}
		return jsonOK(map[string]any{"messages": msgs})

	case "del_msg":
		id := parseInt64(a.field(req, "id"))
		_, err := a.exec(ctx, "UPDATE messages SET deleted = 1 WHERE id = ?", id)
		if err != nil {
			return jsonError(200, "删除失败："+err.Error())
		}
		return jsonOK(map[string]any{"msg": "已删除（用户端显示：管理员已删除一条消息）"})

	case "del_user":
		id := parseInt64(a.field(req, "id"))
		if id <= 0 {
			return jsonError(200, "参数错误")
		}
		_, _ = a.exec(ctx, "DELETE FROM friends WHERE user_id = ? OR friend_id = ?", id, id)
		_, _ = a.exec(ctx, "DELETE FROM messages WHERE user_id = ?", id)
		_, err := a.exec(ctx, "DELETE FROM users WHERE id = ?", id)
		if err != nil {
			return jsonError(200, "删除失败："+err.Error())
		}
		return jsonOK(map[string]any{"msg": "已删除该账号及其消息"})

	case "close_site":
		if err := a.setSiteClosed(ctx, true); err != nil {
			return jsonError(200, "操作失败："+err.Error())
		}
		return jsonOK(map[string]any{"msg": "已闭关锁国：站点已关闭，仅后台可访问"})

	case "open_site":
		if err := a.setSiteClosed(ctx, false); err != nil {
			return jsonError(200, "操作失败："+err.Error())
		}
		return jsonOK(map[string]any{"msg": "已解除闭关锁国：站点恢复服务"})

	case "add_ann":
		content := strings.TrimSpace(a.fieldRaw(req, "content"))
		if content == "" {
			return jsonError(200, "公告内容不能为空")
		}
		_, err := a.exec(ctx, "INSERT INTO announcements (content, created_at) VALUES (?, ?)", content, nowUnix())
		if err != nil {
			return jsonError(200, "发布失败："+err.Error())
		}
		return jsonOK(map[string]any{"msg": "公告已发布"})

	case "init_db":
		if err := a.store.Init(ctx); err != nil {
			return jsonError(200, "初始化失败："+err.Error())
		}
		return jsonOK(map[string]any{"log": []string{"数据表已就绪（由 JS 适配器执行 DDL）"}})

	default:
		return jsonError(200, "未知操作")
	}
}

func (a *App) isAdmin(req *Request) bool {
	p, ok := a.parseSession(req.Headers["cookie"])
	return ok && p.Admin && p.Exp >= nowUnix()
}

func (a *App) checkAdminRate(ip string) bool {
	now := nowUnix()
	a.mu.Lock()
	defer a.mu.Unlock()
	e := a.adminRate[ip]
	if now-e.ts > 60 {
		e = adminRateEntry{count: 0, ts: now}
	}
	if e.count >= 5 {
		return false
	}
	e.count++
	e.ts = now
	a.adminRate[ip] = e
	return true
}

func (a *App) resetAdminRate(ip string) {
	a.mu.Lock()
	delete(a.adminRate, ip)
	a.mu.Unlock()
}
