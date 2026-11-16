# Dot-source me: . .\infra\local\env.ps1  — puts local dev tools on PATH and keeps caches off the system drive.
$env:HV_TOOLS = if ($env:HV_TOOLS) { $env:HV_TOOLS } else { "D:\hallvision-tools" }
$env:HV_MYSQL_BASE = if ($env:HV_MYSQL_BASE) { $env:HV_MYSQL_BASE } else { "C:\OSPanel\modules\MySQL-8.0" }  # binaries only; data lives in $HV_TOOLS\mysql
$env:HV_MYSQL_PORT = if ($env:HV_MYSQL_PORT) { $env:HV_MYSQL_PORT } else { "3307" }
$env:PATH = "$env:HV_TOOLS\bin;C:\OSPanel\modules\PHP-8.3\PHP;$env:HV_MYSQL_BASE\bin;" + $env:PATH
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
$env:PHPRC = "$env:HV_TOOLS\php"   # php.ini copy with sodium/gmp enabled (see infra/local/php.ini.md)
