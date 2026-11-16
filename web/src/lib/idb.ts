/**
 * Minimal promise wrapper over IndexedDB (one object store of JSON values keyed by `key`).
 * Shared by the offline action queue (app) and the service worker (reads the auth token), which cannot use localStorage.
 */
export interface KeyValueStore<T> {
  get(key: string): Promise<T | undefined>
  put(key: string, value: T): Promise<void>
  delete(key: string): Promise<void>
  all(): Promise<T[]>
}

function req<R>(r: IDBRequest<R>): Promise<R> {
  return new Promise((resolve, reject) => {
    r.onsuccess = () => resolve(r.result)
    r.onerror = () => reject(r.error)
  })
}

export function idbStore<T>(dbName: string, storeName: string): KeyValueStore<T> {
  let opened: Promise<IDBDatabase> | null = null
  function open(): Promise<IDBDatabase> {
    if (!opened) {
      opened = new Promise((resolve, reject) => {
        const r = indexedDB.open(dbName, 1)
        r.onupgradeneeded = () => r.result.createObjectStore(storeName)
        r.onsuccess = () => resolve(r.result)
        r.onerror = () => reject(r.error)
      })
    }
    return opened
  }
  async function store(mode: IDBTransactionMode): Promise<IDBObjectStore> {
    const db = await open()
    return db.transaction(storeName, mode).objectStore(storeName)
  }
  return {
    async get(key) {
      return (await req((await store('readonly')).get(key))) as T | undefined
    },
    async put(key, value) {
      await req((await store('readwrite')).put(value, key))
    },
    async delete(key) {
      await req((await store('readwrite')).delete(key))
    },
    async all() {
      return (await req((await store('readonly')).getAll())) as T[]
    },
  }
}

export function memoryStore<T>(): KeyValueStore<T> {
  const map = new Map<string, T>()
  return {
    get: async (k) => map.get(k),
    put: async (k, v) => void map.set(k, v),
    delete: async (k) => void map.delete(k),
    all: async () => [...map.values()],
  }
}
