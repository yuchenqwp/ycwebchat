package app

import (
	"context"
	"unicode/utf8"
)

// handleFriends 好友搜索 / 添加 / 列表 / 删除接口。
func (a *App) handleFriends(req *Request) *Response {
	ctx := context.Background()
	if _, _, ok := a.currentUser(req); !ok {
		return jsonError(200, "未登录，请刷新页面重新登录")
	}
	if a.isSiteClosed(ctx) {
		return jsonError(200, "站点已关闭")
	}
	if reason := a.geoGuard(req); reason != "" {
		return jsonError(200, reason)
	}

	p, _ := a.parseSession(req.Headers["cookie"])
	action := a.field(req, "action")

	switch action {
	case "search":
		q := a.field(req, "q")
		if utf8.RuneCountInString(q) < 1 {
			return jsonError(200, "请输入昵称")
		}
		rows, err := a.queryAll(ctx,
			"SELECT u.id, u.nickname, EXISTS(SELECT 1 FROM friends f WHERE f.user_id = ? AND f.friend_id = u.id) AS is_friend "+
				"FROM users u WHERE u.id <> ? AND u.nickname LIKE ? ORDER BY u.nickname ASC LIMIT 20",
			p.UID, p.UID, "%"+q+"%")
		if err != nil {
			return jsonError(200, "搜索失败："+err.Error())
		}
		users := make([]map[string]any, 0, len(rows))
		for _, r := range rows {
			users = append(users, map[string]any{
				"id":        rowInt(r, "id"),
				"nickname":  rowString(r, "nickname"),
				"is_friend": rowBool(r, "is_friend"),
			})
		}
		return jsonOK(map[string]any{"users": users})

	case "add":
		friendID := parseInt64(a.field(req, "friend_id"))
		if friendID <= 0 || friendID == p.UID {
			return jsonError(200, "参数错误")
		}
		exists, err := a.queryOne(ctx, "SELECT 1 FROM friends WHERE user_id = ? AND friend_id = ?", p.UID, friendID)
		if err != nil {
			return jsonError(200, "添加失败："+err.Error())
		}
		if exists == nil {
			_, _ = a.exec(ctx, "INSERT INTO friends (user_id, friend_id, created_at) VALUES (?, ?, ?)", p.UID, friendID, nowUnix())
		}
		exists2, err := a.queryOne(ctx, "SELECT 1 FROM friends WHERE user_id = ? AND friend_id = ?", friendID, p.UID)
		if err != nil {
			return jsonError(200, "添加失败："+err.Error())
		}
		if exists2 == nil {
			_, _ = a.exec(ctx, "INSERT INTO friends (user_id, friend_id, created_at) VALUES (?, ?, ?)", friendID, p.UID, nowUnix())
		}
		return jsonOK(map[string]any{"msg": "已添加好友"})

	case "remove":
		friendID := parseInt64(a.field(req, "friend_id"))
		if friendID <= 0 {
			return jsonError(200, "参数错误")
		}
		_, err := a.exec(ctx, "DELETE FROM friends WHERE (user_id = ? AND friend_id = ?) OR (user_id = ? AND friend_id = ?)",
			p.UID, friendID, friendID, p.UID)
		if err != nil {
			return jsonError(200, "删除失败："+err.Error())
		}
		return jsonOK(map[string]any{"msg": "已删除好友"})

	case "list":
		rows, err := a.queryAll(ctx, "SELECT u.id, u.nickname FROM friends f JOIN users u ON u.id = f.friend_id WHERE f.user_id = ? ORDER BY u.nickname ASC", p.UID)
		if err != nil {
			return jsonError(200, "加载好友失败："+err.Error())
		}
		friends := make([]map[string]any, 0, len(rows))
		for _, r := range rows {
			friends = append(friends, map[string]any{
				"id":       rowInt(r, "id"),
				"nickname": rowString(r, "nickname"),
			})
		}
		return jsonOK(map[string]any{"friends": friends})

	default:
		return jsonError(200, "未知操作")
	}
}
