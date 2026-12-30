import http from 'node:http';
import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import {
  createSession,
  isValidFirstName,
  isValidLastInitial,
  matchesSecret,
  parseCookies,
  readSession
} from './src/auth.js';
import { Store } from './src/store.js';

const rootDir = path.dirname(fileURLToPath(import.meta.url));
const publicDir = path.join(rootDir, 'public');
const sessionCookie = 'covoiturage_session';
const periods = ['morning', 'full_day'];
const contentTypes = {
  '.css': 'text/css; charset=utf-8',
  '.html': 'text/html; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.png': 'image/png',
  '.svg': 'image/svg+xml',
  '.webmanifest': 'application/manifest+json'
};

function httpError(status, code, message) {
  return Object.assign(new Error(message), { status, code });
}

function publicMember(member) {
  if (!member) {
    return null;
  }
  return {
    id: member.id,
    firstName: member.firstName,
    lastInitial: member.lastInitial,
    travelMode: member.travelMode === 'direct' ? 'direct' : 'carpool'
  };
}

function isDateString(value) {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) {
    return false;
  }
  const date = new Date(`${value}T00:00:00Z`);
  return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === value;
}

function isFutureDate(value) {
  return isDateString(value) && value >= new Date().toISOString().slice(0, 10);
}

function validateTripInput(body) {
  if (!isFutureDate(body.date)) {
    throw httpError(400, 'INVALID_DATE', 'Choisissez une date valide, aujourd’hui ou plus tard.');
  }
  if (!periods.includes(body.period)) {
    throw httpError(400, 'INVALID_PERIOD', 'Choisissez le matin ou la journée.');
  }
  const seats = Number(body.seats);
  if (!Number.isInteger(seats) || seats < 2 || seats > 4) {
    throw httpError(400, 'INVALID_SEATS', 'Le nombre de places doit être compris entre 2 et 4.');
  }
  return { date: body.date, period: body.period, seats };
}

function setSecurityHeaders(res) {
  res.setHeader('X-Content-Type-Options', 'nosniff');
  res.setHeader('Referrer-Policy', 'no-referrer');
  res.setHeader(
    'Content-Security-Policy',
    "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; manifest-src 'self'; worker-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'"
  );
}

function sendJson(res, status, payload, headers = {}) {
  const body = JSON.stringify(payload);
  res.statusCode = status;
  res.setHeader('Content-Type', 'application/json; charset=utf-8');
  res.setHeader('Content-Length', Buffer.byteLength(body));
  res.setHeader('Cache-Control', 'no-store');
  for (const [name, value] of Object.entries(headers)) {
    res.setHeader(name, value);
  }
  res.end(body);
}

async function readJson(req) {
  if (!/^application\/json\b/i.test(req.headers['content-type'] || '')) {
    throw httpError(415, 'INVALID_CONTENT_TYPE', 'Le format JSON est requis.');
  }
  let body = '';
  for await (const chunk of req) {
    body += chunk;
    if (body.length > 16384) {
      throw httpError(413, 'BODY_TOO_LARGE', 'La requête est trop volumineuse.');
    }
  }
  try {
    return JSON.parse(body);
  } catch {
    throw httpError(400, 'INVALID_JSON', 'Le corps de la requête est invalide.');
  }
}

function sessionCookieValue(token, secureCookies, maxAge = 604800) {
  return `${sessionCookie}=${encodeURIComponent(token)}; HttpOnly; SameSite=Lax; Path=/; Max-Age=${maxAge}${secureCookies ? '; Secure' : ''}`;
}

async function currentMember(req, context) {
  const cookies = parseCookies(req.headers.cookie);
  const memberId = readSession(cookies[sessionCookie], context.sessionSecret);
  return memberId ? context.store.getMember(memberId) : null;
}

async function requireMember(req, context) {
  const member = await currentMember(req, context);
  if (!member) {
    throw httpError(401, 'AUTH_REQUIRED', 'Connectez-vous pour continuer.');
  }
  return member;
}

function ensureCarpoolMode(member) {
  if (member.travelMode === 'direct') {
    throw httpError(409, 'DIRECT_MODE', 'Vous avez choisi de vous rendre directement sur place.');
  }
}

function serializeTrips(trips, allTrips, members, viewer) {
  return trips.map((trip) => {
    const passengers = trip.passengers
      .map((passenger) => publicMember(members.get(passenger.memberId)))
      .filter(Boolean);
    const availableSeats = Math.max(0, trip.seats - trip.passengers.length);
    let viewerStatus = availableSeats === 0 ? 'full' : 'join';
    if (trip.driverId === viewer.id) {
      viewerStatus = 'driver';
    } else if (trip.passengers.some((passenger) => passenger.memberId === viewer.id)) {
      viewerStatus = 'passenger';
    } else if (availableSeats > 0) {
      const conflict = allTrips.some((other) =>
        other.id !== trip.id &&
        other.date === trip.date &&
        (other.driverId === viewer.id || other.passengers.some((passenger) => passenger.memberId === viewer.id))
      );
      if (conflict) {
        viewerStatus = 'booked';
      }
    }
    if (trip.date < new Date().toISOString().slice(0, 10)) {
      viewerStatus = 'past';
    }
    return {
      id: trip.id,
      date: trip.date,
      period: trip.period,
      seats: trip.seats,
      driver: publicMember(members.get(trip.driverId)),
      passengers,
      availableSeats,
      viewerStatus
    };
  });
}

