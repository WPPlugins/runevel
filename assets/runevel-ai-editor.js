'use strict';
document.addEventListener('submit', event => {
  const form = event.target;
  if (!(form instanceof HTMLFormElement) || !form.classList.contains('runevel-ai-form')) return;
  if (form.dataset.aiSubmitting === '1') { event.preventDefault(); return; }
  form.dataset.aiSubmitting = '1';
  form.setAttribute('aria-busy', 'true');
  const loading = form.querySelector('[data-runevel-slot="loading-status"]');
  if (loading) loading.hidden = false;
  for (const button of form.querySelectorAll('button[type="submit"]')) button.setAttribute('aria-disabled', 'true');
});
