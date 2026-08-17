//go:build !js

// Package main 提供传统服务器部署入口（MySQL + 本地 uploads 目录）。
// 运行：go run ./cmd/server
package main

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"time"

	"ycwebchat/app"
	"ycwebchat/store"
)

type localFileStore struct {
	dir       string
	urlPrefix string
}

func (f *localFileStore) PutFile(_ context.Context, name, _ string, data []byte) (string, error) {
	if err := os.MkdirAll(f.dir, 0755); err != nil {
		return "", err
	}
	if err := os.WriteFile(filepath.Join(f.dir, name), data, 0644); err != nil {
		return "", err
	}
	return f.urlPrefix + "/" + name, nil
}

func (f *localFileStore) DeleteFile(_ context.Context, fileURL string) error {
	name := filepath.Base(fileURL)
	if name == "." || name == string(filepath.Separator) {
		return nil
	}
	return os.Remove(filepath.Join(f.dir, name))
}

func env(key, def string) string {
	if v := os.Getenv(key); v != "" {
		return v
	}
	return def
}

func geoLookup(ctx context.Context, ip string) *app.GeoInfo {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "https://ipapi.co/"+ip+"/json/", nil)
	if err != nil {
		return nil
	}
	req.Header.Set("User-Agent", "chat/1.0")
	client := &http.Client{Timeout: 2 * time.Second}
	resp, err := client.Do(req)
	if err != nil {
		return nil
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil
	}
	var j struct {
		CountryCode string `json:"country_code"`
		Proxy       bool   `json:"proxy"`
		Hosting     bool   `json:"hosting"`
	}
	if err := json.NewDecoder(resp.Body).Decode(&j); err != nil {
		return nil
	}
	if j.CountryCode == "" && !j.Proxy && !j.Hosting {
		return nil
	}
	return &app.GeoInfo{Country: j.CountryCode, Proxy: j.Proxy || j.Hosting}
}

func clientIP(r *http.Request) string {
	if v := strings.TrimSpace(strings.Split(r.Header.Get("CF-Connecting-IP"), ",")[0]); v != "" {
		return v
	}
	if v := strings.TrimSpace(strings.Split(r.Header.Get("X-Forwarded-For"), ",")[0]); v != "" {
		return v
	}
	if v := strings.TrimSpace(r.Header.Get("X-Real-IP")); v != "" {
		return v
	}
	host, _, err := net.SplitHostPort(r.RemoteAddr)
	if err == nil {
		return host
	}
	return r.RemoteAddr
}

func requestHeaders(r *http.Request) map[string]string {
	h := map[string]string{}
	for k, v := range r.Header {
		h[strings.ToLower(k)] = strings.Join(v, ", ")
	}
	return h
}

func buildRequestBody(r *http.Request) (*app.RequestBody, error) {
	ct := strings.ToLower(r.Header.Get("Content-Type"))
	body := &app.RequestBody{Fields: map[string]string{}, Files: map[string]*app.File{}}
	if r.Method != http.MethodPost {
		return body, nil
	}

	if strings.HasPrefix(ct, "multipart/form-data") {
		if err := r.ParseMultipartForm(32 << 20); err != nil {
			return nil, errors.New("解析表单失败：" + err.Error())
		}
		for k, v := range r.MultipartForm.Value {
			if len(v) > 0 {
				body.Fields[k] = v[0]
			}
		}
		for k, fhs := range r.MultipartForm.File {
			if k != "image" || len(fhs) == 0 {
				continue
			}
			fh := fhs[0]
			if fh.Size > 40*1024*1024 {
				return nil, errors.New("图片过大（最大 40MB）")
			}
			f, err := fh.Open()
			if err != nil {
				return nil, errors.New("读取图片失败：" + err.Error())
			}
			data, err := io.ReadAll(f)
			f.Close()
			if err != nil {
				return nil, errors.New("读取图片失败：" + err.Error())
			}
			body.Files[k] = &app.File{
				Name:       fh.Filename,
				Type:       fh.Header.Get("Content-Type"),
				Size:       len(data),
				DataBase64: base64.StdEncoding.EncodeToString(data),
			}
		}
		return body, nil
	}

	if err := r.ParseForm(); err != nil {
		return nil, errors.New("解析表单失败：" + err.Error())
	}
	for k, v := range r.PostForm {
		if len(v) > 0 {
			body.Fields[k] = v[0]
		}
	}
	return body, nil
}

