//go:build js && wasm

// Package jsutil 封装 Go wasm 与 JS 适配器之间的异步调用。
package jsutil

import (
	"context"
	"errors"
	"fmt"
	"syscall/js"
)

// Invoke 同步调用一个 JS 全局函数，并返回其返回值。
// 若 JS 函数返回 Promise，请使用 Call / Await。
func Invoke(name string, args ...any) (v js.Value, err error) {
	defer func() {
		if r := recover(); r != nil {
			err = fmt.Errorf("JS 调用 %s 失败: %v", name, r)
		}
	}()
	fn := js.Global().Get(name)
	if fn.Type() != js.TypeFunction {
		return js.Undefined(), fmt.Errorf("JS 函数 %s 不存在", name)
	}
	jsArgs := make([]any, len(args))
	for i, a := range args {
		jsArgs[i] = js.ValueOf(a)
	}
	return fn.Invoke(jsArgs...), nil
}

// Await 等待一个 JS Promise 完成并返回 resolve 的值。
func Await(ctx context.Context, prom js.Value) (v js.Value, err error) {
	if prom.Type() == js.TypeUndefined || prom.Type() == js.TypeNull {
		return prom, nil
	}
	if prom.Type() != js.TypeObject {
		return prom, nil
	}
	then := prom.Get("then")
	if then.Type() != js.TypeFunction {
		return prom, nil
	}

	type result struct {
		v   js.Value
		err error
	}
	ch := make(chan result, 1)

	thenFn := js.FuncOf(func(this js.Value, args []js.Value) any {
		var val js.Value
		if len(args) > 0 {
			val = args[0]
		} else {
			val = js.Undefined()
		}
		ch <- result{v: val}
		return nil
	})
	catchFn := js.FuncOf(func(this js.Value, args []js.Value) any {
		msg := "JS Promise 失败"
		if len(args) > 0 {
			msg = args[0].String()
		}
		ch <- result{err: errors.New(msg)}
		return nil
	})
	defer thenFn.Release()
	defer catchFn.Release()

	prom.Call("then", thenFn).Call("catch", catchFn)

	select {
	case r := <-ch:
		return r.v, r.err
	case <-ctx.Done():
		return js.Undefined(), ctx.Err()
	}
}

// Call 调用一个 JS 全局函数并等待其返回的 Promise。
func Call(ctx context.Context, name string, args ...any) (js.Value, error) {
	v, err := Invoke(name, args...)
	if err != nil {
		return js.Undefined(), err
	}
	return Await(ctx, v)
}

// CallString 调用返回 JSON 字符串的 JS 异步函数。
func CallString(ctx context.Context, name string, args ...any) (string, error) {
	v, err := Call(ctx, name, args...)
	if err != nil {
		return "", err
	}
	if v.Type() != js.TypeString {
		return "", fmt.Errorf("JS 函数 %s 返回值不是字符串", name)
	}
	return v.String(), nil
}

// Env 读取 JS 适配器提供的同步环境变量。
func Env(name, def string) string {
	v, err := Invoke("__yc_env_get", name)
	if err != nil || v.Type() != js.TypeString {
		return def
	}
	s := v.String()
	if s == "" {
		return def
	}
	return s
}
