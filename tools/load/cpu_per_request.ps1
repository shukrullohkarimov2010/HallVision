# CPU time per request of ONE php -S worker (OPcache, cached config/routes), one sequential client: separates the cost of a
# request from queueing on a busy machine (T50, docs/LOAD_REPORT.md). Run it for two checkouts to compare code versions.
#   powershell -File tools/load/cpu_per_request.ps1 -Fixture D:\hallvision-tools\tmp\fixture-load.json
param(
    [string]$Backend = "",             # backend directory to measure (default: this checkout)
    [string]$Fixture = "",
    [string]$Database = "hallvision_load",
    [int]$Port = 8291, [int]$N = 150, [switch]$Persistent,
    [string[]]$Kinds = @("up", "observations", "heartbeat", "hall-state")
)
$ErrorActionPreference = "Stop"
$root = Resolve-Path "$PSScriptRoot\..\.."
if (-not $Backend) { $Backend = Join-Path $root "backend" }
if (-not $Fixture) { $Fixture = Join-Path $PSScriptRoot "fixture.json" }
$py = Join-Path $root "edge\.venv\Scripts\python.exe"
$dir = Join-Path $env:TEMP "hv-cpu-$PID"
New-Item -ItemType Directory -Force $dir | Out-Null
$lock = Join-Path $root ".git\hv-load.lock"
while ($true) { try { New-Item -ItemType Directory $lock -ErrorAction Stop | Out-Null; break } catch { Start-Sleep 5 } }
$proc = $null
try {
    $env:DB_DATABASE = $Database; $env:CACHE_STORE = "database"; $env:QUEUE_CONNECTION = "database"; $env:BROADCAST_CONNECTION = "log"
    $env:SESSION_DRIVER = "array"; $env:LOG_LEVEL = "error"; $env:APP_DEBUG = "false"
    if ($Persistent) { $env:DB_PERSISTENT = "true" } else { Remove-Item Env:DB_PERSISTENT -ErrorAction SilentlyContinue }
    $d = $dir.Substring(2)
    $env:APP_CONFIG_CACHE = "$d\config.php"; $env:APP_ROUTES_CACHE = "$d\routes.php"; $env:APP_EVENTS_CACHE = "$d\events.php"
    Push-Location $Backend
    php artisan config:cache | Out-Null; php artisan route:cache | Out-Null; php artisan event:cache | Out-Null
    Pop-Location
    $ini = @("-d", "zend_extension=opcache", "-d", "opcache.enable_cli=1", "-d", "opcache.validate_timestamps=0", "-d", "memory_limit=512M")
    $proc = Start-Process php -WorkingDirectory (Join-Path $Backend "public") -ArgumentList ($ini + @("-S", "127.0.0.1:$Port", (Join-Path $Backend "vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php"))) -PassThru -WindowStyle Hidden -RedirectStandardError "$dir\web.err" -RedirectStandardOutput "$dir\web.out"
    Start-Sleep 3
    foreach ($kind in $Kinds) {
        $proc.Refresh(); $c0 = $proc.TotalProcessorTime.TotalMilliseconds
        & $py "$PSScriptRoot\cpu_probe.py" --api "http://127.0.0.1:$Port" --fixture $Fixture --n $N --kind $kind
        $proc.Refresh(); $c1 = $proc.TotalProcessorTime.TotalMilliseconds
        "   server CPU per request: {0:N1} ms (includes the warm-up request and the login of hall-state)" -f (($c1 - $c0) / ($N + 1))
    }
}
finally {
    if ($proc -and -not $proc.HasExited) { Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue }
    if ((Get-Location).Path -like "*backend*") { Pop-Location -ErrorAction SilentlyContinue }
    Remove-Item $lock -Force -Recurse -ErrorAction SilentlyContinue
    Remove-Item $dir -Force -Recurse -ErrorAction SilentlyContinue
}
