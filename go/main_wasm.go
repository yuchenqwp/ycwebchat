//go:build js && wasm

package main

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"syscall/js"

	"ycwebchat/app"
	"ycwebchat/jsutil"
	"ycwebchat/store"
)

func main() {
	st := store.NewJSStore()
	var files store.FileStore
	if f, ok := st.(store.FileStore); ok {
		files = f
	}

	secret := jsutil.Env("SESSION_SECRET", "")
	if secret == "" {
		b := make([]byte, 32)
		if _, err := rand.Read(b); err == nil {
			secret = hex.EncodeToString(b)
		} else {
			secret = "ycwebchat-insecure-dev-secret"
		}
	}

	cfg := app.Config{
		SiteName:      jsutil.Env("SITE_NAME", "简易聊天室"),
		AdminPass:     jsutil.Env("ADMIN_PASS", "Xjs20120707"),
		SessionSecret: []byte(secret),
		MaxImageBytes: 40 * 1024 * 1024,
		GeoLookup: func(ctx context.Context, ip string) *app.GeoInfo {
			out, err := jsutil.CallString(ctx, "__yc_geo_lookup", ip)
			if err != nil {
				return nil
			}
			var g struct {
				Country string `json:"country"`
				Proxy   bool   `json:"proxy"`
			}
			if err := json.Unmarshal([]byte(out), &g); err != nil {
				return nil
			}
			if g.Country == "" && !g.Proxy {
				return nil
			}
			return &app.GeoInfo{Country: g.Country, Proxy: g.Proxy}
		},
	}

	application := app.New(cfg, st, files)

	js.Global().Set("__yc_handleRequest", js.FuncOf(func(this js.Value, args []js.Value) any {
		if len(args) == 0 {
			// 返回一个已拒绝的 Promise。
			return js.Global().Get("Promise").New(js.FuncOf(func(this js.Value, args []js.Value) any {
				if len(args) > 1 {
					args[1].Invoke("缺少请求参数")
				}
				return nil
			}))
		}
		reqJSON := args[0].String()
		return newHandlePromise(application, reqJSON)
	}))

	select {}
}

func newHandlePromise(a *app.App, reqJSON string) js.Value {
	handler := js.FuncOf(func(this js.Value, args []js.Value) any {
		resolve := js.Undefined()
		reject := js.Undefined()
		if len(args) > 0 {
			resolve = args[0]
		}
		if len(args) > 1 {
			reject = args[1]
		}
		go func() {
			var req app.Request
			if err := json.Unmarshal([]byte(reqJSON), &req); err != nil {
				if reject.Type() == js.TypeFunction {
					reject.Invoke(err.Error())
				}
				return
			}
			resp := a.Handle(&req)
			b, err := json.Marshal(resp)
			if err != nil {
				if reject.Type() == js.TypeFunction {
					reject.Invoke(err.Error())
				}
				return
			}
			if resolve.Type() == js.TypeFunction {
				resolve.Invoke(string(b))
			}
		}()
		return nil
	})
	promise := js.Global().Get("Promise").New(handler)
	handler.Release()
	return promise
}
