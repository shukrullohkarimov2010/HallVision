# Dot-source me: . .\infra\local\env.ps1  — puts local dev tools on PATH and keeps caches off the system drive.
# Tools drive: D:\hallvision-tools if the machine has a D: drive, else %LOCALAPPDATA%\hallvision-tools (override with HV_TOOLS).
$env:HV_TOOLS = if ($env:HV_TOOLS) { $env:HV_TOOLS } elseif (Test-Path "D:\") { "D:\hallvision-tools" } else { "$env:LOCALAPPDATA\hallvision-tools" }
$env:HV_PHP_DIR = if ($env:HV_PHP_DIR) { $env:HV_PHP_DIR } else { "C:\OSPanel\modules\PHP-8.3\PHP" }   # any PHP 8.3 (NTS) folder with php.exe and ext\
$env:HV_MYSQL_BASE = if ($env:HV_MYSQL_BASE) { $env:HV_MYSQL_BASE } else { "C:\OSPanel\modules\MySQL-8.0" }  # binaries only; data lives in $HV_TOOLS\mysql
$env:HV_MYSQL_PORT = if ($env:HV_MYSQL_PORT) { $env:HV_MYSQL_PORT } else { "3307" }
$env:PATH = "$env:HV_TOOLS\bin;$env:HV_PHP_DIR;$env:HV_MYSQL_BASE\bin;" + $env:PATH
# Temp files (Playwright browser profiles, PHP uploads, pytest) go to the tools drive as well, not the system drive.
New-Item -ItemType Directory -Force "$env:HV_TOOLS\tmp" | Out-Null
$env:TEMP = "$env:HV_TOOLS\tmp"; $env:TMP = "$env:HV_TOOLS\tmp"
$env:COMPOSER_HOME = "$env:HV_TOOLS\cache\composer"
$env:COMPOSER_CACHE_DIR = "$env:HV_TOOLS\cache\composer\cache"
$env:npm_config_cache = "$env:HV_TOOLS\cache\npm"
$env:UV_CACHE_DIR = "$env:HV_TOOLS\cache\uv"
$env:UV_PYTHON_INSTALL_DIR = "$env:HV_TOOLS\python"
$env:PIP_CACHE_DIR = "$env:HV_TOOLS\cache\pip"
$env:PLAYWRIGHT_BROWSERS_PATH = "$env:HV_TOOLS\playwright"
function composer { & php "$env:HV_TOOLS\bin\composer.phar" @args }
# php.ini with sodium/gmp/gd/zip/intl enabled: created once by infra\local\setup_php.ps1 (.\make.ps1 init runs it).
# Without it PHP falls back to its own php.ini (OSPanel's has no sodium/gmp, composer then refuses to install).
if (Test-Path "$env:HV_TOOLS\php\php.ini") { $env:PHPRC = "$env:HV_TOOLS\php" }
