import { describe, expect, it } from 'vitest'
import { ref } from 'vue'
import { useHistory } from '@/composables/useHistory'

describe('useHistory (undo/redo)', () => {
  it('undoes and redoes committed states', () => {
    const doc = ref({ items: [1] })
    const h = useHistory(doc)
    expect(h.canUndo.value).toBe(false)
    doc.value.items.push(2)
    h.commit()
    doc.value.items.push(3)
    h.commit()
    expect(h.undo()).toBe(true)
    expect(doc.value.items).toEqual([1, 2])
    expect(h.undo()).toBe(true)
    expect(doc.value.items).toEqual([1])
    expect(h.undo()).toBe(false)
    expect(h.redo()).toBe(true)
    expect(doc.value.items).toEqual([1, 2])
  })

  it('drops the redo branch on a new commit and ignores no-op commits', () => {
    const doc = ref({ n: 0 })
    const h = useHistory(doc)
    doc.value.n = 1
    h.commit()
    h.commit() // unchanged
    h.undo()
    doc.value.n = 5
    h.commit()
    expect(h.canRedo.value).toBe(false)
    h.undo()
    expect(doc.value.n).toBe(0)
  })

  it('reset forgets the past', () => {
    const doc = ref({ n: 0 })
    const h = useHistory(doc)
    doc.value.n = 1
    h.commit()
    h.reset()
    expect(h.canUndo.value).toBe(false)
  })
})
