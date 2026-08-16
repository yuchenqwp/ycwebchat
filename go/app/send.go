package app

import (
	"context"
	"encoding/base64"
	"strings"
	"unicode/utf8"
)

var allowedImageMimes = map[string]string{
	"image/jpeg": "jpg",
	"image/png":  "png",
	"image/gif":  "gif",
	"image/webp": "webp",
}

// handleSend 发送文字 / 图片接口。
func (a *App) handleSend(req *Request) *Response {
	ctx := context.Background()
	if _, _, ok := a.currentUser(req); !ok {
		return jsonError(200, "未登录，请刷新页面重新登录")
	}
	if a.isSiteClosed(ctx) {
		return jsonError(200, "站点已关闭，暂停所有服务")
	}
	if reason := a.geoGuard(req); reason != "" {
		return jsonError(200, reason)
	}

	p, _ := a.parseSession(req.Headers["cookie"])
	if ban, _ := a.getActiveBan(ctx, p.Contact, req.ClientIP); ban != nil {
		if rowString(ban, "type") == "account" {
			return jsonError(200, "你的账号已被封禁，无法发送")
		}
		return jsonError(200, "你的 IP 已被封禁，无法发送")
	}

	// 图片分支：JS 适配器可直接上传到 R2/Blob 后把 URL 放在 image_url 字段。
	if file, ok := req.Body.Files["image"]; ok && file != nil {
		return a.sendImage(ctx, req, p.UID, file)
	}
	if imageURL := a.fieldRaw(req, "image_url"); imageURL != "" {
		return a.sendImageURL(ctx, req, p.UID, imageURL)
	}

	// 文字分支。
	text := a.fieldRaw(req, "text")
	text = strings.TrimSpace(text)
	if text == "" {
		return jsonError(200, "消息不能为空")
	}
	if utf8.RuneCountInString(text) > maxTextLen {
		return jsonError(200, "消息过长（最多 400 字）")
	}

	// 违禁词过滤。
	words, err := a.queryAll(ctx, "SELECT word FROM forbidden_words")
	if err != nil {
		return jsonError(200, "发送失败："+err.Error())
	}
	lowerText := strings.ToLower(text)
	for _, w := range words {
		word := rowString(w, "word")
		if word != "" && strings.Contains(lowerText, strings.ToLower(word)) {
			return jsonError(200, "消息包含违禁词，发送被拦截")
		}
	}

	// 去重 + 防刷屏。
	recent, err := a.queryAll(ctx, "SELECT type, content, created_at FROM messages WHERE user_id = ? ORDER BY id DESC LIMIT 5", p.UID)
	if err != nil {
		return jsonError(200, "发送失败："+err.Error())
	}
	if len(recent) > 0 {
		first := recent[0]
		if rowString(first, "type") == "text" && rowString(first, "content") == text && nowUnix()-rowInt(first, "created_at") < 5 {
			return jsonError(200, "请勿重复发送相同内容")
		}
		cnt := 0
		for _, r := range recent {
			if rowString(r, "type") == "text" && rowString(r, "content") == text {
				cnt++
			} else {
				break
			}
		}
		if cnt >= 5 {
			return jsonError(200, "请勿刷屏，换个消息再发")
		}
	}

	if _, err := a.exec(ctx, "INSERT INTO messages (user_id, type, content, created_at) VALUES (?, 'text', ?, ?)", p.UID, text, nowUnix()); err != nil {
		return jsonError(200, "发送失败："+err.Error())
	}
	_, _ = a.exec(ctx, "UPDATE users SET last_seen = ? WHERE id = ?", nowUnix(), p.UID)
	a.trimMessages(ctx)
	return jsonOK(map[string]any{"msg": "已发送"})
}

