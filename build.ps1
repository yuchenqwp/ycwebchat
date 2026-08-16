$ErrorActionPreference = "Stop"
Set-Location (Join-Path $PSScriptRoot "go")

Write-Host "==> 编译 Go -> WASM"
$env:GOOS = "js"
$env:GOARCH = "wasm"
go build -o ../workers/main.wasm .

Write-Host "==> 复制 wasm_exec.js"
$goroot = go env GOROOT
$wasmExec = "$goroot\lib\wasm\wasm_exec.js"
if (-not (Test-Path $wasmExec)) { $wasmExec = "$goroot\misc\wasm\wasm_exec.js" }
Copy-Item $wasmExec "../workers/wasm_exec.js" -Force

Write-Host "==> 同步到 Vercel 适配器"
Copy-Item "../workers/main.wasm" "../vercel/api/main.wasm" -Force
Copy-Item "../workers/wasm_exec.js" "../vercel/api/wasm_exec.js" -Force

Write-Host "完成：workers/ 与 vercel/api/ 已就绪"
