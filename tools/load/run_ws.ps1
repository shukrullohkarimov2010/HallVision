# WebSocket load stand for T50 (Windows, no Docker): a SEPARATE backend stand and a SEPARATE Reverb with BROADCAST_CONNECTION=reverb,
# so the running dev stand (:8080, Reverb :8081, demo database) is not touched. Runs tools/load/ws_load.py against it.
#   powershell -File tools/load/run_ws.ps1 -Clients 100 -Rate 2 -Duration 120
# Needs a Python with `websockets` and `httpx` (a throwaway venv, NOT a project dependency):
#   uv venv $env:HV_TOOLS\venv-wsload --python 3.11; uv pip install --python $env:HV_TOOLS\venv-wsload\Scripts\python.exe websockets httpx
# The database $Database is recreated (migrate:fresh + seeders) and the DB user of .env needs privileges on it.
param(
    [int]$Clients = 100, [double]$Rate = 2, [int]$Duration = 120, [int]$Workers = 4, [int]$QueueWorkers = 2, [int]$QueueSleep = 1,
    [int]$BasePort = 8101, [int]$ReverbPort = 8092, [string]$Database = "hallvision_ws", [string]$Python = ""
)
$ErrorActionPreference = "Stop"
$root = Resolve-Path "$PSScriptRoot\..\.."
. "$root\infra\local\env.ps1"
$backend = Join-Path $root "backend"
if (-not $Python) { $Python = Join-Path $env:HV_TOOLS "venv-wsload\Scripts\python.exe" }
$logDir = Join-Path $env:TEMP ("hv-ws-" + [guid]::NewGuid().ToString("N").Substring(0, 8))   # unique per run: two runs must never share caches
New-Item -ItemType Directory -Force $logDir | Out-Null
# On Windows two processes can bind the same port (SO_REUSEADDR) and a stale stand would silently answer: refuse to start.
function PortOpen($port) { $c = New-Object Net.Sockets.TcpClient; try { $c.Connect("127.0.0.1", $port); return $true } catch { return $false } finally { $c.Close() } }
foreach ($port in (@($BasePort .. ($BasePort + $Workers - 1)) + $ReverbPort)) { if (PortOpen $port) { throw "port $port is already in use" } }

$key = "wsload" + [guid]::NewGuid().ToString("N").Substring(0, 12)
$env:DB_DATABASE = $Database
$env:CACHE_STORE = "database"; $env:QUEUE_CONNECTION = "database"; $env:SESSION_DRIVER = "array"
$env:BROADCAST_CONNECTION = "reverb"
$env:REVERB_APP_ID = "wsload"; $env:REVERB_APP_KEY = $key; $env:REVERB_APP_SECRET = [guid]::NewGuid().ToString("N")
$env:REVERB_HOST = "127.0.0.1"; $env:REVERB_PORT = "$ReverbPort"; $env:REVERB_SCHEME = "http"
$env:REVERB_SERVER_HOST = "127.0.0.1"; $env:REVERB_SERVER_PORT = "$ReverbPort"
$env:APP_ENV = "local"; $env:APP_DEBUG = "false"; $env:LOG_LEVEL = "error"; $env:APP_URL = "http://127.0.0.1:$BasePort"
# config/route/event caches in the temp dir (APP_*_CACHE), bootstrap/cache of the dev server is not touched
$cacheDir = $logDir.Substring(2)
$env:APP_CONFIG_CACHE = "$cacheDir\config.php"; $env:APP_ROUTES_CACHE = "$cacheDir\routes.php"; $env:APP_EVENTS_CACHE = "$cacheDir\events.php"

