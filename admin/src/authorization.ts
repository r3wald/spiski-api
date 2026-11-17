/**
 * Token aus dem `Authorization`-Header, mit dem die Seite selbst abgerufen wurde.
 *
 * JavaScript kann die Header des Seitenaufrufs nicht lesen. Caddy rendert deshalb
 * `index.html` als Template und schreibt den Header (HTML-escaped) in das Meta-Tag
 * `spiski-admin-authorization` (docker/frankenphp/Caddyfile*). Ohne Header ist es
 * leer; im Vite-Dev-Server steht dort der unverarbeitete Template-Ausdruck.
 */

export const AUTHORIZATION_META = 'spiski-admin-authorization'

/** Das Token aus `Bearer <token>`, sonst null. Dasselbe Format prueft der Server. */
export function parseBearer(value: string | null | undefined): string | null {
  const match = /^Bearer\s+(\S+)$/i.exec((value ?? '').trim())
  return match?.[1] ?? null
}

/**
 * Liest das Token aus dem Meta-Tag und entfernt das Tag aus dem DOM, damit es
 * nicht laenger als noetig im Dokument steht.
 */
export function takePageToken(): string | null {
  if (typeof document === 'undefined') return null
  const meta = document.querySelector<HTMLMetaElement>(`meta[name="${AUTHORIZATION_META}"]`)
  if (!meta) return null
  const token = parseBearer(meta.content)
  meta.remove()
  return token
}
