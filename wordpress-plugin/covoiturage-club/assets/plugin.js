document.addEventListener('DOMContentLoaded', function () {
  const firstNameInput = document.getElementById('cc-first-name');
  const initialField = document.getElementById('cc-last-initial-field');
  const initialInput = document.getElementById('cc-last-initial');

  if (firstNameInput && initialField && initialInput) {
    let existingNames = [];
    try {
      existingNames = JSON.parse(firstNameInput.dataset.existingNames || '[]');
    } catch (error) {
      existingNames = [];
    }

    function toggleInitial() {
      const name = firstNameInput.value.trim().toLocaleLowerCase('fr-FR');
      const similar = existingNames.includes(name);
      initialField.hidden = !similar;
      initialInput.required = similar;
      if (!similar) {
        initialInput.value = '';
      }
    }

    firstNameInput.addEventListener('input', toggleInitial);
    toggleInitial();
  }

  document.querySelectorAll('[data-cc-join-trip]').forEach(function (seat) {
    function chooseSeat() {
      const tripId = seat.getAttribute('data-cc-join-trip');
      const form = document.getElementById('cc-seat-join-' + tripId);
      if (!form) {
        return;
      }
      const seatInput = form.querySelector('input[name="seat_key"]');
      if (seatInput) {
        seatInput.value = seat.getAttribute('data-cc-seat');
      }
      form.submit();
    }

    seat.addEventListener('click', chooseSeat);
    seat.addEventListener('keydown', function (event) {
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        chooseSeat();
      }
    });
  });
});
