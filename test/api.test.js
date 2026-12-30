import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { createApp } from '../server.js';

async function withApp(run, options = {}) {
  const directory = await mkdtemp(path.join(tmpdir(), 'covoiturage-'));
  const server = await createApp({
    accessCode: 'club-secret',
    sessionSecret: 'test-session-secret',
    dataFile: path.join(directory, 'data.json'),
    secureCookies: false,
    ...options
  });
  await new Promise((resolve, reject) => {
    server.once('error', reject);
    server.listen(0, '127.0.0.1', resolve);
  });
  const base = `http://127.0.0.1:${server.address().port}`;
  try {
    await run(base);
  } finally {
    await new Promise((resolve) => server.close(resolve));
    await rm(directory, { recursive: true, force: true });
  }
}

function createClient(base) {
  let cookie = '';
  async function request(route, options = {}) {
    const headers = new Headers(options.headers);
    if (options.body && !headers.has('Content-Type')) {
      headers.set('Content-Type', 'application/json');
    }
    if (cookie) {
      headers.set('Cookie', cookie);
    }
    const response = await fetch(`${base}${route}`, { ...options, headers });
    const setCookie = response.headers.get('set-cookie');
    if (setCookie) {
      cookie = setCookie.split(';')[0];
    }
    const text = await response.text();
    const contentType = response.headers.get('content-type') || '';
    const data = text && contentType.includes('json') ? JSON.parse(text) : text;
    return { status: response.status, data, headers: response.headers };
  }
  return {
    request,
    login(firstName, lastInitial, accessCode = 'club-secret') {
      return request('/api/auth', {
        method: 'POST',
        body: JSON.stringify({ accessCode, firstName, lastInitial })
      });
    }
  };
}

function futureDate(days = 7) {
  const date = new Date();
  date.setUTCDate(date.getUTCDate() + days);
  return date.toISOString().slice(0, 10);
}

test('l’application privée et ses fichiers PWA sont servis', async () => {
  await withApp(async (base) => {
    const client = createClient(base);
    let response = await client.request('/api/trips');
    assert.equal(response.status, 401);
    response = await client.login('Alice', 'D', 'wrong-code');
    assert.equal(response.status, 401);
    response = await client.login('Alice', 'DD');
    assert.equal(response.status, 400);
    response = await client.login('Alice', 'D');
    assert.equal(response.status, 200);
    assert.equal(response.data.member.firstName, 'Alice');
    response = await client.request('/api/session');
    assert.equal(response.data.member.lastInitial, 'D');
    response = await client.request('/');
    assert.equal(response.status, 200);
    assert.match(response.data, /Covoiturage du club/);
    assert.match(response.data, /Je vais directement sur place/);
    assert.match(response.data, /Je fais du covoiturage/);
    assert.match(response.data, /id="trip-form-card"/);
    assert.match(response.data, /id="stats-card"/);
    assert.match(response.data, /id="stats-direct"/);
    assert.match(response.data, /id="stats-carpool"/);
    response = await client.request('/manifest.webmanifest');
    assert.equal(response.status, 200);
    for (const icon of response.data.icons) {
      const iconResponse = await fetch(`${base}${icon.src}`);
      assert.equal(iconResponse.status, 200);
    }
  });
});

