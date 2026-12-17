import { onPage } from '../../app/page.js';

/**
 * Ticket reply form: the canned reply picker (`select[data-canned-picker=<textarea id>]`) appends the `data-body` of the
 * chosen option to the textarea, then resets itself.
 */
onPage(import.meta.url, () => {
  const picker = document.querySelector('[data-canned-picker]');
  if (!picker) {
    return undefined;
  }
  const onChange = () => {
    const option = picker.selectedOptions[0];
    const target = document.getElementById(picker.dataset.cannedPicker);
    if (target && option?.dataset.body) {
      target.value = target.value ? `${target.value}\n${option.dataset.body}` : option.dataset.body;
      target.focus();
    }
    picker.value = '';
  };
  picker.addEventListener('change', onChange);
  return () => picker.removeEventListener('change', onChange);
});
