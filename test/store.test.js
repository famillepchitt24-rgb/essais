import assert from 'node:assert/strict';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { Store } from '../src/store.js';

test('les adhérents et les trajets sont persistés sur le disque', async () => {
  const directory = await mkdtemp(path.join(tmpdir(), 'covoiturage-store-'));
  const file = path.join(directory, 'data.json');
  try {
    const store = await Store.open(file);
    const member = await store.registerMember({ firstName: 'Alice', lastInitial: 'd' });
    assert.equal(member.lastInitial, 'D');
    assert.equal(member.travelMode, 'carpool');
    const updated = await store.updateMemberTravelMode(member.id, 'direct');
    assert.equal(updated.travelMode, 'direct');
    const found = await store.findMember('alice', 'D');
    assert.equal(found.id, member.id);
    const date = new Date(Date.now() + 7 * 24 * 60 * 60 * 1000).toISOString().slice(0, 10);
    const trip = await store.createTrip({ driverId: member.id, date, period: 'morning', seats: 2 });
    const reopened = await Store.open(file);
    const reopenedMember = await reopened.getMember(member.id);
    assert.equal(reopenedMember.travelMode, 'direct');
    const trips = await reopened.listTrips();
    assert.equal(trips.length, 1);
    assert.equal(trips[0].id, trip.id);
    assert.equal(trips[0].driverId, member.id);
  } finally {
    await rm(directory, { recursive: true, force: true });
  }
});
