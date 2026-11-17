# One-time setup of the Android build tools (JDK 21 + Android SDK) on the tools drive. Run it yourself:
#   powershell -ExecutionPolicy Bypass -File web\mobile\setup-android.ps1
#
# Everything is installed under $env:HV_TOOLS\android (default D:\hallvision-tools\android), nothing on C:.
# The Android SDK licences are Google's: this script shows the licence prompt and you answer it yourself.
$ErrorActionPreference = "Stop"
$tools = if ($env:HV_TOOLS) { $env:HV_TOOLS } else { "D:\hallvision-tools" }
$root = Join-Path $tools "android"
$dl = Join-Path $root "dl"
New-Item -ItemType Directory -Force $root, $dl, "$root\sdk", "$root\gradle-home", "$root\android-home" | Out-Null

if (-not (Test-Path "$root\jdk\bin\java.exe")) {
    Write-Host "== JDK 21 (Eclipse Temurin, GPLv2 + Classpath Exception)"
    Invoke-WebRequest "https://api.adoptium.net/v3/binary/latest/21/ga/windows/x64/jdk/hotspot/normal/eclipse" -OutFile "$dl\jdk.zip"
    Expand-Archive "$dl\jdk.zip" "$root\jdk-tmp" -Force
    Move-Item (Get-ChildItem "$root\jdk-tmp" -Directory | Select-Object -First 1).FullName "$root\jdk"
    Remove-Item "$root\jdk-tmp" -Recurse -Force
}

if (-not (Test-Path "$root\sdk\cmdline-tools\latest\bin\sdkmanager.bat")) {
    Write-Host "== Android command-line tools"
    Invoke-WebRequest "https://dl.google.com/android/repository/commandlinetools-win-11076708_latest.zip" -OutFile "$dl\cmdline.zip"
    Expand-Archive "$dl\cmdline.zip" "$root\sdk\cmdline-tools" -Force
    Move-Item "$root\sdk\cmdline-tools\cmdline-tools" "$root\sdk\cmdline-tools\latest"
}

$env:JAVA_HOME = "$root\jdk"
$env:ANDROID_HOME = "$root\sdk"
$env:ANDROID_SDK_ROOT = "$root\sdk"
$env:ANDROID_USER_HOME = "$root\android-home"
$env:Path = "$root\jdk\bin;$root\sdk\cmdline-tools\latest\bin;$env:Path"

Write-Host "== Android SDK licences: read them and answer the prompts (y) yourself"
& sdkmanager.bat --licenses
Write-Host "== SDK packages (platform 36, build-tools 36)"
& sdkmanager.bat "platform-tools" "platforms;android-36" "build-tools;36.0.0"
Write-Host "Done. Build the APK with: powershell -ExecutionPolicy Bypass -File web\mobile\build-apk.ps1"
