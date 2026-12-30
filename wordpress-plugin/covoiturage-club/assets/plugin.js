document.addEventListener('DOMContentLoaded', function () {
  const firstNameInput = document.getElementById('cc-first-name');
  const initialField = document.getElementById('cc-last-initial-field');
  const initialInput = document.getElementById('cc-last-initial');

  if (!firstNameInput || !initialField || !initialInput) {
    return;
  }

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
});
