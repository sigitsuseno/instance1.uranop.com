import test from 'node:test'
import assert from 'node:assert/strict'

import { filenameFromContentDisposition } from '../../resources/js/utils/contentDisposition.js'

test('mempertahankan apostrof dan ekstensi .xlsx pada nama berkas', () => {
  const header = `attachment; filename="Raw Kehadiran 25 APRIL-24 MEI'26.xlsx"`

  assert.equal(
    filenameFromContentDisposition(header),
    "Raw Kehadiran 25 APRIL-24 MEI'26.xlsx"
  )
})

test('memakai filename* terenkode bila ada', () => {
  const header = `attachment; filename="Raw Kehadiran.xlsx"; filename*=UTF-8''Raw%20Kehadiran%20Mei%202026.xlsx`

  assert.equal(filenameFromContentDisposition(header), 'Raw Kehadiran Mei 2026.xlsx')
})

test('memakai nama cadangan bila header kosong', () => {
  assert.equal(filenameFromContentDisposition('', 'Raw Kehadiran.xlsx'), 'Raw Kehadiran.xlsx')
})
