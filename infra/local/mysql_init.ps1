# Prepares the project's own MySQL instance on the tools drive ($env:HV_TOOLS, D: by default):
# writes my.ini and initializes an empty data directory on first run. Binaries are reused from OSPanel;
# OSPanel's shared datadir on the system drive is not touched. Called by services.ps1 before "start mysql".
. "$PSScriptRoot\env.ps1"
$base = "$env:HV_TOOLS\mysql"; $data = "$base\data"; $ini = "$base\my.ini"
New-Item -ItemType Directory -Force $base, "$base\tmp", "$env:HV_TOOLS\logs" | Out-Null
function Fwd($p) { $p -replace '\\', '/' }
$mysqlBase = Fwd $env:HV_MYSQL_BASE
@"
[mysqld]
basedir                = "$mysqlBase"
datadir                = "$(Fwd $data)"
tmpdir                 = "$(Fwd "$base\tmp")"
lc_messages_dir        = "$mysqlBase/share"
plugin_dir             = "$mysqlBase/lib/plugin"
pid_file               = "$(Fwd "$base\mysqld.pid")"
log_error              = "$(Fwd "$env:HV_TOOLS\logs\mysql.err.log")"
bind_address           = 127.0.0.1
port                   = $($env:HV_MYSQL_PORT)
mysqlx                 = 0
skip-log-bin
default_time_zone      = +00:00
character_set_server   = utf8mb4
collation_server       = utf8mb4_unicode_ci
default_storage_engine = InnoDB
innodb_file_per_table  = 1
innodb_buffer_pool_size = 256M
performance_schema     = 0
max_connections        = 200
explicit_defaults_for_timestamp = 1

[client]
host = 127.0.0.1
port = $($env:HV_MYSQL_PORT)
"@ | Set-Content -Encoding ascii $ini

if (-not (Test-Path "$data\mysql")) {
    "initializing MySQL datadir $data"
    & "$env:HV_MYSQL_BASE\bin\mysqld.exe" --defaults-file="$ini" --initialize-insecure
    if ($LASTEXITCODE -ne 0) { throw "mysqld --initialize failed, see $env:HV_TOOLS\logs\mysql.err.log" }
}
