const state = {
  member: null,
  trips: [],
  travelMode: 'carpool'
};

const elements = {
  loginView: document.getElementById('login-view'),
  appView: document.getElementById('app-view'),
  travelModeInputs: [...document.querySelectorAll('input[name="travelMode"]')],
  tripFormCard: document.getElementById('trip-form-card'),
  tripsCard: document.getElementById('trips-card'),
  travelModeMessage: document.getElementById('travel-mode-message'),
  memberBar: document.getElementById('member-bar'),
  memberName: document.getElementById('member-name'),
  loginForm: document.getElementById('login-form'),
  logoutButton: document.getElementById('logout-button'),
  tripForm: document.getElementById('trip-form'),
  tripDate: document.getElementById('trip-date'),
  filterDate: document.getElementById('filter-date'),
  filterPeriod: document.getElementById('filter-period'),
  clearFilters: document.getElementById('clear-filters'),
  tripsList: document.getElementById('trips-list'),
  statsParticipants: document.getElementById('stats-participants'),
  statsDirect: document.getElementById('stats-direct'),
  statsCarpool: document.getElementById('stats-carpool'),
  statsRoles: document.getElementById('stats-roles'),
  status: document.getElementById('status')
};

const svgNamespace = 'http://www.w3.org/2000/svg';

function makeElement(tag, className = '', text) {
  const element = document.createElement(tag);
  if (className) {
    element.className = className;
  }
  if (text !== undefined) {
    element.textContent = text;
  }
  return element;
}

function setStatus(message, type = 'success') {
  elements.status.textContent = message;
  elements.status.className = type === 'error' ? 'status error' : 'status';
  elements.status.hidden = !message;
}

async function api(path, options = {}) {
  const headers = new Headers(options.headers || {});
  if (options.body && !headers.has('Content-Type')) {
    headers.set('Content-Type', 'application/json');
  }
  const response = await fetch(path, {
    ...options,
    headers,
    credentials: 'same-origin'
  });
  if (response.status === 204) {
    return null;
  }
  const data = await response.json().catch(() => ({}));
  if (!response.ok) {
    const error = new Error(data.message || 'Une erreur est survenue.');
    error.code = data.error;
    throw error;
  }
  return data;
}

function showView(member) {
  state.member = member;
  elements.loginView.hidden = Boolean(member);
  elements.appView.hidden = !member;
  elements.memberBar.hidden = !member;
  elements.memberName.textContent = member ? `${member.firstName} ${member.lastInitial}.` : '';
  if (member) {
    const mode = member.travelMode === 'direct' ? 'direct' : 'carpool';
    const input = elements.travelModeInputs.find((item) => item.value === mode);
    if (input) {
      input.checked = true;
    }
    applyTravelMode(mode, true);
  }
}

function selectedTravelMode() {
  return elements.travelModeInputs.find((input) => input.checked)?.value || 'carpool';
}

function applyTravelMode(mode, persist = false) {
  state.travelMode = mode;
  const direct = mode === 'direct';
  elements.tripFormCard.hidden = direct;
  elements.tripsCard.hidden = direct;
  elements.travelModeMessage.textContent = direct
    ? 'Vous vous rendez directement sur place. Les trajets de covoiturage sont masqués.'
    : 'Vous pouvez proposer un trajet ou réserver une place.';
  if (persist) {
    try {
      localStorage.setItem('covoiturageTravelMode', mode);
    } catch {
      return;
    }
  }
}

function initTravelMode() {
  let mode = 'carpool';
  try {
    mode = localStorage.getItem('covoiturageTravelMode') || mode;
  } catch {
    mode = 'carpool';
  }
  const savedInput = elements.travelModeInputs.find((input) => input.value === mode);
  if (savedInput) {
    savedInput.checked = true;
  }
  applyTravelMode(selectedTravelMode());
  elements.travelModeInputs.forEach((input) => {
    input.addEventListener('change', async () => {
      const previousMode = state.travelMode;
      const mode = input.value;
      applyTravelMode(mode, true);
      try {
        await api('/api/member', {
          method: 'PATCH',
          body: JSON.stringify({ travelMode: mode })
        });
      } catch (error) {
        applyTravelMode(previousMode, true);
        setStatus(error.message, 'error');
        return;
      }
      await loadTrips();
    });
  });
}

