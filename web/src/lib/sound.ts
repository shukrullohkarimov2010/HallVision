/**
 * Alert sound. Browsers only allow audio after a user gesture, so the hall screen shows an
 * "Enable sound" button that calls `enableSound()` (05 §3.3); `playAlert()` is a no-op until then.
 */
let ctx: AudioContext | null = null

export function soundSupported(): boolean {
  return (
    typeof window !== 'undefined' && ('AudioContext' in window || 'webkitAudioContext' in window)
  )
}

export async function enableSound(): Promise<boolean> {
  if (!soundSupported()) return false
  try {
    const Ctor =
      window.AudioContext ??
      (window as unknown as { webkitAudioContext: typeof AudioContext }).webkitAudioContext
    ctx = ctx ?? new Ctor()
    if (ctx.state === 'suspended') await ctx.resume()
    playTone(660, 0, 0.12, 0.04) // a quiet confirmation blip
    return true
  } catch {
    return false
  }
}

function playTone(freq: number, at: number, dur: number, gain = 0.25): void {
  if (!ctx) return
  const osc = ctx.createOscillator()
  const g = ctx.createGain()
  osc.type = 'sine'
  osc.frequency.value = freq
  const t0 = ctx.currentTime + at
  g.gain.setValueAtTime(0.0001, t0)
  g.gain.exponentialRampToValueAtTime(gain, t0 + 0.02)
  g.gain.exponentialRampToValueAtTime(0.0001, t0 + dur)
  osc.connect(g).connect(ctx.destination)
  osc.start(t0)
  osc.stop(t0 + dur + 0.02)
}

/** Two-note chime, loud enough for a noisy hall. */
export function playAlert(): void {
  if (!ctx || ctx.state !== 'running') return
  playTone(880, 0, 0.22)
  playTone(660, 0.26, 0.3)
}

export function soundReady(): boolean {
  return ctx !== null && ctx.state === 'running'
}
