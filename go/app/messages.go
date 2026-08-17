package app

import (
	"context"
	"strings"

	"ycwebchat/store"
)

// handleMessages 消息拉取接口（轮询）。
func (a *App) handleMessages(req *Request) *Response {
	ctx := context.Background()
	if _, _, ok := a.currentUser(req); !ok {
		return jsonError(200, "未登录，请刷新页面重新登录")
	}
	if reason := a.geoGuard(req); reason != "" {
		return jsonError(200, reason)
	}

	before := int64(0)
	since := int64(0)
	if s := a.queryParam(req, "before"); s != "" {
		before = parseInt64(s)
	}
	if s := a.queryParam(req, "since"); s != "" {
		since = parseInt64(s)
	}

	// 当前用户 ID。
	p, _ := a.parseSession(req.Headers["cookie"])

	rows, hasMore, err := a.fetchMessages(ctx, p.UID, before, since)
	if err != nil {
		return jsonError(200, "拉取失败："+err.Error())
	}
	isInitial := before == 0 && since == 0

	online, err := a.queryAll(ctx, "SELECT id, nickname FROM users WHERE last_seen > ? ORDER BY nickname ASC", nowUnix()-300)
	if err != nil {
		online = []store.Row{}
	}
	ann, err := a.queryOne(ctx, "SELECT id, content, created_at FROM announcements ORDER BY id DESC LIMIT 1")
	if err != nil {
		ann = nil
	}

	// 刷新当前用户活跃时间（每分钟最多写一次）。
	_, _ = a.exec(ctx, "UPDATE users SET last_seen = ? WHERE id = ? AND (last_seen IS NULL OR last_seen < ?)",
		nowUnix(), p.UID, nowUnix()-60)

	// 仅保留最新 50 张图片原件：第 51 张及更早的图片显示为“已过期”。
	var photoThreshold int64
	if row, _ := a.queryOne(ctx, "SELECT id FROM messages WHERE type = 'image' ORDER BY id DESC LIMIT ? OFFSET ?", 1, maxPhotosKeep); row != nil {
		photoThreshold = rowInt(row, "id")
	}
	decorated := a.decorateMessages(rows, p.UID, p.Nickname, photoThreshold)

	out := map[string]any{
		"messages":     decorated,
		"me":           p.UID,
		"online":       online,
		"announcement": ann,
	}
	if isInitial {
		out["has_more"] = hasMore
	}
	return jsonOK(out)
}

func (a *App) fetchMessages(ctx context.Context, uid int64, before, since int64) ([]store.Row, bool, error) {
	base := "SELECT m.id, m.user_id, m.type, m.content, m.recalled, m.deleted, m.created_at, u.nickname " +
		"FROM messages m JOIN users u ON u.id = m.user_id "
	switch {
	case before > 0:
		rows, err := a.queryAll(ctx, base+"WHERE m.id < ? ORDER BY m.id DESC LIMIT 20", before)
		if err != nil {
			return nil, false, err
		}
		// 逆转为升序，前端按顺序 prepend 处理。
		for i, j := 0, len(rows)-1; i < j; i, j = i+1, j-1 {
			rows[i], rows[j] = rows[j], rows[i]
		}
		return rows, false, nil
	case since > 0:
		rows, err := a.queryAll(ctx, base+"WHERE m.id > ? ORDER BY m.id ASC LIMIT 200", since)
		return rows, false, err
	default:
		rows, err := a.queryAll(ctx, base+"ORDER BY m.id DESC LIMIT 20")
		if err != nil {
			return nil, false, err
		}
		for i, j := 0, len(rows)-1; i < j; i, j = i+1, j-1 {
			rows[i], rows[j] = rows[j], rows[i]
		}
		firstID := int64(0)
		if len(rows) > 0 {
			firstID = rowInt(rows[0], "id")
		}
		older, err := a.queryOne(ctx, "SELECT 1 FROM messages WHERE id < ? LIMIT 1", firstID)
		if err != nil {
			return nil, false, err
		}
		return rows, older != nil, nil
	}
}

func (a *App) decorateMessages(rows []store.Row, uid int64, myNick string, photoThreshold int64) []map[string]any {
	out := make([]map[string]any, 0, len(rows))
	for _, m := range rows {
		msg := map[string]any{
			"id":         rowInt(m, "id"),
			"user_id":    rowInt(m, "user_id"),
			"type":       rowString(m, "type"),
			"content":    rowString(m, "content"),
			"created_at": formatTime(rowInt(m, "created_at")),
			"nickname":   rowString(m, "nickname"),
			"recalled":   rowInt(m, "recalled"),
			"deleted":    rowInt(m, "deleted"),
			"me":         rowInt(m, "user_id") == uid,
		}
		if rowString(m, "type") == "text" && myNick != "" && strings.Contains(strings.ToLower(rowString(m, "content")), strings.ToLower("@"+myNick)) {
			msg["mentioned"] = true
		} else {
			msg["mentioned"] = false
		}
		if rowString(m, "type") == "image" && photoThreshold > 0 && rowInt(m, "id") <= photoThreshold {
			msg["expired"] = true
			msg["content"] = ""
		}
		out = append(out, msg)
	}
	return out
}

func parseInt64(s string) int64 {
	var n int64
	for _, c := range s {
		if c < '0' || c > '9' {
			return 0
		}
		n = n*10 + int64(c-'0')
	}
	return n
}
