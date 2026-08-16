package app

import (
	"context"
)

// handleRecall 撤回本人最新一条未撤回消息。
func (a *App) handleRecall(req *Request) *Response {
	ctx := context.Background()
	if _, _, ok := a.currentUser(req); !ok {
		return jsonError(200, "未登录，请刷新页面重新登录")
	}

	p, _ := a.parseSession(req.Headers["cookie"])
	row, err := a.queryOne(ctx,
		"SELECT m.id, u.nickname FROM messages m JOIN users u ON u.id = m.user_id "+
			"WHERE m.user_id = ? AND m.recalled = 0 ORDER BY m.id DESC LIMIT 1", p.UID)
	if err != nil {
		return jsonError(200, "撤回失败："+err.Error())
	}
	if row == nil {
		return jsonError(200, "你还没有可撤回的消息")
	}

	_, err = a.exec(ctx, "UPDATE messages SET recalled = 1 WHERE id = ?", rowInt(row, "id"))
	if err != nil {
		return jsonError(200, "撤回失败："+err.Error())
	}
	return jsonOK(map[string]any{
		"msg":      "已撤回你最新的一条消息",
		"id":       rowInt(row, "id"),
		"nickname": rowString(row, "nickname"),
	})
}