function formatDate(value) {
  const formatted = new Intl.DateTimeFormat('fr-FR', {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
    year: 'numeric'
  }).format(new Date(`${value}T12:00:00`));
  return formatted.charAt(0).toUpperCase() + formatted.slice(1);
}

function periodLabel(period) {
  return period === 'full_day' ? 'Journée' : 'Matin';
}

function carIcon(kind, label, visibleLabel) {
  const seat = makeElement('span', `seat seat-${kind}`);
  seat.title = label;
  const svg = document.createElementNS(svgNamespace, 'svg');
  svg.setAttribute('class', `car car-${kind}`);
  svg.setAttribute('role', 'img');
  svg.setAttribute('aria-label', label);
  const use = document.createElementNS(svgNamespace, 'use');
  use.setAttribute('href', '#icon-car');
  svg.append(use);
  seat.append(svg, makeElement('span', 'seat-label', visibleLabel));
  return seat;
}

async function runTripAction(button, action, successMessage) {
  button.disabled = true;
  try {
    await action();
    setStatus(successMessage);
    await loadTrips();
  } catch (error) {
    setStatus(error.message, 'error');
    if (error.code === 'AUTH_REQUIRED') {
      showView(null);
    }
  } finally {
    button.disabled = false;
  }
}

function renderTrips() {
  elements.tripsList.replaceChildren();
  if (state.trips.length === 0) {
    elements.tripsList.append(makeElement(
      'p',
      'empty-state',
      'Aucun trajet ne correspond à ces filtres. Proposez le premier trajet !'
    ));
    return;
  }
  for (const trip of state.trips) {
    const card = makeElement('article', 'trip-card');
    const header = makeElement('div', 'trip-header');
    header.append(
      makeElement('h3', '', formatDate(trip.date)),
      makeElement('span', 'badge', periodLabel(trip.period))
    );
    card.append(header);
    const driver = trip.driver
      ? `${trip.driver.firstName} ${trip.driver.lastInitial}.`
      : 'Conducteur inconnu';
    card.append(makeElement('p', 'driver-line', `Conducteur : ${driver}`));
    const seats = makeElement('div', 'seats');
    seats.append(carIcon('driver', `Conducteur : ${driver}`, 'Conducteur'));
    for (let index = 0; index < trip.seats; index += 1) {
      const passenger = trip.passengers[index];
      if (passenger) {
        const fullName = `${passenger.firstName} ${passenger.lastInitial}.`;
        seats.append(carIcon('occupied', `Place occupée : ${fullName}`, passenger.firstName));
      } else {
        seats.append(carIcon('available', 'Place disponible', 'Libre'));
      }
    }
    card.append(seats);
    const availableLabel = trip.availableSeats === 0
      ? 'Toutes les places sont occupées'
      : `${trip.availableSeats} place${trip.availableSeats > 1 ? 's' : ''} disponible${trip.availableSeats > 1 ? 's' : ''}`;
    card.append(makeElement('p', 'seat-count', availableLabel));
    if (trip.passengers.length > 0) {
      const passengers = trip.passengers
        .map((passenger) => `${passenger.firstName} ${passenger.lastInitial}.`)
        .join(', ');
      card.append(makeElement('p', 'passenger-line', `Voyageurs : ${passengers}`));
    }
    const action = makeElement('button', 'button trip-action');
    action.type = 'button';
    if (trip.viewerStatus === 'driver') {
      action.textContent = 'Annuler le trajet';
      action.classList.add('button-danger');
      action.addEventListener('click', () => {
        if (window.confirm('Annuler ce trajet et libérer toutes les places ?')) {
          runTripAction(
            action,
            () => api(`/api/trips/${trip.id}`, { method: 'DELETE' }),
            'Le trajet a été annulé.'
          );
        }
      });
    } else if (trip.viewerStatus === 'passenger') {
      action.textContent = 'Je me désiste';
      action.classList.add('button-quiet');
      action.addEventListener('click', () => runTripAction(
        action,
        () => api(`/api/trips/${trip.id}/leave`, { method: 'POST' }),
        'Votre place a été libérée.'
      ));
    } else if (trip.viewerStatus === 'join') {
      action.textContent = 'Rejoindre le trajet';
      action.classList.add('button-primary');
      action.addEventListener('click', () => runTripAction(
        action,
        () => api(`/api/trips/${trip.id}/join`, { method: 'POST' }),
        'Votre place est réservée.'
      ));
    } else {
      action.textContent = trip.viewerStatus === 'full'
        ? 'Trajet complet'
        : trip.viewerStatus === 'past' ? 'Trajet passé' : 'Déjà engagé ce jour';
      action.classList.add('button-quiet');
      action.disabled = true;
    }
    card.append(action);
    elements.tripsList.append(card);
  }
}

