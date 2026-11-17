import type { CapacitorConfig } from '@capacitor/cli'

/**
 * Native shells (iOS / Android) of the waiter app, 05 §3.9. The web build in `dist/` is bundled into the app;
 * the API host is set at build time through `VITE_API_URL` (see web/mobile/README.md).
 */
const config: CapacitorConfig = {
  appId: 'kz.hallvision.app',
  appName: 'HallVision',
  webDir: 'dist',
  // Android serves the bundle over https://localhost so cookies and service-worker-free fetches behave like a site
  // a debug build may talk to an http:// dev backend on the LAN (set by mobile/build-apk.ps1); release stays https only
  android: { allowMixedContent: process.env.HV_DEV_CLEARTEXT === '1', backgroundColor: '#EDF1EE' },
  ios: { contentInset: 'always' },
  plugins: {
    PushNotifications: {
      // show alerts with sound and badge even while the app is in the foreground
      presentationOptions: ['badge', 'sound', 'alert'],
    },
  },
}

export default config
