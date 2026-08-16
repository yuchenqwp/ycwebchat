//go:build js && wasm

package store

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"fmt"

	"ycwebchat/jsutil"
)

type jsStore struct{}

// NewJSStore 创建通过 JS 适配器访问数据库 / 对象存储的实现。
// JS 适配器需提供以下全局函数（均可返回 Promise，除 __yc_env_get 外）：
//
//	__yc_db_init() -> Promise<string>                      初始化表结构，返回 JSON 字符串
//	__yc_db_all(sql, paramsJSON) -> Promise<string>        执行查询，返回 JSON 数组字符串
//	__yc_db_exec(sql, paramsJSON) -> Promise<string>       执行写操作，返回 {"changes":n} 字符串
//	__yc_file_put(name, mime, base64) -> Promise<string>   保存图片，返回 {"url":"..."} 字符串
//	__yc_file_delete(url) -> Promise<string>               删除图片，返回任意 JSON 字符串
func NewJSStore() Store {
	return &jsStore{}
}

func (s *jsStore) Init(ctx context.Context) error {
	out, err := jsutil.CallString(ctx, "__yc_db_init")
	if err != nil {
		return fmt.Errorf("初始化数据库失败: %w", err)
	}
	var r struct {
		OK  bool   `json:"ok"`
		Msg string `json:"msg"`
	}
	if err := json.Unmarshal([]byte(out), &r); err == nil {
		if !r.OK && r.Msg != "" {
			return fmt.Errorf("初始化数据库失败: %s", r.Msg)
		}
	}
	return nil
}

func (s *jsStore) All(ctx context.Context, sql string, args ...any) ([]Row, error) {
	params, err := json.Marshal(args)
	if err != nil {
		return nil, err
	}
	out, err := jsutil.CallString(ctx, "__yc_db_all", sql, string(params))
	if err != nil {
		return nil, fmt.Errorf("查询失败: %w", err)
	}
	rows := []Row{}
	if err := json.Unmarshal([]byte(out), &rows); err != nil {
		return nil, fmt.Errorf("解析查询结果失败: %w", err)
	}
	return rows, nil
}

func (s *jsStore) Exec(ctx context.Context, sql string, args ...any) (ExecResult, error) {
	params, err := json.Marshal(args)
	if err != nil {
		return ExecResult{}, err
	}
	out, err := jsutil.CallString(ctx, "__yc_db_exec", sql, string(params))
	if err != nil {
		return ExecResult{}, fmt.Errorf("写入失败: %w", err)
	}
	var r struct {
		Changes int64 `json:"changes"`
		LastID  int64 `json:"lastId"`
	}
	if err := json.Unmarshal([]byte(out), &r); err != nil {
		return ExecResult{}, fmt.Errorf("解析写入结果失败: %w", err)
	}
	return ExecResult{Changes: r.Changes, LastID: r.LastID}, nil
}

func (s *jsStore) PutFile(ctx context.Context, name, mime string, data []byte) (string, error) {
	b64 := base64.StdEncoding.EncodeToString(data)
	out, err := jsutil.CallString(ctx, "__yc_file_put", name, mime, b64)
	if err != nil {
		return "", fmt.Errorf("图片保存失败: %w", err)
	}
	var r struct {
		URL string `json:"url"`
	}
	if err := json.Unmarshal([]byte(out), &r); err != nil {
		return "", fmt.Errorf("解析图片保存结果失败: %w", err)
	}
	if r.URL == "" {
		return "", fmt.Errorf("图片保存失败：适配器未返回 URL")
	}
	return r.URL, nil
}

func (s *jsStore) DeleteFile(ctx context.Context, url string) error {
	_, err := jsutil.CallString(ctx, "__yc_file_delete", url)
	if err != nil {
		return fmt.Errorf("图片删除失败: %w", err)
	}
	return nil
}
