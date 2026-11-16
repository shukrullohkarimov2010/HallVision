# Creates the hallvision / hallvision_testing databases and the app user in the project's local MySQL (services.ps1 "mysql", data on D:).
# Reads DB_HOST/DB_USERNAME/DB_PASSWORD from .env. Uses MySQL root without password (OSPanel default); override with $env:MYSQL_ROOT_PASSWORD.
. "$PSScriptRoot\env.ps1"
$root = (Resolve-Path "$PSScriptRoot\..\..").Path
function EnvVal($k) { (Select-String -Path "$root\.env" -Pattern "^$k=(.*)$").Matches[0].Groups[1].Value }
$h = EnvVal DB_HOST; $port = EnvVal DB_PORT; $u = EnvVal DB_USERNAME; $p = EnvVal DB_PASSWORD; $db = EnvVal DB_DATABASE
$rootArgs = @("-h", $h, "-P", $port, "-uroot"); if ($env:MYSQL_ROOT_PASSWORD) { $rootArgs += "-p$($env:MYSQL_ROOT_PASSWORD)" }
$sql = "CREATE DATABASE IF NOT EXISTS ``$db`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE DATABASE IF NOT EXISTS ``${db}_testing`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE USER IF NOT EXISTS '$u'@'%' IDENTIFIED BY '$p'; ALTER USER '$u'@'%' IDENTIFIED BY '$p'; GRANT ALL ON ``$db``.* TO '$u'@'%'; GRANT ALL ON ``${db}_testing``.* TO '$u'@'%'; FLUSH PRIVILEGES;"
& mysql @rootArgs -e $sql
if ($LASTEXITCODE -ne 0) { throw "setup_db failed" }
"database $db ready for user $u"
