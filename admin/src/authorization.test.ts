import { describe, expect, it } from 'vitest'
import { parseBearer, takePageToken } from './authorization'

describe('parseBearer', () => {
  it('liest das Token aus einem Bearer-Header', () => {
    expect(parseBearer('Bearer abc123')).toBe('abc123')
    expect(parseBearer('bearer   abc123 ')).toBe('abc123')
  })

  it('verwirft leere, fremde und unlesbare Werte', () => {
    expect(parseBearer('')).toBeNull()
    expect(parseBearer(null)).toBeNull()
    expect(parseBearer(undefined)).toBeNull()
    expect(parseBearer('Basic dXNlcjpwYXNz')).toBeNull()
    expect(parseBearer('Bearer')).toBeNull()
    expect(parseBearer('Bearer a b')).toBeNull()
    // Vite-Dev-Server: der Template-Ausdruck bleibt unverarbeitet stehen.
    expect(parseBearer('{{.Req.Header.Get "Authorization" | html}}')).toBeNull()
  })
})

describe('takePageToken', () => {
  it('liefert ohne DOM null', () => {
    expect(takePageToken()).toBeNull()
  })
})