function renderStats(stats) {
  if (!stats) {
    return;
  }
  elements.statsParticipants.textContent = stats.participants;
  elements.statsDirect.textContent = stats.direct;
  elements.statsCarpool.textContent = stats.carpool;
  elements.statsRoles.textContent = `Conducteurs : ${stats.drivers} · Passagers : ${stats.passengers}`;
}

async function loadTrips() {
  if (!state.member) {
    return;
  }
  const params = new URLSearchParams();
  if (elements.filterDate.value) {
    params.set('date', elements.filterDate.value);
  }
  if (elements.filterPeriod.value) {
    params.set('period', elements.filterPeriod.value);
  }
  try {
    const data = await api(`/api/trips${params.size ? `?${params}` : ''}`);
    state.trips = data.trips;
    renderTrips();
    renderStats(data.stats);
  } catch (error) {
    setStatus(error.message, 'error');
    if (error.code === 'AUTH_REQUIRED') {
      showView(null);
    }
  }
}

function localToday() {
  const now = new Date();
  return new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
}

function bindEvents() {
  elements.tripDate.min = localToday();
  initTravelMode();
  elements.loginForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = elements.loginForm.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
      const body = Object.fromEntries(new FormData(elements.loginForm));
      const data = await api('/api/auth', { method: 'POST', body: JSON.stringify(body) });
      elements.loginForm.reset();
      showView(data.member);
      setStatus(`Bonjour ${data.member.firstName}, votre espace est prêt.`);
      await loadTrips();
    } catch (error) {
      setStatus(error.message, 'error');
    } finally {
      button.disabled = false;
    }
  });
  elements.tripForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = elements.tripForm.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
      const body = Object.fromEntries(new FormData(elements.tripForm));
      await api('/api/trips', {
        method: 'POST',
        body: JSON.stringify({ ...body, seats: Number(body.seats) })
      });
      elements.tripForm.reset();
      setStatus('Le trajet a été publié pour le club.');
      await loadTrips();
    } catch (error) {
      setStatus(error.message, 'error');
      if (error.code === 'AUTH_REQUIRED') {
        showView(null);
      }
    } finally {
      button.disabled = false;
    }
  });
  elements.logoutButton.addEventListener('click', async () => {
    try {
      await api('/api/auth/logout', { method: 'POST' });
      state.trips = [];
      showView(null);
      setStatus('Vous êtes déconnecté.');
    } catch (error) {
      setStatus(error.message, 'error');
    }
  });
  elements.filterDate.addEventListener('change', loadTrips);
  elements.filterPeriod.addEventListener('change', loadTrips);
  elements.clearFilters.addEventListener('click', async () => {
    elements.filterDate.value = '';
    elements.filterPeriod.value = '';
    await loadTrips();
  });
}

async function init() {
  try {
    const data = await api('/api/session');
    showView(data.member);
    if (data.member) {
      await loadTrips();
    }
  } catch (error) {
    showView(null);
    setStatus(error.message, 'error');
  }
}

bindEvents();
init();

if ('serviceWorker' in navigator && (location.protocol === 'https:' || ['localhost', '127.0.0.1'].includes(location.hostname))) {
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('/sw.js').catch(() => undefined);
  });
}
