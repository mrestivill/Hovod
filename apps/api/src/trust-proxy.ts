import { isIP } from 'node:net';

/**
 * Value for Fastify's `trustProxy`, from the TRUST_PROXY environment variable.
 *
 * Behind a reverse proxy every request arrives from the proxy's address, so
 * every per-IP rate limit (anonymous API, analytics, login) would be shared by
 * all visitors. Trusting the proxy makes `request.ip` the visitor's address,
 * read from `X-Forwarded-For`.
 *
 *   unset / "false" → trust nothing (the API is reached directly)
 *   "1", "2", …     → trust that many proxy hops, counted from the API:
 *                     1 = Traefik / nginx / Caddy, 2 = Cloudflare → Traefik
 *   "10.0.0.0/8,…"  → trust these proxy addresses / CIDR ranges only
 *
 * "true" (trust every hop) is refused: any client could then claim any IP by
 * sending its own X-Forwarded-For header.
 */
export type TrustProxy = false | number | string;

const MAX_HOPS = 10;

export function parseTrustProxy(raw: string | undefined): TrustProxy {
  const value = raw?.trim() ?? '';
  if (value === '' || value === 'false' || value === '0') return false;
  if (value === 'true') {
    throw new Error('TRUST_PROXY=true would let clients spoof their IP — set the number of proxy hops (e.g. 1) or the proxy addresses instead');
  }
  if (/^\d+$/.test(value)) {
    const hops = Number(value);
    if (hops > MAX_HOPS) throw new Error(`TRUST_PROXY must be at most ${MAX_HOPS} hops`);
    return hops;
  }
  const entries = value.split(',').map((s) => s.trim()).filter(Boolean);
  for (const entry of entries) {
    const [address, prefix, extra] = entry.split('/');
    const family = isIP(address ?? '');
    const bits = family === 6 ? 128 : 32;
    const validPrefix = prefix === undefined || (/^\d+$/.test(prefix) && Number(prefix) <= bits);
    if (!family || !validPrefix || extra !== undefined) {
      throw new Error(`TRUST_PROXY: "${entry}" is not a hop count, an IP address or a CIDR range`);
    }
  }
  return entries.join(',');
}