test('les conducteurs et voyageurs gèrent les places selon les règles du club', async () => {
  await withApp(async (base) => {
    const alice = createClient(base);
    const bob = createClient(base);
    const carol = createClient(base);
    const dave = createClient(base);
    await alice.login('Alice', 'D');
    await bob.login('Bob', 'L');
    await carol.login('Carol', 'M');
    await dave.login('Dave', 'R');
    const date = futureDate();
    let response = await alice.request('/api/trips', {
      method: 'POST',
      body: JSON.stringify({ date, period: 'morning', seats: 5 })
    });
    assert.equal(response.status, 400);
    response = await alice.request('/api/trips', {
      method: 'POST',
      body: JSON.stringify({ date, period: 'morning', seats: 2 })
    });
    assert.equal(response.status, 201);
    const tripId = response.data.trip.id;
    response = await alice.request(`/api/trips/${tripId}/join`, { method: 'POST' });
    assert.equal(response.status, 409);
    assert.equal(response.data.error, 'OWN_TRIP');
    response = await bob.request(`/api/trips/${tripId}/join`, { method: 'POST' });
    assert.equal(response.status, 200);
    response = await carol.request(`/api/trips/${tripId}/join`, { method: 'POST' });
    assert.equal(response.status, 200);
    response = await dave.request(`/api/trips/${tripId}/join`, { method: 'POST' });
    assert.equal(response.status, 409);
    assert.equal(response.data.error, 'TRIP_FULL');
    response = await alice.request('/api/trips');
    const fullTrip = response.data.trips.find((trip) => trip.id === tripId);
    assert.equal(fullTrip.availableSeats, 0);
    assert.equal(fullTrip.viewerStatus, 'driver');
    assert.deepEqual(fullTrip.passengers.map((passenger) => passenger.firstName), ['Bob', 'Carol']);
    response = await bob.request('/api/trips');
    assert.equal(response.data.trips.find((trip) => trip.id === tripId).viewerStatus, 'passenger');
    response = await dave.request('/api/trips', {
      method: 'POST',
      body: JSON.stringify({ date, period: 'full_day', seats: 3 })
    });
    assert.equal(response.status, 201);
    const daveTripId = response.data.trip.id;
    response = await bob.request(`/api/trips/${daveTripId}/join`, { method: 'POST' });
    assert.equal(response.status, 409);
    assert.equal(response.data.error, 'ALREADY_BOOKED');
    response = await alice.request(`/api/trips?date=${date}&period=morning`);
    assert.deepEqual(response.data.trips.map((trip) => trip.id), [tripId]);
    response = await alice.request(`/api/trips?date=${date}&period=full_day`);
    assert.deepEqual(response.data.trips.map((trip) => trip.id), [daveTripId]);
    response = await bob.request(`/api/trips/${tripId}/leave`, { method: 'POST' });
    assert.equal(response.status, 200);
    response = await alice.request('/api/trips');
    assert.equal(response.data.trips.find((trip) => trip.id === tripId).availableSeats, 1);
    response = await bob.request('/api/member', {
      method: 'PATCH',
      body: JSON.stringify({ travelMode: 'direct' })
    });
    assert.equal(response.status, 200);
    assert.equal(response.data.member.travelMode, 'direct');
    response = await bob.request('/api/trips');
    assert.deepEqual(response.data.stats, {
      participants: 4,
      direct: 1,
      carpool: 3,
      drivers: 2,
      passengers: 1
    });
    response = await bob.request('/api/trips', {
      method: 'POST',
      body: JSON.stringify({ date, period: 'morning', seats: 2 })
    });
    assert.equal(response.status, 409);
    assert.equal(response.data.error, 'DIRECT_MODE');
    response = await bob.request(`/api/trips/${daveTripId}/join`, { method: 'POST' });
    assert.equal(response.status, 409);
    assert.equal(response.data.error, 'DIRECT_MODE');
    response = await bob.request('/api/member', {
      method: 'PATCH',
      body: JSON.stringify({ travelMode: 'carpool' })
    });
    assert.equal(response.status, 200);
    response = await dave.request(`/api/trips/${tripId}`, { method: 'DELETE' });
    assert.equal(response.status, 403);
    response = await alice.request(`/api/trips/${tripId}`, { method: 'DELETE' });
    assert.equal(response.status, 204);
    response = await alice.request('/api/trips');
    assert.equal(response.data.trips.some((trip) => trip.id === tripId), false);
  });
});

test('les statistiques agrégées sont protégées par un jeton', async () => {
  await withApp(async (base) => {
    const client = createClient(base);
    let response = await client.request('/api/stats');
    assert.equal(response.status, 401);
    response = await client.request('/api/stats', {
      headers: { Authorization: 'Bearer wrong-token' }
    });
    assert.equal(response.status, 401);
    await client.login('Alice', 'D');
    await client.request('/api/member', {
      method: 'PATCH',
      body: JSON.stringify({ travelMode: 'direct' })
    });
    response = await client.request('/api/stats', {
      headers: { Authorization: 'Bearer stats-secret' }
    });
    assert.equal(response.status, 200);
    assert.deepEqual(response.data.stats, {
      participants: 1,
      direct: 1,
      carpool: 0,
      drivers: 0,
      passengers: 0
    });
  }, { statsToken: 'stats-secret' });
});
