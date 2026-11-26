#!/usr/bin/env tsx
/**
 * TRUST_PROXY: parsing, and which address `request.ip` resolves to — the key of
 * every per-IP rate limit — for each deployment shape:
 *
 *   direct           client → API
 *   Traefik          client → Traefik → API                        (TRUST_PROXY=1)
 *   Cloudflare       client → Cloudflare → Traefik → API           (TRUST_PROXY=2)
 *
 * Each case also sends a forged X-Forwarded-For to prove a client cannot pick
 * its own rate-limit bucket.
 *
 *   npx tsx apps/api/scripts/test-trust-proxy.mts
 */
import assert from 'node:assert/strict';
import Fastify from 'fastify';
import { parseTrustProxy, type TrustProxy } from '../src/trust-proxy.js';

let passed = 0;
const ok = (label: string) => { passed += 1; console.log(`  ok   ${label}`); };

/* ─── Parsing ────────────────────────────────────────────── */

assert.equal(parseTrustProxy(undefined), false);
assert.equal(parseTrustProxy(''), false);
assert.equal(parseTrustProxy('false'), false);
assert.equal(parseTrustProxy('0'), false);
assert.equal(parseTrustProxy('1'), 1);
assert.equal(parseTrustProxy(' 2 '), 2);
assert.equal(parseTrustProxy('10.0.0.0/8, 172.16.0.0/12,::1'), '10.0.0.0/8,172.16.0.0/12,::1');
assert.equal(parseTrustProxy('2001:db8::/32'), '2001:db8::/32');
ok('unset/false/0 → off; hop counts; IP and CIDR lists (v4 + v6)');

for (const bad of ['true', '11', 'traefik', '10.0.0.0/33', '10.0.0.0/8/1', '::1/129', '1.2.3']) {
  assert.throws(() => parseTrustProxy(bad), undefined, bad);
}
ok('"true", too many hops, host names and malformed ranges are refused');

/* ─── request.ip per deployment shape ────────────────────── */

async function ipSeen(trustProxy: TrustProxy, remoteAddress: string, xff?: string): Promise<string> {
  const app = Fastify({ trustProxy });
  app.get('/ip', async (request) => ({ ip: request.ip }));
  const res = await app.inject({
    method: 'GET', url: '/ip', remoteAddress,
    headers: xff ? { 'x-forwarded-for': xff } : {},
  });
  await app.close();
  return (res.json() as { ip: string }).ip;
}

const CLIENT = '203.0.113.7';
const FORGED = '198.51.100.99';
const TRAEFIK = '172.18.0.5';      // Traefik's address on the Docker network
const CLOUDFLARE = '162.158.1.1';  // a Cloudflare edge

// Direct: X-Forwarded-For is ignored entirely.
assert.equal(await ipSeen(false, CLIENT), CLIENT);
assert.equal(await ipSeen(false, CLIENT, FORGED), CLIENT);
ok('direct (TRUST_PROXY unset): the socket address, forged header ignored');

// Behind Traefik without TRUST_PROXY: every visitor collapses onto Traefik — the bug this fixes.
assert.equal(await ipSeen(false, TRAEFIK, CLIENT), TRAEFIK);
ok('behind Traefik without TRUST_PROXY: everyone shares Traefik\'s address (the problem)');

// Traefik appends the address it received the connection from.
assert.equal(await ipSeen(1, TRAEFIK, CLIENT), CLIENT);
assert.equal(await ipSeen(1, TRAEFIK, `${FORGED}, ${CLIENT}`), CLIENT);
ok('Traefik (TRUST_PROXY=1): the visitor\'s address; a forged prefix is ignored');

// Cloudflare appends the visitor; Traefik (trusting Cloudflare's ranges) keeps it and appends Cloudflare.
assert.equal(await ipSeen(2, TRAEFIK, `${CLIENT}, ${CLOUDFLARE}`), CLIENT);
assert.equal(await ipSeen(2, TRAEFIK, `${FORGED}, ${CLIENT}, ${CLOUDFLARE}`), CLIENT);
ok('Cloudflare → Traefik (TRUST_PROXY=2): the visitor\'s address; a forged prefix is ignored');

// Someone bypassing Cloudflare and hitting Traefik directly: Traefik does not trust them,
// overwrites X-Forwarded-For with their real address — they still cannot pick a bucket.
assert.equal(await ipSeen(2, TRAEFIK, FORGED.replace('99', '50')), FORGED.replace('99', '50'));
ok('origin hit directly behind TRUST_PROXY=2: still the caller\'s real address (Traefik rewrote the header)');

// Address list: only the listed proxy is trusted.
assert.equal(await ipSeen('172.16.0.0/12', TRAEFIK, CLIENT), CLIENT);
assert.equal(await ipSeen('172.16.0.0/12', CLIENT, FORGED), CLIENT);
ok('CIDR list: headers honoured only when the connection comes from a listed proxy');

console.log(`\n${passed} trust-proxy checks passed`);
