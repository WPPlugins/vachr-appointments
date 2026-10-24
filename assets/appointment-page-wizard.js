(function () {
	'use strict';
	function init() {
		var form = document.querySelector('.vap-page-wizard');
		if (!form) return;
		var steps = Array.prototype.slice.call(form.querySelectorAll('[data-vap-page-step]'));
		var progress = Array.prototype.slice.call(form.querySelectorAll('[data-vap-page-progress]'));
		var previous = form.querySelector('[data-vap-page-prev]');
		var next = form.querySelector('[data-vap-page-next]');
		var create = form.querySelector('[data-vap-page-create]');
		var provider = form.querySelector('[name="provider"]');
		var service = form.querySelector('[name="service"]');
		var title = form.querySelector('[data-vap-page-title]');
		var intro = form.querySelector('[data-vap-page-intro]');
		var introInput = intro ? intro.querySelector('textarea') : null;
		var current = 0;
		var suggestedTitle = title ? title.value : '';
		var config = window.VachrAppointmentPageWizard || {};
		var serviceProviders = config.serviceProviders || {};

		function updateTitle() {
			if (!title || title.value !== suggestedTitle) return;
			var providerOption = provider && provider.options[provider.selectedIndex];
			var serviceOption = service && service.options[service.selectedIndex];
			var providerName = providerOption && provider.value !== '0' ? providerOption.dataset.title : '';
			var serviceName = serviceOption && service.value !== '0' ? serviceOption.dataset.title : '';
			var titles = config.titles || {};
			var value = serviceName ? (titles.service || 'Book %s').replace('%s', serviceName) : (providerName ? (titles.provider || 'Book with %s').replace('%s', providerName) : (titles.default || 'Book an appointment'));
			title.value = value;
			suggestedTitle = value;
		}

		function filterServices() {
			if (!service || !provider) return;
			var providerId = parseInt(provider.value, 10) || 0;
			Array.prototype.forEach.call(service.options, function (option) {
				if (option.value === '0') { option.hidden = false; return; }
				var allowed = serviceProviders[option.value] || [];
				option.hidden = providerId > 0 && allowed.indexOf(providerId) === -1;
			});
			var selected = service.options[service.selectedIndex];
			if (selected && selected.hidden) service.value = '0';
			updateTitle();
		}

		function showStep(index) {
			current = Math.max(0, Math.min(index, steps.length - 1));
			steps.forEach(function (step, stepIndex) { step.hidden = stepIndex !== current; });
			progress.forEach(function (item, stepIndex) {
				item.classList.toggle('is-active', stepIndex === current);
				item.classList.toggle('is-complete', stepIndex < current);
			});
			previous.hidden = current === 0;
			next.hidden = current === steps.length - 1;
			create.hidden = current !== steps.length - 1;
		}

		function validateStep() {
			var invalid = steps[current].querySelector(':invalid');
			if (!invalid) return true;
			invalid.reportValidity();
			invalid.focus();
			return false;
		}

		if (provider) provider.addEventListener('change', filterServices);
		if (service) service.addEventListener('change', updateTitle);
		if (title) title.addEventListener('input', function () { if (title.value !== suggestedTitle) suggestedTitle = ''; });
		form.querySelectorAll('[name="layout"]').forEach(function (radio) {
			radio.addEventListener('change', function () {
				var showIntro = form.querySelector('[name="layout"]:checked').value === 'intro_form';
				intro.hidden = !showIntro;
				introInput.disabled = !showIntro;
			});
		});
		previous.addEventListener('click', function () { showStep(current - 1); });
		next.addEventListener('click', function () { if (validateStep()) showStep(current + 1); });
		form.addEventListener('submit', function (event) { if (!validateStep()) event.preventDefault(); });
		filterServices();
		showStep(0);
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
	else init();
})();
