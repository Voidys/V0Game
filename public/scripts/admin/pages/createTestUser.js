import { onPage } from '../../app/page.js';

/** Test data form: swaps the form for a spinner while the server creates the users. */
onPage(import.meta.url, () => {
  const form = document.getElementById('testDataForm');
  form?.addEventListener('submit', () => {
    form.classList.add('hidden');
    document.getElementById('loadingSpinner').classList.remove('hidden');
  });
});
