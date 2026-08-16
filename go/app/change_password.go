package app

import (
	"context"
	"unicode/utf8"

	"golang.org/x/crypto/bcrypt"
)

// handleChangePassword 修改当前登录账户密码。
func (a *App) handleChangePassword(req *Request) *Response {
	ctx := context.Background()
	if _, _, ok := a.currentUser(req); !ok {
		return jsonError(200, "未登录，请刷新页面重新登录")
	}

	p, _ := a.parseSession(req.Headers["cookie"])
	oldPass := a.fieldRaw(req, "old")
	newPass := a.fieldRaw(req, "new")
	if utf8.RuneCountInString(newPass) < 6 {
		return jsonError(200, "新密码至少 6 位")
	}

	user, err := a.queryOne(ctx, "SELECT password FROM users WHERE id = ?", p.UID)
	if err != nil {
		return jsonError(200, "修改失败："+err.Error())
	}
	if user == nil || bcrypt.CompareHashAndPassword([]byte(rowString(user, "password")), []byte(oldPass)) != nil {
		return jsonError(200, "原密码不正确")
	}

	hash, err := bcrypt.GenerateFromPassword([]byte(newPass), bcrypt.DefaultCost)
	if err != nil {
		return jsonError(200, "修改失败：密码加密失败")
	}
	_, err = a.exec(ctx, "UPDATE users SET password = ? WHERE id = ?", string(hash), p.UID)
	if err != nil {
		return jsonError(200, "修改失败："+err.Error())
	}
	return jsonOK(map[string]any{"msg": "密码修改成功，下次登录生效"})
}