func (a *App) sendImage(ctx context.Context, req *Request, uid int64, file *File) *Response {
	if a.files == nil {
		return jsonError(200, "图片上传未配置")
	}
	if int64(file.Size) > a.cfg.MaxImageBytes {
		return jsonError(200, "图片过大（最大 40MB）")
	}
	ext, ok := allowedImageMimes[file.Type]
	if !ok {
		return jsonError(200, "仅支持 JPG / PNG / GIF / WEBP 图片")
	}
	data, err := base64.StdEncoding.DecodeString(file.DataBase64)
	if err != nil {
		return jsonError(200, "图片数据解析失败")
	}
	if int64(len(data)) > a.cfg.MaxImageBytes {
		return jsonError(200, "图片过大（最大 40MB）")
	}

	// 防重复：5 秒内连发相同图片（简化为同用户 5 秒内只能发一张图片）。
	last, err := a.queryOne(ctx, "SELECT id, created_at FROM messages WHERE user_id = ? AND type = 'image' ORDER BY id DESC LIMIT 1", uid)
	if err != nil {
		return jsonError(200, "发送失败："+err.Error())
	}
	if last != nil && nowUnix()-rowInt(last, "created_at") < 5 {
		return jsonError(200, "请勿重复发送相同图片")
	}

	name := "img_" + randomHex(8) + "." + ext
	url, err := a.files.PutFile(ctx, name, file.Type, data)
	if err != nil {
		return jsonError(200, "图片保存失败："+err.Error())
	}

	if _, err := a.exec(ctx, "INSERT INTO messages (user_id, type, content, created_at) VALUES (?, 'image', ?, ?)", uid, url, nowUnix()); err != nil {
		if a.files != nil {
			_ = a.files.DeleteFile(ctx, url)
		}
		return jsonError(200, "发送失败："+err.Error())
	}
	_, _ = a.exec(ctx, "UPDATE users SET last_seen = ? WHERE id = ?", nowUnix(), uid)
	a.trimMessages(ctx)
	a.trimPhotos(ctx)
	return jsonOK(map[string]any{"msg": "图片已发送"})
}

// sendImageURL 处理 JS 适配器已直接上传到 R2 / Blob 的图片。
// 如果最终没有成功写入消息，会尝试删除已上传的文件，避免产生孤儿对象。
func (a *App) sendImageURL(ctx context.Context, req *Request, uid int64, imageURL string) *Response {
	deleteIfPossible := func() {
		if a.files != nil {
			_ = a.files.DeleteFile(ctx, imageURL)
		}
	}

	size := parseInt64(a.fieldRaw(req, "image_size"))
	if size <= 0 {
		deleteIfPossible()
		return jsonError(200, "图片数据不完整")
	}
	if size > a.cfg.MaxImageBytes {
		deleteIfPossible()
		return jsonError(200, "图片过大（最大 40MB）")
	}
	mime := a.field(req, "image_type")
	if _, ok := allowedImageMimes[mime]; !ok {
		deleteIfPossible()
		return jsonError(200, "仅支持 JPG / PNG / GIF / WEBP 图片")
	}

	// 防重复：5 秒内连发相同图片。
	last, err := a.queryOne(ctx, "SELECT id, created_at FROM messages WHERE user_id = ? AND type = 'image' ORDER BY id DESC LIMIT 1", uid)
	if err != nil {
		deleteIfPossible()
		return jsonError(200, "发送失败："+err.Error())
	}
	if last != nil && nowUnix()-rowInt(last, "created_at") < 5 {
		deleteIfPossible()
		return jsonError(200, "请勿重复发送相同图片")
	}

	if _, err := a.exec(ctx, "INSERT INTO messages (user_id, type, content, created_at) VALUES (?, 'image', ?, ?)", uid, imageURL, nowUnix()); err != nil {
		deleteIfPossible()
		return jsonError(200, "发送失败："+err.Error())
	}
	_, _ = a.exec(ctx, "UPDATE users SET last_seen = ? WHERE id = ?", nowUnix(), uid)
	a.trimMessages(ctx)
	a.trimPhotos(ctx)
	return jsonOK(map[string]any{"msg": "图片已发送"})
}

// trimMessages 仅保留最新 500 条消息。
func (a *App) trimMessages(ctx context.Context) {
	rows, err := a.queryAll(ctx, "SELECT id, type, content FROM messages WHERE id NOT IN (SELECT id FROM (SELECT id FROM messages ORDER BY id DESC LIMIT 500) AS t)")
	if err != nil || len(rows) == 0 {
		return
	}
	ids := make([]int64, 0, len(rows))
	for _, r := range rows {
		id := rowInt(r, "id")
		ids = append(ids, id)
		if rowString(r, "type") == "image" {
			if a.files != nil {
				_ = a.files.DeleteFile(ctx, rowString(r, "content"))
			}
		}
	}
	if len(ids) == 0 {
		return
	}
	placeholders := strings.TrimSuffix(strings.Repeat("?,", len(ids)), ",")
	args := make([]any, len(ids))
	for i, id := range ids {
		args[i] = id
	}
	_, _ = a.exec(ctx, "DELETE FROM messages WHERE id IN ("+placeholders+")", args...)
}

// trimPhotos 仅保留最新 50 张图片原件（数据库行保留）。
func (a *App) trimPhotos(ctx context.Context) {
	rows, err := a.queryAll(ctx, "SELECT id, content FROM messages WHERE type = 'image' ORDER BY id DESC")
	if err != nil || len(rows) <= maxPhotosKeep {
		return
	}
	if a.files == nil {
		return
	}
	for _, r := range rows[maxPhotosKeep:] {
		if url := rowString(r, "content"); url != "" {
			_ = a.files.DeleteFile(ctx, url)
		}
	}
}
