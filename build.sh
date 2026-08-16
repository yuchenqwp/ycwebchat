#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/go"

echo "==> 编译 Go -> WASM"
GOOS=js GOARCH=wasm go build -o ../workers/main.wasm .

echo "==> 复制 wasm_exec.js"
GOROOT=$(go env GOROOT)
if [ -f "$GOROOT/lib/wasm/wasm_exec.js" ]; then
  cp "$GOROOT/lib/wasm/wasm_exec.js" ../workers/wasm_exec.js
else
  cp "$GOROOT/misc/wasm/wasm_exec.js" ../workers/wasm_exec.js
fi

echo "==> 同步到 Vercel 适配器"
cp ../workers/main.wasm ../vercel/api/main.wasm
cp ../workers/wasm_exec.js ../vercel/api/wasm_exec.js

echo "完成：workers/ 与 vercel/api/ 已就绪"
