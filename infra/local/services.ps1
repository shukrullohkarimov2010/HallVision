# Local (no Docker) service supervisor.  Usage: .\infra\local\services.ps1 start|stop|status [name...]
# Infra: redis, mailpit, s3.   App (added by later tasks): backend, queue, scheduler, reverb, ai, web.
param([Parameter(Position = 0)][string]$Action = "status", [Parameter(Position = 1, ValueFromRemainingArguments)][string[]]$Names)
. "$PSScriptRoot\env.ps1"
$root = (Resolve-Path "$PSScriptRoot\..\..").Path
$run = "$env:HV_TOOLS\run"; $logs = "$env:HV_TOOLS\logs"
New-Item -ItemType Directory -Force $run, $logs, "$env:HV_TOOLS\data\redis", "$env:HV_TOOLS\data\mailpit" | Out-Null

function EnvVal($k, $d) { $f = "$root\.env"; if (Test-Path $f) { $m = Select-String -Path $f -Pattern "^$k=(.*)$"; if ($m) { return $m.Matches[0].Groups[1].Value } }; return $d }
$moto = "$env:HV_TOOLS\venv-moto\Scripts"

$services = [ordered]@{
    redis     = @{ exe = "C:\OSPanel\modules\Redis-7.2\redis-server.exe"; args = @("--port", (EnvVal REDIS_PORT 6390), "--bind", "127.0.0.1", "--dir", "$env:HV_TOOLS\data\redis", "--save", "60 1000", "--appendonly", "no"); port = (EnvVal REDIS_PORT 6390); dir = $root }
    mailpit   = @{ exe = "$env:HV_TOOLS\bin\mailpit.exe"; args = @("--smtp", "127.0.0.1:1025", "--listen", "127.0.0.1:8025", "--database", "$env:HV_TOOLS\data\mailpit\mailpit.db"); port = 8025; dir = $root }
    s3        = @{ exe = "$moto\moto_server.exe"; args = @("-H", "127.0.0.1", "-p", "9100"); port = 9100; dir = $root }
    backend   = @{ exe = "php"; args = @("artisan", "serve", "--host=127.0.0.1", "--port=8080", "--no-reload"); port = 8080; dir = "$root\backend"; needs = "backend\artisan" }
    queue     = @{ exe = "php"; args = @("artisan", "queue:work", "--queue=broadcasts,default,notifications", "--tries=3", "--sleep=1"); port = 0; dir = "$root\backend"; needs = "backend\artisan" }
    scheduler = @{ exe = "php"; args = @("artisan", "schedule:work"); port = 0; dir = "$root\backend"; needs = "backend\artisan" }
    reverb    = @{ exe = "php"; args = @("artisan", "reverb:start", "--host=127.0.0.1", "--port=8081"); port = 8081; dir = "$root\backend"; needs = "backend\artisan" }
    ai        = @{ exe = "$root\ai-service\.venv\Scripts\python.exe"; args = @("-m", "uvicorn", "app.main:app", "--host", "127.0.0.1", "--port", "8001"); port = 8001; dir = "$root\ai-service"; needs = "ai-service\.venv" }
    web       = @{ exe = "npm.cmd"; args = @("run", "dev", "--", "--host", "127.0.0.1"); port = 5173; dir = "$root\web"; needs = "web\package.json" }
}
$selected = if ($Names) { $Names } else { $services.Keys }

function IsUp($n) { $pf = "$run\$n.pid"; if (-not (Test-Path $pf)) { return $false }; $p = Get-Process -Id ([int](Get-Content $pf)) -ErrorAction SilentlyContinue; return [bool]$p }
foreach ($n in $selected) {
    $s = $services[$n]; if (-not $s) { Write-Warning "unknown service $n"; continue }
    switch ($Action) {
        "start" {
            if ($s.needs -and -not (Test-Path "$root\$($s.needs)")) { "{0,-10} skipped (not created yet)" -f $n; continue }
            if (IsUp $n) { "{0,-10} already running" -f $n; continue }
            $p = Start-Process -FilePath $s.exe -ArgumentList $s.args -WorkingDirectory $s.dir -WindowStyle Hidden -PassThru -RedirectStandardOutput "$logs\$n.out.log" -RedirectStandardError "$logs\$n.err.log"
            $p.Id | Set-Content "$run\$n.pid"; "{0,-10} started pid {1}" -f $n, $p.Id
        }
        "stop" {
            if (IsUp $n) { $id = [int](Get-Content "$run\$n.pid"); & taskkill /PID $id /T /F | Out-Null; Remove-Item "$run\$n.pid" -Force; "{0,-10} stopped" -f $n } else { "{0,-10} not running" -f $n }
        }
        default { "{0,-10} {1}" -f $n, $(if (IsUp $n) { "UP" } else { "down" }) }
    }
}
