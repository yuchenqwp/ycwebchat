// Package store 定义聊天系统需要的存储抽象。
// js/wasm 构建时使用 jsstore_wasm.go 里的 JS 桥接实现（D1 / Postgres 等由 JS 适配器提供）。
package store

import "context"

// Row 是一行查询结果。值来自 JSON 解析，整数可能为 float64。
type Row map[string]any

// ExecResult 表示一次写操作的结果。
type ExecResult struct {
	Changes int64
	LastID  int64
}

// Store 是聊天系统需要的全部持久化能力。
type Store interface {
	// Init 创建 / 修复数据表（幂等）。
	Init(ctx context.Context) error
	// All 执行查询并返回全部行。
	All(ctx context.Context, sql string, args ...any) ([]Row, error)
	// Exec 执行写操作并返回影响行数。
	Exec(ctx context.Context, sql string, args ...any) (ExecResult, error)
}

// FileStore 是可选的图片对象存储。JS 适配器可同时实现该接口。
type FileStore interface {
	// PutFile 保存图片，返回可公开访问的 URL。
	PutFile(ctx context.Context, name, mime string, data []byte) (string, error)
	// DeleteFile 删除已保存的图片。
	DeleteFile(ctx context.Context, url string) error
}
