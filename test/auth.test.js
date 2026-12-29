import assert from 'node:assert/strict';
import test from 'node:test';
import {
  createSession,
  isValidFirstName,
  isValidLastInitial,
  matchesSecret,
  readSession
} from '../src/auth.js';

test('les sessions signées sont vérifiées et les profils normalisés', () => {
  const token = createSession('member-id', 'secret');
  assert.equal(readSession(token, 'secret'), 'member-id');
  assert.equal(readSession(`${token}x`, 'secret'), null);
  assert.equal(readSession(token, 'another-secret'), null);
  assert.equal(matchesSecret('club-code', 'club-code'), true);
  assert.equal(matchesSecret('club-code', 'other-code'), false);
  assert.equal(isValidFirstName('Jean-Pierre'), true);
  assert.equal(isValidFirstName(''), false);
  assert.equal(isValidLastInitial('É'), true);
  assert.equal(isValidLastInitial('Durand'), false);
});
