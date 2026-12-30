document.addEventListener('DOMContentLoaded', function () {
  const dateInput = document.getElementById('cc-agenda-date');
  if (!dateInput) {
    return;
  }

  const destination = document.getElementById('cc-agenda-destination');
  const tripCards = document.querySelectorAll('.cc-trip-card[data-date]');
  let agenda = {};

  try {
    agenda = JSON.parse(dateInput.dataset.agenda || '{}');
  } catch (error) {
    agenda = {};
  }

  function updateAgenda() {
    const date = dateInput.value;

    if (destination) {
      if (date && agenda[date]) {
        destination.textContent = 'Lieu de la randonnée : ' + agenda[date];
      } else if (date) {
        destination.textContent = 'Aucune randonnée trouvée à cette date.';
      } else {
        destination.textContent = 'Choisissez une date pour voir le lieu de la randonnée.';
      }
    }

    tripCards.forEach(function (card) {
      card.hidden = date !== '' && card.dataset.date !== date;
    });

    const url = new URL(window.location.href);
    if (date) {
      url.searchParams.set('agenda_date', date);
    } else {
      url.searchParams.delete('agenda_date');
    }
    window.history.replaceState({}, '', url);
  }

  dateInput.addEventListener('change', updateAgenda);
  updateAgenda();
});
