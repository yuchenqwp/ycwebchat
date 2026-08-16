package app

import (
	"bytes"
	"embed"
	"fmt"
	"html/template"
	"strconv"
	"strings"
)

//go:embed templates/index.html templates/admin.html
var templateFS embed.FS

var (
	indexTmpl = template.Must(template.ParseFS(templateFS, "templates/index.html"))
	adminTmpl = template.Must(template.ParseFS(templateFS, "templates/admin.html"))
)

func renderIndex(data map[string]any) (string, error) {
	if nick, ok := data["MyNick"].(string); ok {
		data["NickJS"] = template.JS(jsQuote(nick))
	} else {
		data["NickJS"] = template.JS(`""`)
	}
	var buf bytes.Buffer
	if err := indexTmpl.Execute(&buf, data); err != nil {
		return "", fmt.Errorf("渲染页面失败: %w", err)
	}
	return buf.String(), nil
}

// jsQuote 返回安全嵌入 <script> 的 JavaScript 字符串字面量（含双引号）。
func jsQuote(s string) string {
	q := strconv.Quote(s)
	q = strings.ReplaceAll(q, "<", `\u003C`)
	q = strings.ReplaceAll(q, ">", `\u003E`)
	return q
}

func renderAdmin(data map[string]any) (string, error) {
	var buf bytes.Buffer
	if err := adminTmpl.Execute(&buf, data); err != nil {
		return "", fmt.Errorf("渲染后台页面失败: %w", err)
	}
	return buf.String(), nil
}

func geoBlockPage(reason string) string {
	return fmt.Sprintf(`<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0"><title>访问受限</title>
<style>body{margin:0;background:#0f1729;color:#e6e9f0;font-family:system-ui,"PingFang SC","Microsoft YaHei",sans-serif;
display:flex;align-items:center;justify-content:center;min-height:100vh;text-align:center}
.box{max-width:90vw;padding:30px}</style></head>
<body><div class="box"><h2 style="color:#f87171">🚫 访问受限</h2>
<p style="color:#aeb6cf">%s</p></div></body></html>`, template.HTMLEscapeString(reason))
}
