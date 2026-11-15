# Windows/local (no Docker) equivalent of the Makefile.  Usage: .\make.ps1 <target>
param([Parameter(Position = 0)][string]$Target = "help")
$ErrorActionPreference = "Stop"
Set-Location $PSScriptRoot
. "$PSScriptRoot\infra\local\env.ps1"
function Has($p) { Test-Path (Join-Path $PSScriptRoot $p) }
function Run($dir, [scriptblock]$cmd) { Push-Location $dir; try { & $cmd; if ($LASTEXITCODE -ne 0) { throw "command failed in $dir" } } finally { Pop-Location } }
function Svc { & "$PSScriptRoot\infra\local\services.ps1" @args }

function TestBackend { if (Has "backend/artisan") { Run backend { php artisan test } } else { "backend: not created yet" } }
function TestAi { if (Has "ai-service/pyproject.toml") { Run ai-service { .\.venv\Scripts\python.exe -m pytest -q } } else { "ai-service: not created yet" } }
function TestEdge { if (Has "edge/pyproject.toml") { Run edge { .\.venv\Scripts\python.exe -m pytest -q } } else { "edge: not created yet" } }
function TestWeb { if (Has "web/package.json") { Run web { npm run test } } else { "web: not created yet" } }

switch ($Target) {
    "init" {
        php infra/scripts/init.php
        & "$PSScriptRoot\infra\local\setup_db.ps1"
        Svc start redis mailpit s3
        Start-Sleep 3
        $ep = (Select-String .env -Pattern '^AWS_ENDPOINT=(.*)$').Matches[0].Groups[1].Value
        & "$env:HV_TOOLS\venv-moto\Scripts\python.exe" infra/local/create_bucket.py $ep hallvision
    }
    "up" { Svc start }
    "down" { Svc stop }
    "ps" { Svc status }
    "migrate" { Run backend { php artisan migrate --seed --force } }
    "seed-demo" { Run backend { php artisan db:seed --class=DemoSeeder --force } }
    "test-backend" { TestBackend }
    "test-ai" { TestAi }
    "test-edge" { TestEdge }
    "test-web" { TestWeb }
    "test" { TestBackend; TestAi; TestEdge; TestWeb }
    "test-e2e" { if (Has "web/playwright.config.ts") { Run web { npx playwright test } } else { "e2e: not created yet" } }
    "lint" {
        if (Has "backend/artisan") { Run backend { vendor/bin/pint --test }; Run backend { vendor/bin/phpstan analyse --memory-limit=1G } }
        if (Has "web/package.json") { Run web { npm run lint }; Run web { npx vue-tsc --noEmit } }
        if (Has "edge/pyproject.toml") { Run edge { .\.venv\Scripts\python.exe -m ruff check . }; Run edge { .\.venv\Scripts\python.exe -m mypy src } }
        if (Has "ai-service/pyproject.toml") { Run ai-service { .\.venv\Scripts\python.exe -m ruff check . }; Run ai-service { .\.venv\Scripts\python.exe -m mypy app } }
        "lint ok"
    }
    "sim" { Run tools/simulator { python sim_events.py } }
    default { "Targets: init up down ps migrate seed-demo test test-backend test-ai test-edge test-web test-e2e lint sim" }
}
