import { createHmac, timingSafeEqual } from 'node:crypto';

const encoder = new TextEncoder();
const sessionDuration = 7 * 24 * 60 * 60 * 1000;

export function isValidFirstName(value) {
  return typeof value === 'string' && /^[\p{L}][\p{L}\p{M}' -]{0,29}$/u.test(value.trim());
}

export function isValidLastInitial(value) {
  return typeof value === 'string' && /^\p{L}$/u.test(value.trim());
}

export function matchesSecret(provided, expected) {
  if (typeof provided !== 'string' || typeof expected !== 'string' || provided.length === 0) {
    return false;
  }
  const providedBytes = encoder.encode(provided);
  const expectedBytes = encoder.encode(expected);
  return providedBytes.length === expectedBytes.length && timingSafeEqual(providedBytes, expectedBytes);
}

function sign(payload, secret) {
  return createHmac('sha256', secret).update(payload).digest('base64url');
}

export function createSession(memberId, secret) {
  const payload = Buffer.from(JSON.stringify({
    sub: memberId,
    exp: Date.now() + sessionDuration
  })).toString('base64url');
  return `${payload}.${sign(payload, secret)}`;
}

export function readSession(token, secret) {
  if (typeof token !== 'string') {
    return null;
  }
  const [payload, signature] = token.split('.');
  if (!payload || !signature) {
    return null;
  }
  const expected = Buffer.from(sign(payload, secret));
  const received = Buffer.from(signature);
  if (received.length !== expected.length || !timingSafeEqual(received, expected)) {
    return null;
  }
  try {
    const data = JSON.parse(Buffer.from(payload, 'base64url').toString('utf8'));
    if (typeof data.sub !== 'string' || typeof data.exp !== 'number' || data.exp <= Date.now()) {
      return null;
    }
    return data.sub;
  } catch {
    return null;
  }
}

export function parseCookies(header = '') {
  const cookies = {};
  for (const part of header.split(';')) {
    const separator = part.indexOf('=');
    if (separator === -1) {
      continue;
    }
    const key = part.slice(0, separator).trim();
    const value = part.slice(separator + 1).trim();
    if (key) {
      try {
        cookies[key] = decodeURIComponent(value);
      } catch {
        cookies[key] = value;
      }
    }
  }
  return cookies;
}
