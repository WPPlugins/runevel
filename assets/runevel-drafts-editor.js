"use strict";
document.querySelectorAll(".runevel-drafts-form").forEach((form) => {
  const operation = form.querySelector('[name="operation"]');
  const update = () => {
    const vision = form.querySelector("[data-runevel-draft-vision]");
    const image = form.querySelector("[data-runevel-draft-image]");
    const textService = form.querySelector("[data-runevel-draft-text-service]");
    const imageService = form.querySelector("[data-runevel-draft-image-service]");
    const variantHelp = form.querySelector("[data-runevel-variant-help]");
    const relatedHelp = form.querySelector("[data-runevel-related-help]");
    const ceiling = form.querySelector('[name="max_charge_minor"]');
    const selected = operation.selectedOptions[0];
    if (ceiling && selected && selected.dataset.runevelMaxCharge) {
      ceiling.value = selected.dataset.runevelMaxCharge;
    }
    if (vision) vision.hidden = operation.value !== "image_alt";
    if (image) image.hidden = operation.value !== "image";
    if (textService) textService.hidden = operation.value === "image";
    if (imageService) imageService.hidden = operation.value !== "image";
    if (variantHelp) variantHelp.hidden = operation.value !== "link_variants";
    if (relatedHelp) relatedHelp.hidden = operation.value !== "related_order";
  };
  if (operation) { operation.addEventListener("change", update); update(); }
  form.addEventListener("submit", (event) => {
    if (form.dataset.submitting === "1") { event.preventDefault(); return; }
    form.dataset.submitting = "1";
    form.setAttribute("aria-busy", "true");
    const loading = form.querySelector('[data-runevel-slot="loading-status"]');
    if (loading) loading.hidden = false;
  });
});
window.addEventListener("pageshow", () => {
  document.querySelectorAll('.runevel-drafts-form[data-submitting="1"]').forEach((form) => {
    delete form.dataset.submitting;
    form.removeAttribute("aria-busy");
    const loading = form.querySelector('[data-runevel-slot="loading-status"]');
    if (loading) loading.hidden = true;
  });
});
