# Local load stand for T50 (Windows, no Docker): N `php -S` workers emulate php-fpm, M queue workers on the MySQL queue,
# data in the test database (never the dev one). Holds the shared test-DB lock while it runs.
#   powershell -File tools/load/run_local.ps1 -Devices 50 -Duration 300
param(
    [int]$Devices = 50, [int]$Cameras = 6, [int]$Workers = 8, [int]$QueueWorkers = 8, [int]$Duration = 300,
    [int]$HistoryVenues = 20, [int]$BasePort = 8201, [string]$Database = "hallvision_testing",
    [int]$QueueSleep = 1,       # queue:work --sleep (docker-compose.prod.yml uses 1)
    [int]$Screens = 100, [int]$Analytics = 20,   # hall-screen and analytics clients (docs/08 section 8)
    [double]$Churn = 0.01,      # see load_test.py --churn
    [string]$Steps = "",          # "devices:seconds,..." several profiles on one stand, e.g. "10:60,25:60,50:120"
    [switch]$SkipSeed,  # reuse the fixture/history already in the database (re-run without the ~3 min setup)
    [string]$Fixture = "",   # fixture file (default tools/load/fixture.json); use a private one together with -Database hallvision_load
    [switch]$Persistent,    # DB_PERSISTENT=true: workers keep their MySQL connection between requests (off by default: no end-to-end gain measured, see docs/LOAD_REPORT.md)
    [string]$BackendDir = "",  # backend checkout to run (default: this one); e.g. an older revision for an A/B comparison
    [switch]$NoQueue        # web only (no queue workers): isolates the HTTP side
)
$ErrorActionPreference = "Stop"
$root = Resolve-Path "$PSScriptRoot\..\.."
$backend = if ($BackendDir) { $BackendDir } else { Join-Path $root "backend" }
$py = Join-Path $root "edge\.venv\Scripts\python.exe"
# The shared test database is protected by hv-test.lock; a private load database (e.g. hallvision_load) only needs the
# hv-load.lock that serialises the heavy measurements of several people.
$lock = Join-Path $root $(if ($Database -eq "hallvision_testing") { ".git\hv-test.lock" } else { ".git\hv-load.lock" })
if (-not $Fixture) { $Fixture = Join-Path $PSScriptRoot "fixture.json" }
# One directory per run: the cached config/routes are compiled by OPcache with validate_timestamps=0, and on Windows the
# OPcache shared memory is shared between php processes, so a reused path serves the config of an earlier run (another
# database) instead of the freshly written file.
$logDir = Join-Path $env:TEMP "hv-load-$PID"
New-Item -ItemType Directory -Force $logDir | Out-Null

