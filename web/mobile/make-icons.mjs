// Renders the HallVision mark (src/components/BrandMark.vue) into every icon the product needs:
// PWA icons and favicon (public/), and the Android launcher icons (android/app/src/main/res) when the
// native project exists. Chrome does the rasterising (PW_CHANNEL=chrome, the same Chrome the e2e tests use).
//   node mobile/make-icons.mjs
import { chromium } from '@playwright/test'
import { existsSync, mkdirSync, writeFileSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const TEAL = '#0B6B5D'

/** The mark on a 32x32 grid: a table seen from above with four chairs, one of them lit. */
const glyph = (ink = '#FFFFFF') => `
  <rect x="10" y="10" width="12" height="12" rx="3.5" fill="none" stroke="${ink}" stroke-width="2"/>
  <rect x="13" y="4" width="6" height="3.2" rx="1.6" fill="#F59E0B"/>
  <rect x="13" y="24.8" width="6" height="3.2" rx="1.6" fill="${ink}" fill-opacity="0.6"/>
  <rect x="4" y="13" width="3.2" height="6" rx="1.6" fill="${ink}" fill-opacity="0.6"/>
  <rect x="24.8" y="13" width="3.2" height="6" rx="1.6" fill="${ink}" fill-opacity="0.6"/>`

/** `shape`: rounded tile, circle, full-bleed square or no background; `scale`: glyph size inside the canvas. */
function svg(size, shape, scale = 1) {
  const bg =
    shape === 'tile'
      ? `<rect width="32" height="32" rx="9" fill="${TEAL}"/>`
      : shape === 'circle'
        ? `<circle cx="16" cy="16" r="16" fill="${TEAL}"/>`
        : shape === 'bleed'
          ? `<rect width="32" height="32" fill="${TEAL}"/>`
          : ''
  const t = (1 - scale) * 16
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}" viewBox="0 0 32 32">${bg}<g transform="translate(${t} ${t}) scale(${scale})">${glyph()}</g></svg>`
}

const jobs = []
const out = (path, size, shape, scale = 1) => jobs.push({ path, size, shape, scale })

out(join(root, 'public/icons/icon-192.png'), 192, 'tile')
out(join(root, 'public/icons/icon-512.png'), 512, 'tile')
out(join(root, 'public/icons/icon-maskable-512.png'), 512, 'bleed', 0.62)
out(join(root, 'public/icons/badge-72.png'), 72, 'circle', 0.8)

const res = join(root, 'android/app/src/main/res')
if (existsSync(res)) {
  // legacy launcher size per density, and the 108dp adaptive foreground per density
  const dens = { mdpi: 48, hdpi: 72, xhdpi: 96, xxhdpi: 144, xxxhdpi: 192 }
  for (const [d, px] of Object.entries(dens)) {
    out(join(res, `mipmap-${d}/ic_launcher.png`), px, 'tile')
    out(join(res, `mipmap-${d}/ic_launcher_round.png`), px, 'circle', 0.8)
    out(join(res, `mipmap-${d}/ic_launcher_foreground.png`), (px * 108) / 48, 'none', 0.5)
  }
  writeFileSync(
    join(res, 'values/ic_launcher_background.xml'),
    `<?xml version="1.0" encoding="utf-8"?>\n<resources>\n    <color name="ic_launcher_background">${TEAL}</color>\n</resources>\n`,
  )
}

writeFileSync(
  join(root, 'public/favicon.svg'),
  svg(32, 'tile').replace(' width="32" height="32"', ''),
)

const browser = await chromium.launch({ channel: process.env.PW_CHANNEL || 'chrome' })
try {
  const page = await browser.newPage()
  for (const j of jobs) {
    const px = Math.round(j.size)
    await page.setViewportSize({ width: px, height: px })
    await page.setContent(
      `<body style="margin:0;background:transparent">${svg(px, j.shape, j.scale)}</body>`,
    )
    mkdirSync(dirname(j.path), { recursive: true })
    await page.screenshot({
      path: j.path,
      omitBackground: true,
      clip: { x: 0, y: 0, width: px, height: px },
    })
  }
} finally {
  await browser.close()
}
console.log(`icons written: ${jobs.length} PNGs + favicon.svg`)
