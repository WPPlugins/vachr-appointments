(function (wp) {
	if (!wp || !wp.blocks || !wp.element || !wp.components || !wp.blockEditor) return;

	var el = wp.element.createElement;
	var registerBlockType = wp.blocks.registerBlockType;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var SelectControl = wp.components.SelectControl;
	var ToggleControl = wp.components.ToggleControl;
	var Placeholder = wp.components.Placeholder;
	var __ = wp.i18n.__;
	var config = window.VAPAppointmentBlock || {};
	var choices = function (items, emptyLabel) {
		return [{ value: '0', label: emptyLabel }].concat((items || []).map(function (item) {
			return { value: String(item.value), label: item.label };
		}));
	};
	var layoutOptions = [
		{ value: 'standard', label: __('Standard width', 'vachr-appointments') },
		{ value: 'compact', label: __('Compact', 'vachr-appointments') },
		{ value: 'wide', label: __('Wide', 'vachr-appointments') }
	];
	var field = function (label, value, options, onChange) {
		return el(SelectControl, { label: label, value: value, options: options, onChange: onChange });
	};
	var selectedIds = function (ids, legacyId) {
		return ids && ids.length ? ids : (legacyId ? [legacyId] : []);
	};
	var multiField = function (label, ids, options, onChange) {
		return el(SelectControl, {
			label: label, multiple: true, value: ids.length ? ids.map(String) : ['0'], options: options,
			onChange: function (values) {
				// Selecting All clears a subset; selecting items from All starts a subset.
				if (ids.length && values.indexOf('0') !== -1) { onChange([]); return; }
				onChange(values.map(Number).filter(function (id) { return id > 0; }));
			}
		});
	};

	registerBlockType('vachr-appointments/booking-form', {
		apiVersion: 2,
		title: __('Vachr Appointments', 'vachr-appointments'),
		description: __('Add an appointment booking form and optionally limit it to a provider or service.', 'vachr-appointments'),
		category: 'widgets',
		icon: 'calendar-alt',
		attributes: {
			provider: { type: 'number', default: 0 },
			service: { type: 'number', default: 0 },
			providerIds: { type: 'array', items: { type: 'number' }, default: [] },
			serviceIds: { type: 'array', items: { type: 'number' }, default: [] },
			language: { type: 'string', default: '' },
			currency: { type: 'string', default: '' },
			layout: { type: 'string', default: 'standard' },
			allowProviderChoice: { type: 'boolean', default: true },
			showProvidersOnTimes: { type: 'boolean', default: false },
			showCountry: { type: 'boolean', default: false },
			showStreet: { type: 'boolean', default: false },
			showLanguage: { type: 'boolean', default: false },
			requirePhone: { type: 'boolean', default: false },
			requireCountry: { type: 'boolean', default: false },
			requireStreet: { type: 'boolean', default: false },
			requireLanguage: { type: 'boolean', default: false }
		},
		supports: { align: ['wide', 'full'], html: false },
		edit: function (props) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;
			var blockProps = useBlockProps({ className: 'vachr-appointment-block-preview vap-editor-layout-' + (attributes.layout || 'standard') });
			var languageOptions = [{ value: '', label: __('Use site language', 'vachr-appointments') }].concat((config.languages || []).map(function (language) {
				return { value: language, label: language.toUpperCase() };
			}));
			var currencyOptions = [{ value: '', label: __('Automatic', 'vachr-appointments') }].concat((config.currencies || []).map(function (currency) {
				return { value: currency, label: currency };
			}));
			var providerIds = selectedIds(attributes.providerIds, attributes.provider);
			var serviceIds = selectedIds(attributes.serviceIds, attributes.service);
			var providerLabels = (config.providers || []).filter(function (item) { return providerIds.indexOf(Number(item.value)) !== -1; }).map(function (item) { return item.label; });
			var serviceLabels = (config.services || []).filter(function (item) { return serviceIds.indexOf(Number(item.value)) !== -1; }).map(function (item) { return item.label; });
			var serviceAvailable = function (id, ids) {
				var allowed = (config.serviceProviders || {})[id] || [];
				return !ids.length || ids.some(function (providerId) { return allowed.indexOf(providerId) !== -1; });
			};
			var serviceChoices = (config.services || []).filter(function (item) {
				return serviceAvailable(item.value, providerIds);
			});
			var providerChoices = choices(config.providers, __('All providers', 'vachr-appointments'));
			var serviceOptions = choices(serviceChoices, __('All services', 'vachr-appointments'));
			var controls = function () {
				return el('div', { className: 'vap-block-editor-controls' },
					multiField(__('Provider', 'vachr-appointments'), providerIds, providerChoices, function (ids) {
						setAttributes({ provider: 0, providerIds: ids, service: 0, serviceIds: serviceIds.filter(function (id) { return serviceAvailable(id, ids); }) });
					}),
					multiField(__('Service', 'vachr-appointments'), serviceIds, serviceOptions, function (ids) { setAttributes({ service: 0, serviceIds: ids }); }),
					field(__('Language', 'vachr-appointments'), attributes.language || '', languageOptions, function (value) { setAttributes({ language: value }); }),
					field(__('Currency', 'vachr-appointments'), attributes.currency || '', currencyOptions, function (value) { setAttributes({ currency: value }); }),
					field(__('Layout preset', 'vachr-appointments'), attributes.layout || 'standard', layoutOptions, function (value) { setAttributes({ layout: value }); }),
					el(ToggleControl, {
						label: __('Let customers choose who will serve them', 'vachr-appointments'),
						checked: attributes.allowProviderChoice !== false,
						onChange: function (value) { setAttributes({ allowProviderChoice: value, showProvidersOnTimes: value ? attributes.showProvidersOnTimes : false }); }
					}),
					el(ToggleControl, {
						label: __('Show provider mini profiles on available times', 'vachr-appointments'),
						help: __('Customers can select a provider directly from a time slot.', 'vachr-appointments'),
						checked: !!attributes.showProvidersOnTimes,
						disabled: attributes.allowProviderChoice === false,
						onChange: function (value) { setAttributes({ showProvidersOnTimes: value }); }
					}),
					el(ToggleControl, {
						label: __('Ask for the customer country', 'vachr-appointments'),
						checked: !!attributes.showCountry,
						onChange: function (value) { setAttributes({ showCountry: value, requireCountry: value ? attributes.requireCountry : false }); }
					}),
					el(ToggleControl, {
						label: __('Ask for the customer street', 'vachr-appointments'),
						checked: !!attributes.showStreet,
						onChange: function (value) { setAttributes({ showStreet: value, requireStreet: value ? attributes.requireStreet : false }); }
					}),
					el(ToggleControl, {
						label: __('Ask for the customer language', 'vachr-appointments'),
						checked: !!attributes.showLanguage,
						onChange: function (value) { setAttributes({ showLanguage: value, requireLanguage: value ? attributes.requireLanguage : false }); }
					}),
					el(ToggleControl, {
						label: __('Phone is required', 'vachr-appointments'),
						checked: !!attributes.requirePhone,
						onChange: function (value) { setAttributes({ requirePhone: value }); }
					}),
					el(ToggleControl, {
						label: __('Street is required', 'vachr-appointments'),
						checked: !!attributes.requireStreet,
						disabled: !attributes.showStreet,
						onChange: function (value) { setAttributes({ requireStreet: value }); }
					}),
					el(ToggleControl, {
						label: __('Country is required', 'vachr-appointments'),
						checked: !!attributes.requireCountry,
						disabled: !attributes.showCountry,
						onChange: function (value) { setAttributes({ requireCountry: value }); }
					}),
					el(ToggleControl, {
						label: __('Language is required', 'vachr-appointments'),
						checked: !!attributes.requireLanguage,
						disabled: !attributes.showLanguage,
						onChange: function (value) { setAttributes({ requireLanguage: value }); }
					})
				);
			};

			return el(wp.element.Fragment, {},
				el(InspectorControls, {},
					el(PanelBody, { title: __('Booking form settings', 'vachr-appointments'), initialOpen: true },
						controls()
					)
				),
				el('div', blockProps,
					el(Placeholder, { icon: 'calendar-alt', label: __('Vachr Appointments', 'vachr-appointments') },
						controls(),
						el('p', {}, __('The booking form will appear here on the published page.', 'vachr-appointments')),
						el('p', {}, [
							providerLabels.length ? providerLabels.join(', ') : __('All providers', 'vachr-appointments'),
							' · ', serviceLabels.length ? serviceLabels.join(', ') : __('All services', 'vachr-appointments'),
							attributes.language ? ' · ' + attributes.language.toUpperCase() : '',
							attributes.currency ? ' · ' + attributes.currency : ''
						])
					)
				)
			);
		},
		save: function () { return null; }
	});
	// Staff widgets: provider/service/language/currency only; the widget itself runs on the published page.
	var registerSimple = function (name, title, description, icon, hint) {
		registerBlockType(name, {
			apiVersion: 2,
			title: title,
			description: description,
			category: 'widgets',
			icon: icon,
			attributes: {
				providerIds: { type: 'array', items: { type: 'number' }, default: [] },
				serviceIds: { type: 'array', items: { type: 'number' }, default: [] },
				language: { type: 'string', default: '' },
				currency: { type: 'string', default: '' }
			},
			supports: { align: ['wide', 'full'], html: false },
			edit: function (props) {
				var attributes = props.attributes;
				var setAttributes = props.setAttributes;
				var blockProps = useBlockProps({ className: 'vachr-appointment-block-preview' });
				var providerIds = selectedIds(attributes.providerIds, 0);
				var serviceIds = selectedIds(attributes.serviceIds, 0);
				var languageOptions = [{ value: '', label: __('Use site language', 'vachr-appointments') }].concat((config.languages || []).map(function (language) {
					return { value: language, label: language.toUpperCase() };
				}));
				var currencyOptions = [{ value: '', label: __('Automatic', 'vachr-appointments') }].concat((config.currencies || []).map(function (currency) {
					return { value: currency, label: currency };
				}));
				var serviceAvailable = function (id, ids) {
					var allowed = (config.serviceProviders || {})[id] || [];
					return !ids.length || ids.some(function (providerId) { return allowed.indexOf(providerId) !== -1; });
				};
				var controls = function () {
					return el('div', { className: 'vap-block-editor-controls' },
						multiField(__('Provider', 'vachr-appointments'), providerIds, choices(config.providers, __('All providers', 'vachr-appointments')), function (ids) {
							setAttributes({ providerIds: ids, serviceIds: serviceIds.filter(function (id) { return serviceAvailable(id, ids); }) });
						}),
						multiField(__('Service', 'vachr-appointments'), serviceIds, choices((config.services || []).filter(function (item) { return serviceAvailable(item.value, providerIds); }), __('All services', 'vachr-appointments')), function (ids) { setAttributes({ serviceIds: ids }); }),
						field(__('Language', 'vachr-appointments'), attributes.language || '', languageOptions, function (value) { setAttributes({ language: value }); }),
						field(__('Currency', 'vachr-appointments'), attributes.currency || '', currencyOptions, function (value) { setAttributes({ currency: value }); })
					);
				};
				return el(wp.element.Fragment, {},
					el(InspectorControls, {}, el(PanelBody, { title: title, initialOpen: true }, controls())),
					el('div', blockProps,
						el(Placeholder, { icon: icon, label: title },
							controls(),
							el('p', {}, hint)
						)
					)
				);
			},
			save: function () { return null; }
		});
	};

	registerSimple(
		'vachr-appointments/reception-desk',
		__('Appointment reception desk', 'vachr-appointments'),
		__('Day, week and month calendar with reservations and one-click walk-in booking. Protect the page with a password.', 'vachr-appointments'),
		'calendar',
		__('Set the page Visibility to Password protected so staff can use the desk without a login.', 'vachr-appointments')
	);
})(window.wp);