function serializeStats(members, trips) {
  const driverIds = new Set(trips.map((trip) => trip.driverId));
  const passengerIds = new Set(
    trips.flatMap((trip) => trip.passengers.map((passenger) => passenger.memberId))
  );
  return {
    participants: members.length,
    direct: members.filter((member) => member.travelMode === 'direct').length,
    carpool: members.filter((member) => member.travelMode !== 'direct').length,
    drivers: driverIds.size,
    passengers: passengerIds.size
  };
}

async function handleApi(req, res, url, context) {
  const { pathname } = url;
  if (pathname === '/api/health' && req.method === 'GET') {
    sendJson(res, 200, { ok: true });
    return;
  }
  if (pathname === '/api/session' && req.method === 'GET') {
    const member = await currentMember(req, context);
    sendJson(res, 200, { member: publicMember(member) });
    return;
  }
  if (pathname === '/api/member' && req.method === 'PATCH') {
    const member = await requireMember(req, context);
    const body = await readJson(req);
    const updated = await context.store.updateMemberTravelMode(member.id, body.travelMode);
    sendJson(res, 200, { member: publicMember(updated) });
    return;
  }
  if (pathname === '/api/auth' && req.method === 'POST') {
    const body = await readJson(req);
    if (!matchesSecret(body.accessCode, context.accessCode)) {
      throw httpError(401, 'INVALID_ACCESS_CODE', 'Code d’accès incorrect.');
    }
    if (!isValidFirstName(body.firstName) || !isValidLastInitial(body.lastInitial)) {
      throw httpError(400, 'INVALID_PROFILE', 'Indiquez un prénom valide et l’initiale de votre nom.');
    }
    let member = await context.store.findMember(body.firstName, body.lastInitial);
    if (!member) {
      member = await context.store.registerMember({
        firstName: body.firstName,
        lastInitial: body.lastInitial
      });
    }
    const token = createSession(member.id, context.sessionSecret);
    sendJson(
      res,
      200,
      { member: publicMember(member) },
      { 'Set-Cookie': sessionCookieValue(token, context.secureCookies) }
    );
    return;
  }
  if (pathname === '/api/auth/logout' && req.method === 'POST') {
    sendJson(
      res,
      200,
      { ok: true },
      { 'Set-Cookie': sessionCookieValue('', context.secureCookies, 0) }
    );
    return;
  }
  if (pathname === '/api/stats' && req.method === 'GET') {
    if (!context.statsToken) {
      throw httpError(503, 'STATS_NOT_CONFIGURED', 'Les statistiques ne sont pas configurées.');
    }
    const authorization = req.headers.authorization || '';
    const token = authorization.startsWith('Bearer ') ? authorization.slice(7) : '';
    if (!matchesSecret(token, context.statsToken)) {
      throw httpError(401, 'STATS_UNAUTHORIZED', 'Jeton de statistiques invalide.');
    }
    const [allTrips, allMembers] = await Promise.all([
      context.store.listTrips(),
      context.store.listMembers()
    ]);
    sendJson(res, 200, { stats: serializeStats(allMembers, allTrips) });
    return;
  }
  if (pathname === '/api/trips' && req.method === 'GET') {
    const viewer = await requireMember(req, context);
    const date = url.searchParams.get('date');
    const period = url.searchParams.get('period');
    if (date && !isDateString(date)) {
      throw httpError(400, 'INVALID_DATE', 'La date du filtre est invalide.');
    }
    if (period && !periods.includes(period)) {
      throw httpError(400, 'INVALID_PERIOD', 'La période du filtre est invalide.');
    }
    const allTrips = await context.store.listTrips();
    const allMembers = await context.store.listMembers();
    const trips = allTrips
      .filter((trip) => !date || trip.date === date)
      .filter((trip) => !period || trip.period === period)
      .sort((a, b) => a.date.localeCompare(b.date) || a.createdAt.localeCompare(b.createdAt));
    const memberIds = new Set([viewer.id]);
    for (const trip of allTrips) {
      memberIds.add(trip.driverId);
      for (const passenger of trip.passengers) {
        memberIds.add(passenger.memberId);
      }
    }
    const members = new Map(
      await Promise.all(
        [...memberIds].map(async (memberId) => [memberId, await context.store.getMember(memberId)])
      )
    );
    sendJson(res, 200, {
      trips: serializeTrips(trips, allTrips, members, viewer),
      stats: serializeStats(allMembers, allTrips)
    });
    return;
  }
  if (pathname === '/api/trips' && req.method === 'POST') {
    const member = await requireMember(req, context);
    ensureCarpoolMode(member);
    const body = await readJson(req);
    const input = validateTripInput(body);
    const trip = await context.store.createTrip({ ...input, driverId: member.id });
    sendJson(res, 201, { trip: { id: trip.id } });
    return;
  }
  const tripAction = pathname.match(/^\/api\/trips\/([^/]+)\/(join|leave)$/);
  if (tripAction && req.method === 'POST') {
    const member = await requireMember(req, context);
    const tripId = decodeURIComponent(tripAction[1]);
    if (tripAction[2] === 'join') {
      ensureCarpoolMode(member);
      await context.store.joinTrip(tripId, member.id);
    } else {
      await context.store.leaveTrip(tripId, member.id);
    }
    sendJson(res, 200, { ok: true });
    return;
  }
  const tripMatch = pathname.match(/^\/api\/trips\/([^/]+)$/);
  if (tripMatch && req.method === 'DELETE') {
    const member = await requireMember(req, context);
    await context.store.deleteTrip(decodeURIComponent(tripMatch[1]), member.id);
    res.statusCode = 204;
    res.end();
    return;
  }
  throw httpError(404, 'NOT_FOUND', 'Route introuvable.');
}