func writeResponse(w http.ResponseWriter, resp *app.Response) {
	for k, v := range resp.Headers {
		w.Header().Set(k, v)
	}
	w.WriteHeader(resp.Status)
	_, _ = io.WriteString(w, resp.Body)
}

func main() {
	addr := env("ADDR", ":8080")
	dsn := env("DB_DSN", "")
	if dsn == "" {
		dsn = fmt.Sprintf("%s:%s@tcp(%s:%s)/%s?charset=utf8mb4&parseTime=true",
			env("DB_USER", "root"),
			env("DB_PASS", ""),
			env("DB_HOST", "127.0.0.1"),
			env("DB_PORT", "3306"),
			env("DB_NAME", "ycwebchat"),
		)
	}

	st, err := store.NewSQLStore(dsn)
	if err != nil {
		log.Fatalf("连接数据库失败: %v", err)
	}

	uploadDir := env("UPLOAD_DIR", "uploads")
	files := &localFileStore{dir: uploadDir, urlPrefix: "/uploads"}

	cfg := app.Config{
		SiteName:      env("SITE_NAME", "简易聊天室"),
		AdminPass:     env("ADMIN_PASS", "Xjs20120707"),
		SessionSecret: []byte(env("SESSION_SECRET", "ycwebchat-insecure-dev-secret-change-me")),
		MaxImageBytes: 40 * 1024 * 1024,
		GeoLookup:     geoLookup,
	}
	application := app.New(cfg, st, files)

	mux := http.NewServeMux()
	mux.Handle("/uploads/", http.StripPrefix("/uploads/", http.FileServer(http.Dir(uploadDir))))
	mux.HandleFunc("/", func(w http.ResponseWriter, r *http.Request) {
		body, err := buildRequestBody(r)
		if err != nil {
			resp := &app.Response{
				Status:  200,
				Headers: map[string]string{"Content-Type": "application/json; charset=utf-8"},
				Body:    fmt.Sprintf(`{"ok":false,"msg":"%s"}`, templateJSEscape(err.Error())),
			}
			writeResponse(w, resp)
			return
		}
		req := &app.Request{
			Method:   r.Method,
			Path:     r.URL.Path,
			Query:    r.URL.RawQuery,
			Headers:  requestHeaders(r),
			ClientIP: clientIP(r),
			Body:     body,
		}
		if c := r.Header.Get("CF-IPCountry"); c != "" {
			req.Geo = &app.GeoInfo{Country: strings.ToUpper(c), Proxy: false}
		} else if c := r.Header.Get("X-Vercel-IP-Country"); c != "" {
			req.Geo = &app.GeoInfo{Country: strings.ToUpper(c), Proxy: false}
		}
		writeResponse(w, application.Handle(req))
	})

	log.Printf("%s 监听在 %s（MySQL DSN 已配置）", cfg.SiteName, addr)
	if err := http.ListenAndServe(addr, mux); err != nil {
		log.Fatal(err)
	}
}

func templateJSEscape(s string) string {
	s = strings.ReplaceAll(s, `\`, `\`)
	s = strings.ReplaceAll(s, `"`, `\"`)
	s = strings.ReplaceAll(s, "\n", `\n`)
	s = strings.ReplaceAll(s, "\r", `\r`)
	s = strings.ReplaceAll(s, "<", `\u003C`)
	return s
}
