(function () {
	'use strict';

	if (typeof document === 'undefined' || typeof window === 'undefined' || typeof BASCF7 === 'undefined') {
		return;
	}

	var forms = [];
	var queue = [];
	var loading = false;
	var refreshLocks = {};
	var refreshWaiters = {};
	var lastRefreshAt = {};
	var refreshCooldownMs = 1200;

	function hasClass(el, className) {
		return el && (' ' + el.className + ' ').indexOf(' ' + className + ' ') > -1;
	}

	function closestForm(el) {
		while (el && el.nodeType === 1) {
			if (el.tagName && el.tagName.toLowerCase() === 'form') {
				return el;
			}
			el = el.parentNode;
		}
		return null;
	}

	function getControls(form) {
		if (!form) {
			return null;
		}
		return form.querySelector('.bascf7-controls[data-bascf7-controls="1"]');
	}

	var fieldSelectors = [
		'.bascf7-hp', '.bascf7-token', '.bascf7-hp-name', '.bascf7-q',
		'.bascf7-js', '.bascf7-ts', '.bascf7-y', '.bascf7-d',
		'.bascf7-b', '.bascf7-bm', '.bascf7-comment-unit-tag'
	];

	function controlFields(controls) {
		var fields;
		var legacy = [];
		var i;
		if (!controls) {
			return [];
		}
		fields = controls.querySelectorAll('input[data-bascf7-field="1"]');
		if (controls.__bascf7Fields && controls.__bascf7Fields.length === fields.length) {
			for (i = 0; i < fields.length; i++) {
				if (!controls.contains(controls.__bascf7Fields[i])) {
					break;
				}
			}
			if (i === fields.length) {
				return controls.__bascf7Fields;
			}
		}
		if (fields.length >= 10) {
			controls.__bascf7Fields = Array.prototype.slice.call(fields);
			return controls.__bascf7Fields;
		}
		for (i = 0; i < fieldSelectors.length; i++) {
			var field = controls.querySelector(fieldSelectors[i]);
			if (field) {
				legacy.push(field);
			}
		}
		controls.__bascf7Fields = legacy;
		return legacy;
	}

	function findControlField(controls, selector) {
		var index = fieldSelectors.indexOf(selector);
		var fields;
		if (index < 0 || !controls) {
			return null;
		}
		fields = controlFields(controls);
		return fields.length > index ? fields[index] : null;
	}

	function removeExternalFields(form, controls, names) {
		var inputs = form.querySelectorAll('input[name]');
		var i;
		var name;
		for (i = 0; i < inputs.length; i++) {
			if (controls.contains(inputs[i])) {
				continue;
			}
			name = inputs[i].name;
			if (names.indexOf(name) !== -1 && inputs[i].parentNode) {
				inputs[i].parentNode.removeChild(inputs[i]);
			}
		}
	}

	function arrangeFields(controls, fields, order) {
		var nodes = [];
		var sequence = [];
		var used = {};
		var node;
		var index;
		var i;
		if (!Array.isArray(order)) {
			return;
		}
		for (i = 0; i < fields.length; i++) {
			node = fields[i];
			while (node && node.parentNode !== controls) {
				node = node.parentNode;
			}
			if (!node || nodes.indexOf(node) !== -1) {
				return;
			}
			nodes.push(node);
		}
		for (i = 0; i < order.length; i++) {
			index = order[i];
			if (typeof index !== 'number' || index % 1 !== 0 || index < 0 || index >= 11) {
				return;
			}
			if (index < fields.length) {
				if (used[index]) {
					return;
				}
				used[index] = true;
				sequence.push(nodes[index]);
			}
		}
		if (sequence.length !== fields.length) {
			return;
		}
		for (i = 0; i < sequence.length; i++) {
			controls.appendChild(sequence[i]);
		}
	}

	function getUnitTag(form) {
		var controls = getControls(form);
		if (!controls) {
			return '';
		}
		return controls.getAttribute('data-bascf7-unit-tag') || '';
	}

	function collectForms(context) {
		var root = context || document;
		var controls = root.querySelectorAll ? root.querySelectorAll('.bascf7-controls[data-bascf7-controls="1"]') : [];
		var i;
		for (i = 0; i < controls.length; i++) {
			var form = closestForm(controls[i]);
			if (form && forms.indexOf(form) === -1) {
				forms.push(form);
			}
		}
	}

	function markLoading(form) {
		var controls = getControls(form);
		if (controls) {
			controls.setAttribute('data-bascf7-ready', '0');
		}
	}

	function markReady(form) {
		var controls = getControls(form);
		if (controls) {
			controls.setAttribute('data-bascf7-ready', '1');
		}
	}

	function isReady(form) {
		var controls = getControls(form);
		if (!controls) {
			return true;
		}
		return '1' === controls.getAttribute('data-bascf7-ready');
	}

	function setValue(root, selector, value) {
		var field = findControlField(root, selector);
		if (field) {
			field.value = value;
		}
	}

	function getFieldValue(form, selector) {
		var controls = getControls(form);
		var field = findControlField(controls, selector);
		return field ? String(field.value || '') : '';
	}

	function applyChallenge(form, data) {
		var controls = getControls(form);
		var fields;
		var names = [];
		var previous = [];
		var stale;
		var behavior;
		var mode;
		var i;
		var parent;
		if (!controls || !data || !data.items || data.items.length < 10) {
			return false;
		}
		fields = controlFields(controls);
		if (fields.length < 10 || data.items.length < fields.length) {
			return false;
		}
		behavior = getFieldValue(form, '.bascf7-b');
		mode = getFieldValue(form, '.bascf7-bm');
		for (i = 0; i < fields.length; i++) {
			if (!data.items[i] || typeof data.items[i][0] !== 'string' || typeof data.items[i][1] !== 'string' ||
				!/^_?f[a-f0-9]{20}$/.test(data.items[i][0])) {
				return false;
			}
		}
		for (i = 0; i < fields.length; i++) {
			previous.push(fields[i].name);
			names.push(data.items[i][0]);
		}
		stale = controls.__bascf7StaleNames || [];
		for (i = 0; i < previous.length; i++) {
			if (stale.indexOf(previous[i]) === -1) {
				stale.push(previous[i]);
			}
		}
		controls.__bascf7StaleNames = stale.filter(function (name) {
			return names.indexOf(name) === -1;
		});
		for (i = 0; i < fields.length; i++) {
			fields[i].name = data.items[i][0];
			fields[i].value = data.items[i][1];
			fields[i].className = hasClass(form, 'wpcf7-form') ? (i === 0 ? 'wpcf7-form-control' : 'wpcf7-form-control wpcf7-hidden') : '';
			fields[i].setAttribute('data-bascf7-field', '1');
		}
		if (behavior === '1' && mode) {
			fields[8].value = behavior;
			fields[9].value = mode;
		}
		parent = fields[0].parentNode;
		if (parent && parent.tagName && parent.tagName.toLowerCase() === 'label' && parent.parentNode) {
			parent.parentNode.insertBefore(fields[0], parent);
			parent.parentNode.removeChild(parent);
		}
		parent = fields[0].parentNode;
		if (parent && hasClass(parent, 'bascf7-hp-wrap')) {
			parent.className = '';
		}
		removeExternalFields(form, controls, controls.__bascf7StaleNames.concat(names));
		arrangeFields(controls, fields, data.order);
		markReady(form);
		return true;
	}

	function restoreReadyIfFresh(form) {
		var token = getFieldValue(form, '.bascf7-token');
		var timestamp = parseInt(getFieldValue(form, '.bascf7-ts'), 10);
		var age = Math.floor(new Date().getTime() / 1000) - timestamp;
		if (token && timestamp > 0 && age >= 0 && age < (parseInt(BASCF7.maxAge, 10) || 43200)) {
			markReady(form);
		}
	}

	function requestChallenges(targetForms, callback) {
		var unitTags = [];
		var i;
		var body = [];
		var requestUrl = String(BASCF7.ajaxUrl || '');
		var usePublicEndpoint = false;

		for (i = 0; i < targetForms.length; i++) {
			var unitTag = getUnitTag(targetForms[i]);
			if (unitTag && unitTags.indexOf(unitTag) === -1) {
				unitTags.push(unitTag);
				markLoading(targetForms[i]);
			}
		}

		if (!unitTags.length) {
			if (callback) {
				callback();
			}
			return;
		}

		function handleComplete(success, responseText, usePublic) {
			var response;
			var payload;
			var applied = false;
			var allApplied = true;
			var j;
			if (success) {
				try {
					response = JSON.parse(responseText);
				} catch (e) {
					response = null;
				}
				if (response && response.success && response.data) {
					collectForms(document);
					for (j = 0; j < targetForms.length; j++) {
						payload = response.data[getUnitTag(targetForms[j])];
						if (!payload || !payload.items || payload.items.length < 10) {
							allApplied = false;
						}
					}
					if (allApplied) {
						for (j = 0; j < forms.length; j++) {
							payload = response.data[getUnitTag(forms[j])];
							if (payload && !applyChallenge(forms[j], payload)) {
								allApplied = false;
							}
						}
					}
					applied = allApplied;
				}
			}
			if (!applied && !usePublic && BASCF7.frontAction) {
				send(true);
				return;
			}
			if (!applied) {
				for (j = 0; j < targetForms.length; j++) {
					restoreReadyIfFresh(targetForms[j]);
				}
			}
			if (callback) {
				callback();
			}
		}

		function send(usePublic) {
			var xhr = new XMLHttpRequest();
			var bodyParts = [];
			var j;
			var url = usePublic ? String(BASCF7.publicUrl || window.location.href || '') : requestUrl;
			if (!url) {
				handleComplete(false, '', usePublic);
				return;
			}
			xhr.open('POST', url, true);
			xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
			xhr.onreadystatechange = function () {
				if (xhr.readyState !== 4) {
					return;
				}
				if (xhr.status >= 200 && xhr.status < 300) {
					handleComplete(true, xhr.responseText || '', usePublic);
					return;
				}
				if (!usePublic && BASCF7.frontAction) {
					send(true);
					return;
				}
				handleComplete(false, '', usePublic);
			};
			if (usePublic) {
				bodyParts.push('bascf7_action=' + encodeURIComponent(BASCF7.frontAction || ''));
			} else {
				bodyParts.push('action=' + encodeURIComponent(BASCF7.action || ''));
			}
			bodyParts.push('bascf7_protocol=2');
			for (j = 0; j < unitTags.length; j++) {
				bodyParts.push('unit_tags[]=' + encodeURIComponent(unitTags[j]));
			}
			xhr.send(bodyParts.join('&'));
		}

		send(false);
	}

	function refreshForms(targetForms, callback) {
		var filtered = [];
		var now = new Date().getTime();
		var i;
		var unitTag;
		if (!targetForms || !targetForms.length) {
			if (callback) {
				callback();
			}
			return;
		}

		for (i = 0; i < targetForms.length; i++) {
			unitTag = getUnitTag(targetForms[i]);
			if (!unitTag) {
				continue;
			}
			if (refreshLocks[unitTag]) {
				if (callback) {
					if (!refreshWaiters[unitTag]) {
						refreshWaiters[unitTag] = [];
					}
					refreshWaiters[unitTag].push(callback);
				}
				continue;
			}
			if (isReady(targetForms[i]) && lastRefreshAt[unitTag] && (now - lastRefreshAt[unitTag]) < refreshCooldownMs) {
				continue;
			}
			refreshLocks[unitTag] = true;
			filtered.push(targetForms[i]);
		}

		if (!filtered.length) {
			if (callback) {
				callback();
			}
			return;
		}

		queue.push({ forms: filtered.slice(0), callback: callback || null });
		processQueue();
	}

	function processQueue() {
		var item;
		var i;
		var unitTag;
		if (loading || !queue.length) {
			return;
		}
		loading = true;
		item = queue.shift();
		requestChallenges(item.forms, function () {
			loading = false;
			for (i = 0; i < item.forms.length; i++) {
				unitTag = getUnitTag(item.forms[i]);
				if (unitTag) {
					refreshLocks[unitTag] = false;
					lastRefreshAt[unitTag] = new Date().getTime();
					if (refreshWaiters[unitTag]) {
						var waiters = refreshWaiters[unitTag];
						refreshWaiters[unitTag] = [];
						for (var j = 0; j < waiters.length; j++) {
							waiters[j]();
						}
					}
				}
			}
			if (item.callback) {
				item.callback();
			}
			processQueue();
		});
	}

	function initialRefresh() {
		collectForms(document);
		refreshForms(forms);
	}

	function refreshOne(form, force) {
		if (form) {
			if (force) {
				lastRefreshAt[getUnitTag(form)] = 0;
			}
			refreshForms([form]);
		}
	}

	function fillMarkers(form) {
		var controls = getControls(form);
		var year;
		if (!controls) {
			return;
		}
		year = String(new Date().getFullYear());
		setValue(controls, '.bascf7-js', '1');
		if (!getFieldValue(form, '.bascf7-q')) {
			setValue(controls, '.bascf7-q', year);
		}
		if (!getFieldValue(form, '.bascf7-y')) {
			setValue(controls, '.bascf7-y', year);
		}
		if (!getFieldValue(form, '.bascf7-d')) {
			setValue(controls, '.bascf7-d', year);
		}
	}

	function resetBehavior(form) {
		var controls = getControls(form);
		if (!controls) {
			return;
		}
		setValue(controls, '.bascf7-b', '0');
		setValue(controls, '.bascf7-bm', '');
		controls.setAttribute('data-bascf7-behavior-ready', '0');
		controls.setAttribute('data-bascf7-behavior-mode', '');
		controls.removeAttribute('data-bascf7-mouse-x');
		controls.removeAttribute('data-bascf7-mouse-y');
	}

	function markBehavior(form, mode) {
		var controls = getControls(form);
		if (!controls || !mode) {
			return;
		}
		if ('1' === controls.getAttribute('data-bascf7-behavior-ready') && controls.getAttribute('data-bascf7-behavior-mode')) {
			return;
		}
		setValue(controls, '.bascf7-b', '1');
		setValue(controls, '.bascf7-bm', mode);
		controls.setAttribute('data-bascf7-behavior-ready', '1');
		controls.setAttribute('data-bascf7-behavior-mode', mode);
	}

	function captureMouseBehavior(form, event) {
		var controls = getControls(form);
		var lastX;
		var lastY;
		if (!controls || !event) {
			return;
		}
		if ('1' === controls.getAttribute('data-bascf7-behavior-ready')) {
			return;
		}
		lastX = parseInt(controls.getAttribute('data-bascf7-mouse-x') || '', 10);
		lastY = parseInt(controls.getAttribute('data-bascf7-mouse-y') || '', 10);
		if (!isNaN(lastX) && !isNaN(lastY)) {
			if (Math.abs(lastX - event.clientX) > 6 || Math.abs(lastY - event.clientY) > 6) {
				markBehavior(form, 'mouse');
				return;
			}
		}
		controls.setAttribute('data-bascf7-mouse-x', String(event.clientX));
		controls.setAttribute('data-bascf7-mouse-y', String(event.clientY));
	}


	function ensureControlsPlacement(form) {
		var controls = getControls(form);
		if (!controls || controls.parentNode === form) {
			return;
		}
		form.insertBefore(controls, form.firstChild || null);
	}

	function ensureFormState(form) {
		var controls = getControls(form);
		var hp;
		var hpName;
		if (!controls) {
			return;
		}
		ensureControlsPlacement(form);
		fillMarkers(form);
		if (!getFieldValue(form, '.bascf7-b')) {
			setValue(controls, '.bascf7-b', '0');
		}
		hp = findControlField(controls, '.bascf7-hp');
		hpName = getFieldValue(form, '.bascf7-hp-name');
		if (hp) {
			hp.name = hpName || hp.name || '';
			hp.disabled = false;
		}
	}

	function appendField(formData, name, value) {
		if (!name) {
			return;
		}
		if (typeof formData.set === 'function') {
			formData.set(name, value);
		} else {
			formData.append(name, value);
		}
	}

	function getFormByUnitTag(unitTag) {
		var i;
		for (i = 0; i < forms.length; i++) {
			if (getUnitTag(forms[i]) === unitTag) {
				return forms[i];
			}
		}
		return null;
	}

	function injectChallengeIntoFormData(formData, form) {
		var targetForm = form || null;
		var unitTag;
		var controls;
		var fields;
		var stale;
		var i;
		if (!formData || typeof formData.append !== 'function') {
			return formData;
		}
		if (!targetForm && formData.__bascf7Form) {
			targetForm = formData.__bascf7Form;
		}
		if (!targetForm && typeof formData.get === 'function') {
			unitTag = formData.get('_wpcf7_unit_tag') || '';
			if (unitTag) {
				collectForms(document);
				targetForm = getFormByUnitTag(String(unitTag));
			}
		}
		if (!targetForm) {
			return formData;
		}
		ensureFormState(targetForm);
		controls = getControls(targetForm);
		fields = controlFields(controls);
		stale = controls.__bascf7StaleNames || [];
		if (typeof formData.delete === 'function') {
			for (i = 0; i < stale.length; i++) {
				formData.delete(stale[i]);
			}
		}
		for (i = 0; i < fields.length; i++) {
			appendField(formData, fields[i].name, String(fields[i].value || ''));
		}
		return formData;
	}

	function isCf7FeedbackUrl(url) {
		return !!url && false !== String(url).indexOf('/contact-form-7/') && false !== String(url).indexOf('/feedback');
	}

	function patchFormData() {
		var NativeFormData;
		if (typeof window.FormData !== 'function' || window.FormData.__bascf7Patched) {
			return;
		}
		NativeFormData = window.FormData;
		window.FormData = function (form) {
			var instance = arguments.length ? new NativeFormData(form) : new NativeFormData();
			if (form && form.tagName && String(form.tagName).toLowerCase() === 'form' && getControls(form)) {
				instance.__bascf7Form = form;
				injectChallengeIntoFormData(instance, form);
			}
			return instance;
		};
		window.FormData.prototype = NativeFormData.prototype;
		window.FormData.__bascf7Patched = true;
		window.FormData.__bascf7Native = NativeFormData;
	}

	function patchFetch() {
		var originalFetch;
		if (typeof window.fetch !== 'function' || window.fetch.__bascf7Patched) {
			return;
		}
		originalFetch = window.fetch;
		window.fetch = function (input, init) {
			var requestUrl = '';
			var options = init || {};
			if (typeof input === 'string') {
				requestUrl = input;
			} else if (input && input.url) {
				requestUrl = input.url;
			}
			if (isCf7FeedbackUrl(requestUrl) && options && options.body && typeof options.body.append === 'function') {
				options.body = injectChallengeIntoFormData(options.body, null);
			}
			return originalFetch.call(this, input, options);
		};
		window.fetch.__bascf7Patched = true;
	}

	function patchXhr() {
		var proto = window.XMLHttpRequest && window.XMLHttpRequest.prototype;
		var originalOpen;
		var originalSend;
		if (!proto || proto.__bascf7Patched) {
			return;
		}
		originalOpen = proto.open;
		originalSend = proto.send;
		proto.open = function (method, url) {
			this.__bascf7Url = url || '';
			return originalOpen.apply(this, arguments);
		};
		proto.send = function (body) {
			if (body && typeof body.append === 'function' && isCf7FeedbackUrl(this.__bascf7Url || '')) {
				body = injectChallengeIntoFormData(body, null);
			}
			return originalSend.call(this, body);
		};
		proto.__bascf7Patched = true;
	}

	function bindSubmitGuard() {
		document.addEventListener('submit', function (event) {
			var form = event.target;
			var controls = getControls(form);
			if (!controls) {
				return;
			}
			ensureFormState(form);
			if (form.getAttribute('data-bascf7-autosubmit') === '1') {
				form.setAttribute('data-bascf7-autosubmit', '0');
				return;
			}
			if (isReady(form)) {
				return;
			}
			event.preventDefault();
			refreshForms([form], function () {
				if (isReady(form)) {
					ensureFormState(form);
					form.setAttribute('data-bascf7-autosubmit', '1');
					if (typeof form.requestSubmit === 'function') {
						form.requestSubmit();
					} else {
						form.submit();
					}
				}
			});
		}, true);
	}

	function bindFormData() {
		document.addEventListener('formdata', function (event) {
			var form = event.target;
			if (!form || !getControls(form) || !event.formData) {
				return;
			}
			injectChallengeIntoFormData(event.formData, form);
		});
	}


	function bindBehaviorEvents() {
		document.addEventListener('mousemove', function (event) {
			var form = closestForm(event.target);
			if (form && getControls(form)) {
				captureMouseBehavior(form, event);
			}
		}, true);

		document.addEventListener('mousedown', function (event) {
			var form = closestForm(event.target);
			if (form && getControls(form)) {
				markBehavior(form, 'mouse');
			}
		}, true);

		document.addEventListener('touchstart', function (event) {
			var form = closestForm(event.target);
			if (form && getControls(form)) {
				markBehavior(form, 'touch');
			}
		}, true);

		document.addEventListener('pointerdown', function (event) {
			var form = closestForm(event.target);
			if (!form || !getControls(form)) {
				return;
			}
			if (event.pointerType === 'touch' || event.pointerType === 'pen') {
				markBehavior(form, 'touch');
			} else if (event.pointerType === 'mouse') {
				markBehavior(form, 'mouse');
			}
		}, true);

		document.addEventListener('keydown', function (event) {
			var form = closestForm(event.target);
			if (form && getControls(form)) {
				markBehavior(form, 'keyboard');
			}
		}, true);
	}

	function bindRefreshEvents() {
		var events = BASCF7.refreshEvents || [];
		var i;
		for (i = 0; i < events.length; i++) {
			document.addEventListener(events[i], function (event) {
				refreshOne(event.target, true);
			}, false);
		}
	}

	function bindDomWatcher() {
		if (typeof MutationObserver === 'undefined') {
			return;
		}
		var observer = new MutationObserver(function (mutations) {
			var newForms = [];
			var i;
			var j;
			for (i = 0; i < mutations.length; i++) {
				for (j = 0; j < mutations[i].addedNodes.length; j++) {
					var node = mutations[i].addedNodes[j];
					if (!node || node.nodeType !== 1) {
						continue;
					}
					collectForms(node);
				}
			}
			for (i = 0; i < forms.length; i++) {
				if (!isReady(forms[i])) {
					newForms.push(forms[i]);
				}
			}
			if (newForms.length) {
				refreshForms(newForms);
			}
		});
		observer.observe(document.documentElement || document.body, { childList: true, subtree: true });
	}

	function ready(fn) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', fn);
		} else {
			fn();
		}
	}

	ready(function () {
		initialRefresh();
		bindSubmitGuard();
		bindFormData();
		bindBehaviorEvents();
		bindRefreshEvents();
		bindDomWatcher();
		patchFormData();
		patchFetch();
		patchXhr();
	});
})();
