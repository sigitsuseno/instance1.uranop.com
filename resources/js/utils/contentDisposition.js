/**
 * Ambil nama berkas dari header Content-Disposition.
 *
 * Header dari Laravel bisa berbentuk:
 *   attachment; filename="Raw Kehadiran 25 APRIL-24 MEI'26.xlsx"
 *   attachment; filename="fallback.xlsx"; filename*=UTF-8''Raw%20Kehadiran.xlsx
 *
 * Apostrof harus dipertahankan — versi regex lama berhenti di `'` sehingga
 * `.xlsx` ikut terbuang.
 */
export function filenameFromContentDisposition(header, fallback = 'download.xlsx') {
  if (!header) return fallback

  const encoded = header.match(/filename\*\s*=\s*UTF-8''([^;]+)/i)
  if (encoded) {
    try {
      return decodeURIComponent(encoded[1].trim().replace(/^"|"$/g, ''))
    } catch (e) {
      // Lanjut ke filename biasa bila encoding rusak.
    }
  }

  const quoted = header.match(/filename\s*=\s*"([^"]+)"/i)
  if (quoted) return quoted[1].trim()

  const plain = header.match(/filename\s*=\s*([^;]+)/i)
  return plain ? plain[1].trim() : fallback
}