while ($true) { try { New-Item -ItemType Directory $lock -ErrorAction Stop | Out-Null; break } catch { Start-Sleep 5 } }
$procs = @()
try {
    $env:DB_DATABASE = $Database
    $env:CACHE_STORE = "database"; $env:QUEUE_CONNECTION = "database"; $env:BROADCAST_CONNECTION = "log"; $env:SESSION_DRIVER = "array"
    $env:LOG_LEVEL = "error"; $env:APP_DEBUG = "false"; $env:METRICS_TOKEN = "load-metrics-token"
    Push-Location $backend
    $db = (php artisan tinker --execute "echo config('database.connections.' . config('database.default') . '.database');").Trim()
    if ($db -ne $Database) { throw "refusing to run: artisan resolves database '$db', expected '$Database'" }

    if (-not $SkipSeed) {
        php artisan migrate:fresh --force | Out-Null
        php artisan load:fixture --devices=$Devices --cameras=$Cameras --out=$Fixture
        if ($LASTEXITCODE -ne 0) { throw "load:fixture failed" }
        $venues = (Get-Content $Fixture | ConvertFrom-Json).devices | Select-Object -First $HistoryVenues
        foreach ($v in $venues) { php artisan demo:history --days=30 --venue=$($v.venue_id) | Out-Null }
    }
    php artisan cache:clear | Out-Null
    # jobs left by an earlier run would show up in the latency histogram as hours-old observations
    foreach ($q in "observations", "broadcasts", "notifications", "default") { php artisan queue:clear database --queue=$q --force | Out-Null }

    # Production-like bootstrap: config/route/event caches, written to the temp dir through APP_*_CACHE so that the demo
    # server's bootstrap/cache (same checkout, other database) is never touched.
    # (Laravel treats a path without a leading slash as app-relative, so the drive letter is stripped: "\dir\file" is absolute)
    $cacheDir = $logDir.Substring(2)
    $env:APP_CONFIG_CACHE = "$cacheDir\config.php"; $env:APP_ROUTES_CACHE = "$cacheDir\routes.php"; $env:APP_EVENTS_CACHE = "$cacheDir\events.php"
    # config is cached below, so the option must be set first (it applies to the queue workers too: harmless, they are long-lived)
    if ($Persistent) { $env:DB_PERSISTENT = "true" }
    php artisan config:cache | Out-Null; if ($LASTEXITCODE -ne 0) { throw "config:cache failed" }
    php artisan route:cache | Out-Null; if ($LASTEXITCODE -ne 0) { throw "route:cache failed" }
    php artisan event:cache | Out-Null

    # without OPcache the CLI server recompiles the framework on every request (~1-2 s on Windows)
    $ini = @("-d", "zend_extension=opcache", "-d", "opcache.enable_cli=1", "-d", "opcache.validate_timestamps=0", "-d", "memory_limit=512M")
    $urls = @()
    for ($i = 0; $i -lt $Workers; $i++) {
        $port = $BasePort + $i
        # Laravel's router script takes the public directory from the working directory (like `artisan serve`)
        $procs += Start-Process php -WorkingDirectory (Join-Path $backend "public") -ArgumentList ($ini + @("-S", "127.0.0.1:$port", (Join-Path $backend "vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php"))) -PassThru -WindowStyle Hidden -RedirectStandardError "$logDir\web-$port.err" -RedirectStandardOutput "$logDir\web-$port.out"
        $urls += "http://127.0.0.1:$port"
    }
    for ($i = 0; $i -lt $(if ($NoQueue) { 0 } else { $QueueWorkers }); $i++) {
        $procs += Start-Process php -ArgumentList ($ini + @("artisan", "queue:work", "database", "--queue=observations,broadcasts,notifications,default", "--sleep=$QueueSleep", "--tries=3")) -PassThru -WindowStyle Hidden -RedirectStandardError "$logDir\queue-$i.err" -RedirectStandardOutput "$logDir\queue-$i.out"
    }
    Start-Sleep 3
    Pop-Location

    # One step = one load profile. -Steps "10:60,25:60,50:120" runs "devices:seconds" profiles one after another on the same
    # stand (screens and analytics clients scale with devices/50); the cache and the queues are cleared between steps.
    $plan = if ($Steps) { $Steps -split "," } else { @("$Devices`:$Duration") }
    foreach ($step in $plan) {
        $d, $sec = $step -split ":"
        $d = [int]$d; $sec = [int]$sec
        $nScreens = if ($Steps) { [int][math]::Round($Screens * $d / 50) } else { $Screens }
        $nAnalytics = if ($Steps) { [int][math]::Round($Analytics * $d / 50) } else { $Analytics }
        "=== step: $d devices x $Cameras cameras, $nScreens hall screens, $nAnalytics analytics clients, $sec s ==="
        Push-Location $backend
        php artisan cache:clear | Out-Null
        foreach ($q in "observations", "broadcasts", "notifications", "default") { php artisan queue:clear database --queue=$q --force | Out-Null }
        Pop-Location

        # Whole-machine CPU during the run, from the CPU time of all processes (the counters are localized, so Get-Counter is
        # not portable). Other processes of the machine are included: the stand is not isolated.
        $cpuJob = Start-Job {
            $t0 = Get-Date; $c0 = (Get-Process | ForEach-Object { $_.TotalProcessorTime.TotalSeconds } | Measure-Object -Sum).Sum
            while ($true) { Start-Sleep 5; $c1 = (Get-Process | ForEach-Object { $_.TotalProcessorTime.TotalSeconds } | Measure-Object -Sum).Sum; $t1 = Get-Date
                [math]::Round(100 * ($c1 - $c0) / (($t1 - $t0).TotalSeconds * [Environment]::ProcessorCount)); $t0 = $t1; $c0 = $c1 }
        }
        $cpuOf = { param($list) ($list | ForEach-Object { try { $_.Refresh(); $_.TotalProcessorTime.TotalSeconds } catch { 0 } } | Measure-Object -Sum).Sum }
        $web0 = & $cpuOf ($procs | Select-Object -First $Workers); $queue0 = & $cpuOf ($procs | Select-Object -Skip $Workers)
        & $py "$PSScriptRoot\load_test.py" --api ($urls -join ",") --fixture $Fixture --devices $d --screens $nScreens --analytics $nAnalytics --duration $sec --churn $Churn --metrics-token load-metrics-token --drain 10
        $cpu = @(Receive-Job $cpuJob -Keep -ErrorAction SilentlyContinue); Stop-Job $cpuJob; Remove-Job $cpuJob -Force
        if ($cpu.Count) { "machine CPU during the run ({0} logical cores, all processes): avg {1:N0}% max {2:N0}% ({3} samples)" -f [Environment]::ProcessorCount, ($cpu | Measure-Object -Average).Average, ($cpu | Measure-Object -Maximum).Maximum, $cpu.Count }
        "CPU time of the stand's php processes in this step: web {0:N0} s, queue workers {1:N0} s" -f ((& $cpuOf ($procs | Select-Object -First $Workers)) - $web0), ((& $cpuOf ($procs | Select-Object -Skip $Workers)) - $queue0)
        $php = $procs | Where-Object { -not $_.HasExited } | ForEach-Object { $_.Refresh(); $_.WorkingSet64 }
        "php processes of the stand: {0} ({1} web, {2} queue), working set {3:N0} MB total" -f $php.Count, $Workers, $QueueWorkers, (($php | Measure-Object -Sum).Sum / 1MB)
    }
}
finally {
    $procs | ForEach-Object { if (-not $_.HasExited) { Stop-Process -Id $_.Id -Force -ErrorAction SilentlyContinue } }
    if ((Get-Location).Path -eq $backend) { Pop-Location }
    Remove-Item $lock -Force -Recurse -ErrorAction SilentlyContinue
    Remove-Item $logDir -Force -Recurse -ErrorAction SilentlyContinue
}
