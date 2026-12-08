'use strict';
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('.runevel-external-form').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      if (form.dataset.submitted === '1') { event.preventDefault(); return; }
      if (!form.reportValidity()) { event.preventDefault(); return; }
      form.dataset.submitted = '1';
      const status = form.querySelector('[data-runevel-slot="loading-status"]');
      if (status) { status.hidden = false; }
      const button = form.querySelector('button[type="submit"]');
      if (button) { button.disabled = true; }
      form.setAttribute('aria-busy', 'true');
    });
  });
});
