// HallVision load profile of docs/08 section 8 (T50).
//   php artisan load:fixture --devices=50 --cameras=6        (backend, writes tools/load/fixture.json)
//   k6 run -e API=https://stage.example.com tools/load/k6-load.js
// Devices: every device posts 20 observations every 2 s and a heartbeat every 30 s.
// Clients: 100 hall screens polling hall-state (WebSocket load is measured with the Reverb benchmark, see LOAD_REPORT),
// 20 analytics users.
import http from 'k6/http'
import { check, sleep } from 'k6'
import { Trend, Rate } from 'k6/metrics'

const API = __ENV.API || 'http://127.0.0.1:8080'
const DURATION = __ENV.DURATION || '10m'
// Probability that a table's state (people/tableware) changes between two of its observations. Real tables stay seated
// for tens of minutes; 0.01 (default) is a busy lunch. CHURN=0.5 makes every table flap: the worst case for the FSM.
const CHURN = Number(__ENV.CHURN || 0.01)
const fixture = JSON.parse(open('./fixture.json'))
const devices = fixture.devices

const observationsLatency = new Trend('hv_observations_ms', true)
const hallStateLatency = new Trend('hv_hall_state_ms', true)
const analyticsLatency = new Trend('hv_analytics_ms', true)
const errors = new Rate('hv_errors')

export const options = {
  scenarios: {
    devices: { executor: 'constant-vus', vus: devices.length, duration: DURATION, exec: 'device' },
    hall_screens: { executor: 'constant-vus', vus: 100, duration: DURATION, exec: 'hallScreen', startTime: '10s' },
    analytics: { executor: 'constant-vus', vus: 20, duration: DURATION, exec: 'analytics', startTime: '10s' },
  },
  thresholds: {
    hv_observations_ms: ['p(95)<=200'],
    hv_hall_state_ms: ['p(95)<=300'],
    hv_analytics_ms: ['p(95)<=800'],
    hv_errors: ['rate<0.001'],
  },
}

function uuid4() {
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0
    return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16)
  })
}

export function setup() {
  // one client token per organization (owners of the load fixture)
  return devices.map((d) => {
    if (d.client_token) return { token: d.client_token, org: d.organization_id, venue: d.venue_id }
    const res = http.post(`${API}/api/v1/auth/login`, JSON.stringify({ login: d.login, password: d.password }), {
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    })
    return { token: res.json('data.token'), org: d.organization_id, venue: d.venue_id }
  })
}

export function device() {
  const d = devices[(__VU - 1) % devices.length]
  const headers = { Authorization: `Bearer ${d.token}`, 'Content-Type': 'application/json', Accept: 'application/json' }
  const tables = d.cameras.flatMap((c) => c.table_ids.map((t) => ({ camera: c.id, table: t })))
  const started = Date.now()
  let lastHeartbeat = 0
  const state = {}

  while (Date.now() - started < 1000 * 60 * 60) {
    const now = Date.now()
    const items = []
    for (let i = 0; i < 20; i++) {
      const t = tables[i % tables.length]
      let st = state[t.table]
      if (!st || Math.random() < CHURN) {
        const people = Math.random() < 0.5 ? 0 : 1 + Math.floor(Math.random() * 4)
        st = state[t.table] = { people, tableware: people > 0 && Math.random() < 0.5, staff: Math.random() < 0.05 ? 1 : 0 }
      }
      const people = st.people
      items.push({
        uuid: uuid4(), camera_id: t.camera, table_id: t.table,
        occurred_at: new Date(now - 2000 + i * 100).toISOString(),
        people_count: people, staff_count: st.staff, tableware: st.tableware,
        confidence: 0.9, occluded: false,
      })
    }
    const res = http.post(`${API}/api/edge/v1/observations`, JSON.stringify({ items }), { headers })
    observationsLatency.add(res.timings.duration)
    errors.add(!check(res, { 'observations 200': (r) => r.status === 200 }))

    if (now - lastHeartbeat >= 30000) {
      const hb = http.post(`${API}/api/edge/v1/heartbeat`, JSON.stringify({
        agent_version: 'load', uptime_sec: Math.floor((now - started) / 1000), cpu_pct: 40, mem_pct: 50, outbox_size: 0,
        cameras: d.cameras.map((c) => ({ id: c.id, status: 'online', fps: 3 })),
      }), { headers })
      errors.add(!check(hb, { 'heartbeat 200': (r) => r.status === 200 }))
      lastHeartbeat = now
    }
    sleep(Math.max(0, 2 - (Date.now() - now) / 1000))
  }
}

function clientHeaders(c) {
  return { Authorization: `Bearer ${c.token}`, 'X-Organization-Id': String(c.org), Accept: 'application/json' }
}

export function hallScreen(clients) {
  const c = clients[(__VU - 1) % clients.length]
  const res = http.get(`${API}/api/v1/venues/${c.venue}/hall-state`, { headers: clientHeaders(c) })
  hallStateLatency.add(res.timings.duration)
  errors.add(!check(res, { 'hall-state 200': (r) => r.status === 200 }))
  sleep(5)
}

export function analytics(clients) {
  const c = clients[(__VU - 1) % clients.length]
  const to = new Date().toISOString().slice(0, 10)
  const from = new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10)
  const paths = ['occupancy', 'turnover', 'waiting', 'flow', 'hourly-profile']
  const path = paths[Math.floor(Math.random() * paths.length)]
  const res = http.get(`${API}/api/v1/analytics/${path}?venue_id=${c.venue}&from=${from}&to=${to}`, { headers: clientHeaders(c) })
  analyticsLatency.add(res.timings.duration)
  errors.add(!check(res, { 'analytics 200': (r) => r.status === 200 }))
  sleep(3)
}
