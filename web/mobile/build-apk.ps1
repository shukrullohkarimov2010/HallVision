# Builds a debug APK of the waiter app (Capacitor shell, docs/05 section 3.9).
#   powershell -ExecutionPolicy Bypass -File web\mobile\build-apk.ps1 -ApiUrl http://192.168.1.20:8080
#
# -ApiUrl is the address of the backend as the PHONE sees it (not 127.0.0.1). An http:// address is allowed in the
# debug build only (cleartext overlay in android/app/src/debug); a release build must use https.
# Prerequisite: web\mobile\setup-android.ps1 has been run once. Output: $env:HV_TOOLS\apk\HallVision-debug.apk
param(
    [string]$ApiUrl,
    [string]$ReverbHost,
    [string]$ReverbKey,
    [int]$ReverbPort = 8081
)
$ErrorActionPreference = "Stop"
$tools = if ($env:HV_TOOLS) { $env:HV_TOOLS } else { "D:\hallvision-tools" }
$root = Join-Path $tools "android"
$web = (Resolve-Path "$PSScriptRoot\..").Path
if (-not (Test-Path "$root\jdk\bin\java.exe") -or -not (Test-Path "$root\sdk\platforms")) {
    throw "Android tools are missing: run web\mobile\setup-android.ps1 first."
}

if (-not $ApiUrl) {
    $ip = (Get-NetIPAddress -AddressFamily IPv4 | Where-Object { $_.IPAddress -notmatch '^(127|169\.254)\.' -and $_.PrefixOrigin -ne 'WellKnown' } | Select-Object -First 1).IPAddress
    $ApiUrl = "http://${ip}:8080"
    Write-Host "No -ApiUrl given, using $ApiUrl (the backend must listen on 0.0.0.0 and be reachable from the phone)"
}

$env:JAVA_HOME = "$root\jdk"
$env:ANDROID_HOME = "$root\sdk"
$env:ANDROID_SDK_ROOT = "$root\sdk"
$env:ANDROID_USER_HOME = "$root\android-home"
$env:GRADLE_USER_HOME = "$root\gradle-home"
$env:TEMP = "$tools\tmp"; $env:TMP = "$tools\tmp"
New-Item -ItemType Directory -Force $env:TEMP, "$tools\apk" | Out-Null
$env:Path = "$root\jdk\bin;$env:Path"

$env:VITE_API_URL = $ApiUrl.TrimEnd('/')
if ($ReverbKey) {
    $env:VITE_REVERB_APP_KEY = $ReverbKey
    $env:VITE_REVERB_HOST = $(if ($ReverbHost) { $ReverbHost } else { ([uri]$ApiUrl).Host })
    $env:VITE_REVERB_PORT = "$ReverbPort"
    $env:VITE_REVERB_SCHEME = ([uri]$ApiUrl).Scheme
}
$env:HV_DEV_CLEARTEXT = $(if ($ApiUrl -like "http://*") { "1" } else { "0" })

Push-Location $web
try {
    if (-not (Test-Path "android")) { npx cap add android; if ($LASTEXITCODE) { throw "cap add android failed" } }
    npm run build; if ($LASTEXITCODE) { throw "web build failed" }
    npx cap sync android; if ($LASTEXITCODE) { throw "cap sync failed" }
    $env:PW_CHANNEL = "chrome"
    node mobile\make-icons.mjs; if ($LASTEXITCODE) { throw "icon generation failed" }   # brand launcher icons into android/res

    if ($env:HV_DEV_CLEARTEXT -eq "1") {
        $overlay = "android\app\src\debug"
        New-Item -ItemType Directory -Force $overlay | Out-Null
        @'
<?xml version="1.0" encoding="utf-8"?>
<manifest xmlns:android="http://schemas.android.com/apk/res/android">
    <application android:usesCleartextTraffic="true" />
</manifest>
'@ | Set-Content -Encoding utf8 "$overlay\AndroidManifest.xml"
    }

    Push-Location android
    try { .\gradlew.bat assembleDebug --no-daemon; if ($LASTEXITCODE) { throw "gradle build failed" } } finally { Pop-Location }
    $apk = Get-ChildItem "android\app\build\outputs\apk\debug\*.apk" | Select-Object -First 1
    Copy-Item $apk.FullName "$tools\apk\HallVision-debug.apk" -Force
    Write-Host "APK: $tools\apk\HallVision-debug.apk"
} finally { Pop-Location }
