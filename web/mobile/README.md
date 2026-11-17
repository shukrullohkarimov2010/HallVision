# HallVision mobile apps (Capacitor)

The waiter app (`/waiter`, docs/05 §3.9) ships as a PWA and as native iOS / Android shells built with
[Capacitor](https://capacitorjs.com). The shells bundle the same Vue build (`web/dist`) and add native push
(FCM on Android, APNs through FCM on iOS) and deep links.

| Item            | Value                                                                |
| --------------- | -------------------------------------------------------------------- |
| App id          | `kz.hallvision.app`                                                  |
| App name        | HallVision                                                           |
| Web dir         | `dist`                                                               |
| Config          | `web/capacitor.config.ts`                                            |
| Push plugin     | `@capacitor/push-notifications` (registered in `src/mobile/push.ts`) |
| Android channel | `alerts` (importance 5, sound `alert.wav`, vibration)                |

The JavaScript side is already in the app and does nothing in a normal browser:

- `src/mobile/push.ts` asks permission, creates the `alerts` channel, sends the token to
  `POST /devices/push-token` with `platform=ios|android`, and routes taps and notification buttons
  (`accept` → ack `accepted`, `on_my_way` → ack `on_my_way`, every tap opens `data.deep_link`).
- `src/mobile/deepLinks.ts` handles `appUrlOpen` (custom scheme `hallvision://waiter/tables/12` and universal /
  app links `https://<your-host>/waiter/tables/12`); only paths of the app itself are opened.
- `src/mobile/index.ts` starts both once the user is signed in; `src/pwa/register.ts` skips the service worker
  inside the shell.

## 1. Prerequisites

- Node 22 LTS, the repo's `web/node_modules` (`npm ci`).
- Android: Android Studio (current stable), JDK 17+, a device or emulator with Google Play services.
- iOS: macOS with Xcode (current stable), CocoaPods, an Apple Developer account (push needs a paid account).
- A Firebase project (FCM) for both platforms.

The native platform packages are not in `package.json` yet (they are only needed on the machine that builds the
shells). Add them once, they are MIT licensed:

```bash
cd web
npm install @capacitor/android @capacitor/ios @capacitor/app
npx cap add android
npx cap add ios
```

`@capacitor/app` provides the `appUrlOpen` event used by the deep links.

## 2. Point the app at your server

Inside the shell there is no same-origin backend, so build the web bundle with the absolute API host:

```bash
cd web
echo "VITE_API_URL=https://app.example.kz" >> .env.production
echo "VITE_REVERB_APP_KEY=..." >> .env.production        # realtime, same values as the web app
echo "VITE_REVERB_HOST=app.example.kz" >> .env.production
echo "VITE_REVERB_SCHEME=https" >> .env.production
npm run build
npx cap sync
```

`npx cap sync` copies `dist/` into the native projects and updates the native plugins.

**Backend CORS:** the WebView origin is `https://localhost` (Android) and `capacitor://localhost` (iOS). Add both
to the allowed origins of the API and of `/broadcasting/auth`.

## 3. Push keys

Secrets never go in the repository.

### Android (FCM)

1. Firebase console → add an Android app with package `kz.hallvision.app`.
2. Download `google-services.json` into `web/android/app/` (git-ignored by the platform template; keep it out of
   commits).
3. Backend: set the Firebase service account JSON path in the backend `.env` (`FIREBASE_CREDENTIALS`, see the
   backend README). The same project sends to Android and iOS.
4. Alert sound: put `alert.wav` in `web/android/app/src/main/res/raw/` (the channel `alerts` refers to it).

### iOS (APNs through FCM)

1. Apple Developer → Identifiers → App ID `kz.hallvision.app` with _Push Notifications_ and _Associated Domains_.
2. Create an APNs Auth Key (`.p8`) and upload it in Firebase console → Project settings → Cloud Messaging.
3. Firebase console → add an iOS app, download `GoogleService-Info.plist` into `web/ios/App/App/`.
4. In Xcode enable the capabilities _Push Notifications_ and _Background Modes → Remote notifications_.
5. Alert sound: add `alert.caf` to the App target (the backend sends `sound: alert.caf`).

The Capacitor push plugin needs the Firebase pieces wired in the native projects; follow
<https://capacitorjs.com/docs/apis/push-notifications> for the one-time edits of `MainActivity` / `AppDelegate`.

## 4. Deep links

Push payloads carry `data.deep_link` (for example `/waiter/tables/12`); a tap on the notification opens it.

- **Custom scheme** `hallvision://`: Android — add an `<intent-filter>` with `android:scheme="hallvision"` to
  `AndroidManifest.xml`; iOS — add URL type `hallvision` in `Info.plist`.
- **App / universal links** (optional, for links in messages): Android — `https` intent filter with
  `android:autoVerify="true"` and `/.well-known/assetlinks.json` on the host; iOS — Associated Domains
  `applinks:app.example.kz` and `/.well-known/apple-app-site-association`.

## 5. Icons and splash

Source artwork is `web/public/icons/icon-512.png` (the brand mark on `#0B1220`). Generate the native sets with
`@capacitor/assets`:

```bash
npm install --save-dev @capacitor/assets
mkdir -p assets && cp public/icons/icon-512.png assets/icon-only.png
npx capacitor-assets generate --iconBackgroundColor '#0B1220' --splashBackgroundColor '#0B1220'
```

## 6. Run and build

```bash
npm run build && npx cap sync
npx cap open android      # Android Studio → Run, or Build → Generate Signed Bundle (AAB)
npx cap open ios          # Xcode → Run, or Product → Archive → Distribute
```

`npx cap sync` works on a clean checkout without any native platform: it then only validates the config and the web
assets (`copy web` / `update web`), so CI can run `npm run build && npx cap sync`. With the Android platform added it also
copies `dist/` into `android/app/src/main/assets/public` and detects `@capacitor/push-notifications` (verified with
Capacitor 8.6). Native build and signing need Android Studio / Xcode and are not part of CI.

Release signing: create a keystore for Android (`keytool -genkeypair ...`, keep it and its passwords outside the
repo) and use automatic signing with your team in Xcode. Publish through Google Play Console (internal testing
first) and App Store Connect / TestFlight.

## 7. Manual device checklist

Run on one real Android phone and one iPhone before every release.

- [ ] Install, open, sign in as a waiter; the permission dialog for notifications appears once.
- [ ] `POST /devices/push-token` is received by the backend with `platform=android|ios` (check the `push_tokens` table).
- [ ] Start a shift. From the demo simulator trigger a waiting alert: the push arrives with sound and vibration
      (Android channel `alerts` is listed in system settings with importance _Urgent_).
- [ ] App in foreground: the alert appears in _Notifications_, the phone vibrates, a chime plays if sound is on.
- [ ] App in background / killed: tapping the push opens `/waiter/tables/{id}` on the right table.
- [ ] Notification buttons _accept_ / _on my way_ (Android): the alert is acknowledged, repeats stop, the app
      opens on the table.
- [ ] Airplane mode: _Подошёл_ shows "Waiting to send"; turning the network back on sends it within seconds.
- [ ] `hallvision://waiter/shift` opened from a note or browser opens the shift tab.
- [ ] Sign out: the device stops receiving alerts of the previous account (token detached).
- [ ] Language switch (ru / tg / en) is applied to every screen; no raw translation keys.
- [ ] Rotate / background / resume: timers continue correctly (they use server time).

## Debug APK on Windows (no Android Studio)

Two scripts in this folder build an installable `HallVision-debug.apk` with only command-line tools, everything on
the tools drive (`D:\hallvision-tools`, override with `HV_TOOLS`):

1. Once: `powershell -ExecutionPolicy Bypass -File web\mobile\setup-android.ps1`. It downloads JDK 21 and the Android
   command-line tools, then shows Google's SDK licence prompt: read it and answer it yourself. It installs platform 36
   and build-tools 36.
2. Every build: `powershell -ExecutionPolicy Bypass -File web\mobile\build-apk.ps1 -ApiUrl http://<pc-ip>:8080`.
   It builds the web bundle with that API address, runs `cap add android` the first time, `cap sync`, and
   `gradlew assembleDebug`. The result is `D:\hallvision-tools\apk\HallVision-debug.apk`.

For a phone on the same Wi-Fi the backend must listen on all interfaces and Windows Firewall must allow the port:
`php artisan serve --host=0.0.0.0 --port=8080`, and `CORS_ALLOWED_ORIGINS` must include `https://localhost`
(the origin of the Android shell) next to the web origin. An `http://` API address works in the debug build only
(cleartext overlay in `android/app/src/debug`); a release build must use https. Realtime is optional: without
`-ReverbKey` the app polls (docs/05 §4). Copy the APK to the phone and open it (allow installs from the file manager once).

### "No connection to the server" on the phone

The app reaches the API at the address given to `build-apk.ps1` (`http://<pc-ip>:8090`, the `phone` service of
`infra\local\services.ps1`). Check it first by opening `http://<pc-ip>:8090/api/v1/health` in the phone's browser:
it must show `{"data":{"status":"ok","db":true}}`. If it does not:

1. The phone and the PC must be on the same Wi-Fi, and the router must not isolate clients ("AP isolation").
2. Windows Firewall blocks incoming connections on a network whose category is **Public**, and a _Block_ rule for
   `php.exe` on Public (created when the firewall prompt is cancelled) beats any _Allow_ rule. Set the Wi-Fi
   network to **Private** (Settings, Network, Wi-Fi, the network's properties, Network profile type), then allow the
   port once in an administrator PowerShell:
   `netsh advfirewall firewall add rule name="HallVision phone API" dir=in action=allow protocol=TCP localport=8090 profile=private`
3. The PC's address must not have changed (`ipconfig`); if it did, rebuild with the new `-ApiUrl`.
4. The `phone` service must be running: `infra\local\services.ps1 start phone`.
