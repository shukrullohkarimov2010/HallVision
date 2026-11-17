# Local (no Docker) service supervisor.  Usage: .\infra\local\services.ps1 start|stop|status [name...]
# Infra: mysql (own instance, data on $HV_TOOLS вЂ” see mysql_init.ps1), mailpit, s3 (no Redis: queues, cache and rate limits use MySQL).   App (added by later tasks): backend, queue, scheduler, reverb, ai, web.
param([Parameter(Position = 0)][string]$Action = "status", [Parameter(Position = 1, ValueFromRemainingArguments)][string[]]$Names)
. "$PSScriptRoot\env.ps1"
$root = (Resolve-Path "$PSScriptRoot\..\..").Path
$run = "$env:HV_TOOLS\run"; $logs = "$env:HV_TOOLS\logs"
New-Item -ItemType Directory -Force $run, $logs, "$env:HV_TOOLS\data\mailpit" | Out-Null

function EnvVal($k, $d) { $f = "$root\.env"; if (Test-Path $f) { $m = Select-String -Path $f -Pattern "^$k=(.*)$"; if ($m) { return $m.Matches[0].Groups[1].Value } }; return $d }
$moto = "$env:HV_TOOLS\venv-moto\Scripts"

$services = [ordered]@{
    mysql     = @{ exe = "$env:HV_MYSQL_BASE\bin\mysqld.exe"; args = @("--defaults-file=`"$env:HV_TOOLS\mysql\my.ini`""); port = [int]$env:HV_MYSQL_PORT; dir = $root }
    mailpit  = @{ exe = "$env:HV_TOOLS\bin\mailpit.exe"; args = @("--smtp", "127.0.0.1:1025", "--listen", "127.0.0.1:8025", "--database", "$env:HV_TOOLS\data\mailpit\mailpit.db"); port = 8025; dir = $root }
    s3        = @{ exe = "$moto\moto_server.exe"; args = @("-H", "127.0.0.1", "-p", "9100"); port = 9100; dir = $root }
    backend   = @{ exe = "php"; args = @("artisan", "serve", "--host=$(if ($env:HV_BACKEND_HOST) { $env:HV_BACKEND_HOST } else { '127.0.0.1' })", "--port=8080", "--no-reload"); port = 8080; dir = "$root\backend"; needs = "backend\artisan" }
    phone     = @{ exe = "php"; args = @("artisan", "serve", "--host=0.0.0.0", "--port=8090", "--no-reload"); port = 8090; dir = "$root\backend"; needs = "backend\artisan" }   # same API for a phone on the LAN (APK), not started by `up`
    queue     = @{ exe = "php"; args = @("artisan", "queue:work", "--queue=observations,broadcasts,notifications,default", "--tries=3", "--sleep=1"); port = 0; dir = "$root\backend"; needs = "backend\artisan" }
    scheduler = @{ exe = "php"; args = @("artisan", "schedule:work"); port = 0; dir = "$root\backend"; needs = "backend\artisan" }
    reverb    = @{ exe = "php"; args = @("artisan", "reverb:start", "--host=127.0.0.1", "--port=8081"); port = 8081; dir = "$root\backend"; needs = "backend\artisan" }
    ai        = @{ exe = "$root\ai-service\.venv\Scripts\python.exe"; args = @("-m", "uvicorn", "app.main:app", "--host", "127.0.0.1", "--port", "8001"); port = 8001; dir = "$root\ai-service"; needs = "ai-service\.venv" }
    web       = @{ exe = "npm.cmd"; args = @("run", "dev", "--", "--host", "127.0.0.1"); port = 5173; dir = "$root\web"; needs = "web\package.json" }
}
$selected = @(if ($Names) { $Names } else { $services.Keys | Where-Object { $_ -ne "phone" } })   # "phone" (LAN API for the APK) only on request
if ($Action -eq "stop") { [array]::Reverse($selected) }   # apps first, MySQL last

function IsUp($n) { $pf = "$run\$n.pid"; if (-not (Test-Path $pf)) { return $false }; $p = Get-Process -Id ([int](Get-Content $pf)) -ErrorAction SilentlyContinue; return [bool]$p }
function PortOpen($port) { $c = New-Object Net.Sockets.TcpClient; try { $c.Connect("127.0.0.1", $port); return $true } catch { return $false } finally { $c.Close() } }
foreach ($n in $selected) {
    $s = $services[$n]; if (-not $s) { Write-Warning "unknown service $n"; continue }
    switch ($Action) {
        "start" {
            if ($s.needs -and -not (Test-Path "$root\$($s.needs)")) { "{0,-10} skipped (not created yet)" -f $n; continue }
            if (IsUp $n) { "{0,-10} already running" -f $n; continue }
            if ($n -eq "mysql") { & "$PSScriptRoot\mysql_init.ps1" }
            $p = Start-Process -FilePath $s.exe -ArgumentList $s.args -WorkingDirectory $s.dir -WindowStyle Hidden -PassThru -RedirectStandardOutput "$logs\$n.out.log" -RedirectStandardError "$logs\$n.err.log"
            $p.Id | Set-Content "$run\$n.pid"; "{0,-10} started pid {1}" -f $n, $p.Id
            if ($n -eq "mysql") {   # the app services need the database, wait until it accepts connections
                $t = 0; while (-not (PortOpen $s.port) -and $t -lt 60) { Start-Sleep 1; $t++ }
                if (-not (PortOpen $s.port)) { throw "mysql did not start, see $logs\mysql.err.log" }
            }
        }
        "stop" {
            if (IsUp $n) {
                $id = [int](Get-Content "$run\$n.pid")
                if ($n -eq "mysql") {   # clean InnoDB shutdown instead of killing the process
                    & "$env:HV_MYSQL_BASE\bin\mysqladmin.exe" -h 127.0.0.1 -P $s.port -uroot shutdown
                    Wait-Process -Id $id -Timeout 60 -ErrorAction SilentlyContinue
                }
                if (Get-Process -Id $id -ErrorAction SilentlyContinue) { & taskkill /PID $id /T /F | Out-Null }
                Remove-Item "$run\$n.pid" -Force; "{0,-10} stopped" -f $n
            } else { "{0,-10} not running" -f $n }
        }
        default { "{0,-10} {1}" -f $n, $(if (IsUp $n) { "UP" } else { "down" }) }
    }
}