$procs = @()
try {
    Push-Location $backend
    $db = (php artisan tinker --execute "echo config('database.connections.' . config('database.default') . '.database') . '|' . config('broadcasting.default') . '|' . config('broadcasting.connections.reverb.options.port');").Trim()
    if ($db -ne "$Database|reverb|$ReverbPort") { throw "refusing to run: artisan resolves '$db', expected '$Database|reverb|$ReverbPort'" }
    php artisan migrate:fresh --seed --force | Out-Null; if ($LASTEXITCODE -ne 0) { throw "migrate failed" }
    php artisan db:seed --class=DemoSeeder --force | Out-Null; if ($LASTEXITCODE -ne 0) { throw "DemoSeeder failed" }
    php artisan config:cache | Out-Null; php artisan route:cache | Out-Null; php artisan event:cache | Out-Null

    $ini = @("-d", "zend_extension=opcache", "-d", "opcache.enable_cli=1", "-d", "opcache.validate_timestamps=0", "-d", "memory_limit=512M")
    $urls = @()
    for ($i = 0; $i -lt $Workers; $i++) {
        $port = $BasePort + $i
        $procs += Start-Process php -WorkingDirectory (Join-Path $backend "public") -ArgumentList ($ini + @("-S", "127.0.0.1:$port", (Join-Path $backend "vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php"))) -PassThru -WindowStyle Hidden -RedirectStandardError "$logDir\web-$port.err" -RedirectStandardOutput "$logDir\web-$port.out"
        $urls += "http://127.0.0.1:$port"
    }
    $reverb = Start-Process php -ArgumentList @("artisan", "reverb:start", "--host=127.0.0.1", "--port=$ReverbPort") -WorkingDirectory $backend -PassThru -WindowStyle Hidden -RedirectStandardError "$logDir\reverb.err" -RedirectStandardOutput "$logDir\reverb.out"
    $procs += $reverb
    for ($i = 0; $i -lt $QueueWorkers; $i++) {
        $procs += Start-Process php -ArgumentList ($ini + @("artisan", "queue:work", "database", "--queue=observations,broadcasts,notifications,default", "--sleep=$QueueSleep", "--tries=3")) -WorkingDirectory $backend -PassThru -WindowStyle Hidden -RedirectStandardError "$logDir\queue-$i.err" -RedirectStandardOutput "$logDir\queue-$i.out"
    }
    Pop-Location
    Start-Sleep 4
    "stand: web $($urls -join ' '), reverb :$ReverbPort (pid $($reverb.Id)), $QueueWorkers queue workers (--sleep=$QueueSleep), BROADCAST_CONNECTION=reverb, database $Database"

    function Sample { $reverb.Refresh(); [pscustomobject]@{ cpu = $reverb.TotalProcessorTime.TotalSeconds; ws = $reverb.WorkingSet64 / 1MB; t = Get-Date } }
    $s0 = Sample
    "reverb idle: working set {0:N0} MB" -f $s0.ws
    $out = "$logDir\ws_load.out"
    $client = Start-Process $Python -ArgumentList @("-I", (Join-Path $PSScriptRoot "ws_load.py"), "--api", ($urls -join ","), "--ws", "127.0.0.1:$ReverbPort", "--app-key", $key, "--clients", $Clients, "--rate", $Rate, "--duration", $Duration) -PassThru -WindowStyle Hidden -RedirectStandardOutput $out -RedirectStandardError "$logDir\ws_load.err"
    $peak = $s0.ws; $prev = $s0; $cpuPct = @()
    while (-not $client.HasExited) {
        Start-Sleep 2
        $s = Sample
        $peak = [math]::Max($peak, $s.ws)
        $cpuPct += 100 * ($s.cpu - $prev.cpu) / (($s.t - $prev.t).TotalSeconds * 1)   # percent of ONE core (Reverb is single-threaded)
        $prev = $s
    }
    $s1 = Sample
    Get-Content $out
    if ((Get-Item "$logDir\ws_load.err").Length -gt 0) { "--- ws_load stderr ---"; Get-Content "$logDir\ws_load.err" }
    "reverb: working set idle {0:N0} MB, peak {1:N0} MB, end {2:N0} MB; CPU time {3:N1} s over {4:N0} s, avg {5:N0}% / max {6:N0}% of one core (2 s samples, {7} samples)" -f $s0.ws, $peak, $s1.ws, ($s1.cpu - $s0.cpu), ($s1.t - $s0.t).TotalSeconds, ($cpuPct | Measure-Object -Average).Average, ($cpuPct | Measure-Object -Maximum).Maximum, $cpuPct.Count
    $qs = php (Join-Path $backend "artisan") tinker --execute "echo DB::table('jobs')->count() . ' jobs left, ' . DB::table('failed_jobs')->count() . ' failed';"
    "queue after the run: $qs"
    "logs: $logDir"
}
finally {
    $procs | ForEach-Object { if (-not $_.HasExited) { Stop-Process -Id $_.Id -Force -ErrorAction SilentlyContinue } }
    if ((Get-Location).Path -eq $backend) { Pop-Location }
    Start-Sleep 1
    Remove-Item "$logDir\config.php", "$logDir\routes.php", "$logDir\events.php" -Force -ErrorAction SilentlyContinue   # logs stay
}