async function serveStatic(req, res, pathname) {
  if (req.method !== 'GET' && req.method !== 'HEAD') {
    throw httpError(405, 'METHOD_NOT_ALLOWED', 'Méthode non autorisée.');
  }
  let decoded;
  try {
    decoded = decodeURIComponent(pathname);
  } catch {
    throw httpError(400, 'INVALID_PATH', 'Chemin invalide.');
  }
  const relative = decoded === '/' ? 'index.html' : decoded.replace(/^\/+/, '');
  let filePath = path.resolve(publicDir, relative);
  if (filePath !== publicDir && !filePath.startsWith(`${publicDir}${path.sep}`)) {
    throw httpError(403, 'FORBIDDEN', 'Accès refusé.');
  }
  let content;
  try {
    content = await readFile(filePath);
  } catch (cause) {
    if (cause.code !== 'ENOENT' && cause.code !== 'EISDIR') {
      throw cause;
    }
    if (path.extname(relative)) {
      throw httpError(404, 'NOT_FOUND', 'Fichier introuvable.');
    }
    filePath = path.join(publicDir, 'index.html');
    content = await readFile(filePath);
  }
  res.statusCode = 200;
  res.setHeader('Content-Type', contentTypes[path.extname(filePath)] || 'application/octet-stream');
  res.setHeader('Content-Length', content.length);
  res.setHeader('Cache-Control', path.extname(filePath) === '.html' || path.basename(filePath) === 'sw.js' ? 'no-cache' : 'public, max-age=3600');
  res.end(req.method === 'HEAD' ? undefined : content);
}

async function handleRequest(req, res, context) {
  setSecurityHeaders(res);
  const url = new URL(req.url, 'http://localhost');
  if (url.pathname.startsWith('/api/')) {
    await handleApi(req, res, url, context);
    return;
  }
  await serveStatic(req, res, url.pathname);
}

function sendError(res, cause) {
  if (res.headersSent) {
    res.destroy();
    return;
  }
  const status = cause.status || 500;
  if (status === 500) {
    console.error(cause);
  }
  sendJson(res, status, {
    error: cause.code || 'INTERNAL_ERROR',
    message: status === 500 ? 'Erreur serveur.' : cause.message
  });
}

export async function createApp(options = {}) {
  const accessCode = options.accessCode ?? process.env.CLUB_ACCESS_CODE;
  const sessionSecret = options.sessionSecret ?? process.env.SESSION_SECRET;
  if (!accessCode || !sessionSecret) {
    throw new Error('CLUB_ACCESS_CODE et SESSION_SECRET sont requis.');
  }
  const dataFile = path.resolve(
    rootDir,
    options.dataFile ?? process.env.DATA_FILE ?? 'data/covoiturage.json'
  );
  const context = {
    accessCode,
    sessionSecret,
    statsToken: options.statsToken ?? process.env.STATS_TOKEN ?? '',
    secureCookies: options.secureCookies ?? process.env.NODE_ENV === 'production',
    store: await Store.open(dataFile)
  };
  return http.createServer((req, res) => {
    handleRequest(req, res, context).catch((cause) => sendError(res, cause));
  });
}

async function startServer() {
  const port = Number(process.env.PORT || 3000);
  const host = process.env.HOST || '127.0.0.1';
  const server = await createApp();
  server.listen(port, host, () => {
    console.log(`Covoiturage du club disponible sur http://${host}:${port}`);
  });
}

if (process.argv[1] && import.meta.url === pathToFileURL(path.resolve(process.argv[1])).href) {
  startServer().catch((cause) => {
    console.error(cause.message);
    process.exitCode = 1;
  });
}
