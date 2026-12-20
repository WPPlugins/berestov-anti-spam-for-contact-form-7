(function () {
	'use strict';

	if (typeof document === 'undefined' || typeof window === 'undefined' || typeof BASCF7 === 'undefined') {
		return;
	}

	var forms = [];
	var queue = [];
	var loading = false;
	var refreshLocks = Object.create(null);
	var refreshWaiters = Object.create(null);
	var lastRefreshAt = Object.create(null);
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
		if (controls.__bascf7Protocol === 4) {
			return controls.__bascf7Active[index] || null;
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
		var tag = controls.getAttribute('data-bascf7-unit-tag') || '';
		if (tag.indexOf('comment-form-') === 0) {
			var post = form.querySelector('input[name="comment_post_ID"]');
			if (post && /^[1-9][0-9]*$/.test(post.value)) {
				return 'comment-form-' + post.value;
			}
		}
		return tag;
	}

	function collectForms(context) {
		var root = context || document;
		var controls = root.querySelectorAll ? root.querySelectorAll('.bascf7-controls[data-bascf7-controls="1"]') : [];
		var i;
		for (i = 0; i < controls.length; i++) {
			var form = closestForm(controls[i]);
			if (form && forms.indexOf(form) === -1) {
				forms.push(form);
				if (!controls[i].__bascf7ReceivedAt) {
					markLoading(form);
				}
			}
		}
	}

	function markLoading(form) {
		var controls = getControls(form);
		if (controls) {
			controls.setAttribute('data-bascf7-ready', '0');
		}
	}

	function refreshNotice(form, show, changed) {
		var notice = form.querySelector('[data-bascf7-error]');
		if (show) {
			if (!notice) {
				notice = document.createElement('div');
				notice.setAttribute('role', 'alert');
				form.appendChild(notice);
			}
			notice.setAttribute('data-bascf7-error', changed ? 'changed' : '1');
			var message = changed ? BASCF7.changedError : BASCF7.refreshError;
			if (!message && window.wp && window.wp.i18n && typeof window.wp.i18n.__ === 'function') {
				message = changed ? window.wp.i18n.__('The form has changed. Please submit it again.', 'berestov-anti-spam-for-contact-form-7') :
					window.wp.i18n.__('Could not refresh form protection. Please try again.', 'berestov-anti-spam-for-contact-form-7');
			}
			notice.textContent = message || (changed ? 'The form has changed. Please submit it again.' : 'Could not refresh form protection. Please try again.');
		} else if (notice) {
			notice.parentNode.removeChild(notice);
		}
	}

	function markReady(form) {
		var controls = getControls(form);
		if (controls) {
			controls.setAttribute('data-bascf7-ready', '1');
			controls.__bascf7RefreshFailed = false;
			if (!form.querySelector('[data-bascf7-error="changed"]')) {
				refreshNotice(form, false);
			}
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
		var mapped = [];
		var seen = {};
		var position;
		var protocol = data && (data.protocol === 3 || data.protocol === 4) ? data.protocol : 2;
		var active = {};
		var order;
		var items;
		var hpIndex;
		var swap;
		if (!controls || !data || !Array.isArray(data.items) || data.items.length < 10 || data.items.length > 11) {
			return false;
		}
		fields = controlFields(controls);
		items = data.items.slice();
		order = data.order;
		if (protocol === 4) {
			if (items.length !== 10 || !Array.isArray(data.active) || data.active.length !== 3) {
				return false;
			}
			if (fields.length === 11) {
				items.push(data.extra);
			}
		}
		if (fields.length < 10 || fields.length > items.length) {
			return false;
		}
		var trap = getFieldValue(form, '.bascf7-hp');
		behavior = getFieldValue(form, '.bascf7-b');
		mode = getFieldValue(form, '.bascf7-bm');
		if (protocol === 3 && (!Array.isArray(data.map) || data.map.length !== items.length)) {
			return false;
		}
		for (i = 0; i < items.length; i++) {
			position = protocol === 3 ? data.map[i] : i;
			if (typeof position !== 'number' || position % 1 !== 0 || position < 0 || position >= items.length || seen[position]) {
				return false;
			}
			seen[position] = true;
			mapped.push(items[position]);
			if (!Array.isArray(mapped[i]) || typeof mapped[i][0] !== 'string' || typeof mapped[i][1] !== 'string' ||
				!/^_?f[a-f0-9]{20}$/.test(mapped[i][0]) || names.indexOf(mapped[i][0]) !== -1) {
				return false;
			}
			names.push(mapped[i][0]);
		}
		if (protocol === 4) {
			order = [];
			hpIndex = names.indexOf(data.active[0]);
			if (hpIndex < 0 || data.active[1] === data.active[2]) {
				return false;
			}
			mapped.unshift(mapped.splice(hpIndex, 1)[0]);
			active[0] = fields[0];
			for (i = 0; i < fields.length; i++) {
				if (i && mapped[i][0] === data.active[1]) {
					active[8] = fields[i];
				} else if (i && mapped[i][0] === data.active[2]) {
					active[9] = fields[i];
				}
				order.push(i);
			}
			if (!active[8] || !active[9]) {
				return false;
			}
			for (i = order.length - 1; i > 0; i--) {
				position = Math.floor(Math.random() * (i + 1));
				swap = order[position];
				order[position] = order[i];
				order[i] = swap;
			}
		}
		names.length = fields.length;
		for (i = 0; i < fields.length; i++) {
			previous.push(fields[i].name);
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
			fields[i].name = mapped[i][0];
			fields[i].value = mapped[i][1];
			fields[i].className = hasClass(form, 'wpcf7-form') ? (i === 0 ? 'wpcf7-form-control' : 'wpcf7-form-control wpcf7-hidden') : '';
			fields[i].setAttribute('data-bascf7-field', '1');
		}
		if (trap) {
			fields[0].value = trap;
		}
		if (behavior === '1' && mode) {
			(active[8] || fields[8]).value = behavior;
			(active[9] || fields[9]).value = mode;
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
		arrangeFields(controls, fields, order);
		controls.__bascf7Active = active;
		controls.__bascf7Spent = false;
		controls.__bascf7RefreshFailed = false;
		controls.__bascf7MinAge = protocol === 4 ? data.minAge : BASCF7.minAge;
		controls.__bascf7MaxAge = protocol === 4 ? data.maxAge : BASCF7.maxAge;
		controls.__bascf7Protocol = protocol;
		controls.setAttribute('data-bascf7-unit-tag', getUnitTag(form));
		controls.__bascf7ReceivedAt = new Date().getTime();
		controls.__bascf7StaticValues = protocol === 4 ? staticControlSnapshot(controls) : null;
		markReady(form);
		return true;
	}

	function challengeAge(form) {
		var controls = getControls(form);
		var start = controls.__bascf7ReceivedAt || parseInt(getFieldValue(form, '.bascf7-ts'), 10) * 1000;
		return start ? new Date().getTime() - start : -1;
	}

	function challengeNeedsRefresh(form, expiredOnly) {
		var controls = getControls(form);
		var age;
		var maxAge;
		var margin;
		if (!controls) {
			return false;
		}
		maxAge = parseInt(controls.__bascf7MaxAge || BASCF7.maxAge, 10) || 43200;
		margin = expiredOnly ? 0 : Math.min(60, Math.floor(maxAge / 10));
		age = challengeAge(form);
		return getUnitTag(form) !== controls.getAttribute('data-bascf7-unit-tag') || controls.__bascf7Spent || age < 0 || age >= (maxAge - margin) * 1000;
	}

	function submitDelay(form) {
		var controls = getControls(form);
		var minAge = parseFloat(controls.__bascf7MinAge === undefined ? BASCF7.minAge : controls.__bascf7MinAge);
		var age = challengeAge(form);
		if (!isFinite(minAge) || minAge < 0) {
			minAge = 1.5;
		}
		if (!controls.__bascf7ReceivedAt) {
			age = Math.max(0, age - 1000);
		}
		return minAge ? Math.max(0, Math.ceil(minAge * 1000 - age)) : 0;
	}

	function refreshAgedForms() {
		var aged = [];
		var i;
		collectForms(document);
		for (i = 0; i < forms.length; i++) {
			if (challengeNeedsRefresh(forms[i])) {
				aged.push(forms[i]);
			}
		}
		if (aged.length) {
			refreshForms(aged);
		}
	}

	function restoreReadyIfFresh(form) {
		var controls = getControls(form);
		if (!controls) {
			return;
		}
		controls.__bascf7RefreshFailed = true;
		markLoading(form);
	}

	function staticControlSnapshot(controls) {
		var fields = controlFields(controls);
		var active = controls && controls.__bascf7Active || {};
		var values = [];
		var i;
		for (i = 0; i < fields.length; i++) {
			values.push(fields[i], fields[i].name, fields[i].type, fields[i].disabled);
			if (fields[i] !== active[8] && fields[i] !== active[9] && fields[i].type === 'hidden') {
				values.push(fields[i].value);
			}
		}
		return values;
	}

	function sameValues(first, second) {
		var i;
		if (!first || !second || first.length !== second.length) {
			return false;
		}
		for (i = 0; i < first.length; i++) {
			if (first[i] !== second[i]) {
				return false;
			}
		}
		return true;
	}

	function requestChallenges(targetForms, callback, check, lockedTags) {
		var renewed = [false, false];
		var unitTags = [];
		var i;
		var requestUrl = String(BASCF7.ajaxUrl || '');
		var checkedControls = check ? getControls(targetForms[0]) : null;
		var checkedValues;
		var checkedAgain = false;

		for (i = 0; i < targetForms.length; i++) {
			var unitTag = lockedTags[i];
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
				if (check && response && response.success && response.data && response.data.current === true &&
					checkedControls && checkedControls === getControls(targetForms[0]) && getUnitTag(targetForms[0]) === lockedTags[0]) {
					if (sameValues(checkedValues, staticControlSnapshot(checkedControls))) {
						checkedControls.__bascf7StaticValues = checkedValues;
						markReady(targetForms[0]);
						callback();
						return;
					}
					if (!checkedAgain) {
						checkedAgain = true;
						send(usePublic);
						return;
					}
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
			var complete = false;
			function finish(success) {
				if (complete) {
					return;
				}
				complete = true;
				if (!success && (xhr.status === 403 || xhr.status === 503)) {
					var error;
					try {
						error = JSON.parse(xhr.responseText).data;
					} catch (e) {
						error = null;
					}
					if (error && error.code === 'invalid_nonce' && !renewed[usePublic ? 1 : 0] && typeof error.nonce === 'string' && /^[a-zA-Z0-9_-]{1,64}$/.test(error.nonce)) {
						renewed[usePublic ? 1 : 0] = true;
						BASCF7.nonce = error.nonce;
						send(usePublic);
						return;
					}
					if (error && error.code === 'storage_error') {
						for (var k = 0; k < targetForms.length; k++) {
							var controls = getControls(targetForms[k]);
							if (controls) {
								controls.__bascf7Spent = true;
							}
						}
					}
				}
				handleComplete(success, success ? xhr.responseText : '', usePublic);
			}
			if (usePublic) {
				bodyParts.push('bascf7_action=' + encodeURIComponent(BASCF7.frontAction || ''));
			} else {
				bodyParts.push('action=' + encodeURIComponent(BASCF7.action || ''));
			}
			bodyParts.push('bascf7_nonce=' + encodeURIComponent(BASCF7.nonce || ''));
			bodyParts.push('bascf7_protocol=4');
			if (check) {
				var fields = controlFields(checkedControls);
				checkedValues = staticControlSnapshot(checkedControls);
				bodyParts.push('bascf7_check=1');
				for (j = 0; j < fields.length; j++) {
					if (fields[j].type === 'hidden' && /^_f[a-f0-9]{20}$/.test(fields[j].name)) {
						bodyParts.push(encodeURIComponent(fields[j].name) + '=' + encodeURIComponent(fields[j].value));
					}
				}
			}
			for (j = 0; j < unitTags.length; j++) {
				bodyParts.push('unit_tags[]=' + encodeURIComponent(unitTags[j]));
			}
			try {
				xhr.open('POST', url, true);
				xhr.timeout = check ? 4000 : 10000;
				xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
				xhr.onreadystatechange = function () {
					if (xhr.readyState === 4) {
						finish(xhr.status >= 200 && xhr.status < 300);
					}
				};
				xhr.onerror = xhr.onabort = xhr.ontimeout = function () {
					finish(false);
				};
				xhr.send(bodyParts.join('&'));
			} catch (error) {
				finish(false);
			}
		}

		send(false);
	}

	function refreshForms(targetForms, callback, check) {
		var filtered = [];
		var lockedTags = [];
		var waiting = false;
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
					waiting = true;
					refreshWaiters[unitTag].push(callback);
				}
				continue;
			}
			if (!check && isReady(targetForms[i]) && !challengeNeedsRefresh(targetForms[i]) && lastRefreshAt[unitTag] && (now - lastRefreshAt[unitTag]) < refreshCooldownMs) {
				continue;
			}
			refreshLocks[unitTag] = true;
			filtered.push(targetForms[i]);
			lockedTags.push(unitTag);
		}

		if (!filtered.length) {
			if (callback && !waiting) {
				callback();
			}
			return;
		}

		while (filtered.length > 20) {
			queue.push({ forms: filtered.splice(0, 20), tags: lockedTags.splice(0, 20) });
		}
		queue.push({ forms: filtered, tags: lockedTags, callback: callback || null, check: check });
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
				unitTag = item.tags[i];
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
		}, item.check, item.tags);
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
		if (controls.__bascf7Protocol === 3 || controls.__bascf7Protocol === 4) {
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
		if (!targetForm || !getControls(targetForm)) {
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
		var path = String(url || '').split('#')[0].replace(/%2f/ig, '/');
		return /\/contact-form-7\/[^?#&]+\/feedback\/?(?:[?&]|$)/.test(path);
	}

	function patchFormData() {
		var NativeFormData;
		if ('onformdata' in document.createElement('form') || typeof window.FormData !== 'function' || window.FormData.__bascf7Patched) {
			return;
		}
		NativeFormData = window.FormData;
		window.FormData = function (form) {
			var instance = arguments.length > 1 ? new NativeFormData(form, arguments[1]) :
				(arguments.length ? new NativeFormData(form) : new NativeFormData());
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
				injectChallengeIntoFormData(options.body, null);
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

	function fieldDisabled(field) {
		return field.disabled || (typeof field.matches === 'function' && field.matches(':disabled'));
	}

	function submitButton(field, form) {
		return field && field.form === form && /^(submit|image)$/.test(field.type) && !fieldDisabled(field);
	}

	function isIntegrationField(form, field) {
		if (!hasClass(form, 'wpcf7-form') || !/^input$/i.test(field.tagName) || field.type !== 'hidden') {
			return false;
		}
		var name = field.name;
		if (name === '_wpcf7_recaptcha_response' || name === '_wpcf7_turnstile_response') {
			return true;
		}
		return /^_[a-zA-Z0-9][a-zA-Z0-9_-]{0,126}$/.test(name) && field.getAttribute('data-bascf7-async-field') === name &&
			!/^_bascf7(?:_|$)/i.test(name) && !/^_f[a-f0-9]{20}$/i.test(name) &&
			['_wpcf7', '_wpcf7_version', '_wpcf7_locale', '_wpcf7_unit_tag', '_wpcf7_container_post',
				'_wpcf7_posted_data_hash', '_wpcf7nonce', '_wpcf7_is_ajax_call', '_wp_http_referer', '_wpnonce'].indexOf(name) === -1;
	}

	function formElements(form) {
		var descriptor = Object.getOwnPropertyDescriptor(window.HTMLFormElement.prototype, 'elements');
		return descriptor && descriptor.get ? descriptor.get.call(form) : form.elements;
	}

	function associatedControl(field) {
		return field && field.tagName && field.tagName.indexOf('-') !== -1;
	}

	function associatedValue(field) {
		try {
			var value = field.value;
			return typeof value === 'string' || typeof value === 'boolean' || (typeof value === 'number' && isFinite(value)) ? value : null;
		} catch (error) {
			return null;
		}
	}

	function associatedEventForm(field) {
		while (field && field.nodeType === 1) {
			if (associatedControl(field)) {
				var form = field.hasAttribute('form') ? document.getElementById(field.getAttribute('form')) : closestForm(field);
				if (form && /^form$/i.test(form.tagName) && Array.prototype.indexOf.call(formElements(form), field) !== -1) {
					return { form: form, field: field };
				}
			}
			if (/^form$/i.test(field.tagName)) {
				break;
			}
			field = field.parentNode;
		}
		return null;
	}

	function associatedStateKnown(field) {
		var revision = field.getAttribute('data-bascf7-revision');
		return (revision !== null && revision !== '') ||
			(field.getAttribute('data-bascf7-state') === 'value' && associatedValue(field) !== null);
	}

	function formSnapshot(form, controls, submitter) {
		var values = [];
		var fields = controlFields(controls);
		var names = (controls.__bascf7StaleNames || []).slice();
		var elements = formElements(form);
		var field;
		var i;
		var j;
		var attrs = ['action', 'method', 'enctype', 'target', 'novalidate'];
		for (i = 0; i < fields.length; i++) {
			names.push(fields[i].name);
		}
		for (i = 0; i < attrs.length; i++) {
			values.push(form.getAttribute(attrs[i]));
		}
		for (i = 0; i < elements.length; i++) {
			field = elements[i];
			if (controls.contains(field) || (field.type === 'hidden' && names.indexOf(field.name) !== -1)) {
				continue;
			}
			if (isIntegrationField(form, field)) {
				continue;
			}
			if (associatedControl(field)) {
				values.push(field, field.getAttribute('name'), !!fieldDisabled(field), field.getAttribute('value'),
					field.getAttribute('data-bascf7-revision'), field.getAttribute('data-bascf7-state'), associatedValue(field));
				continue;
			}
			if (!/^(input|select|textarea|button)$/i.test(field.tagName)) {
				continue;
			}
			values.push(field, field.name, field.type, !!fieldDisabled(field), field.checked, field.value);
			if (field.type === 'file' && field.files) {
				values.push(field.files.length);
				for (j = 0; j < field.files.length; j++) {
					values.push(field.files[j]);
				}
			} else if (field.options) {
				values.push(field.options.length);
				for (j = 0; j < field.options.length; j++) {
					values.push(field.options[j].value, field.options[j].selected, !!fieldDisabled(field.options[j]));
				}
			}
		}
		if (submitter) {
			values.push(submitter.form, submitter.type, submitter.name, submitter.value, !!fieldDisabled(submitter));
			for (i = 0; i < attrs.length; i++) {
				values.push(submitter.getAttribute('form' + attrs[i]));
			}
		}
		return values;
	}

	function sameAttempt(form, controls, attempt) {
		if (attempt.submitter && !submitButton(attempt.submitter, form)) {
			return false;
		}
		if (getUnitTag(form) !== attempt.tag) {
			return false;
		}
		return sameValues(formSnapshot(form, controls, attempt.submitter), attempt.values);
	}

	function cancelPending(form, controls, notice) {
		if (!controls || !controls.__bascf7RetryPending) {
			return;
		}
		controls.__bascf7RetryPending = null;
		if (notice) {
			refreshNotice(form, true, true);
		}
	}

	function nativeSubmit(form, attempt) {
		var button = attempt.submitter;
		var proto = window.HTMLFormElement.prototype;
		var attrs = ['action', 'method', 'enctype', 'target'];
		var previous = {};
		var temporary = [];
		var i;
		function addValue(name, value) {
			var input = document.createElement('input');
			input.type = 'hidden';
			input.name = name;
			input.value = value;
			form.appendChild(input);
			temporary.push(input);
		}
		try {
			if (button) {
				for (i = 0; i < attrs.length; i++) {
					if (button.hasAttribute('form' + attrs[i])) {
						previous[attrs[i]] = form.getAttribute(attrs[i]);
						form.setAttribute(attrs[i], button.getAttribute('form' + attrs[i]));
					}
				}
				if (button.type === 'image') {
					var prefix = button.name ? button.name + '.' : '';
					addValue(prefix + 'x', attempt.x);
					addValue(prefix + 'y', attempt.y);
				} else if (button.name) {
					addValue(button.name, button.value);
				}
			}
			proto.submit.call(form);
		} finally {
			for (i = 0; i < temporary.length; i++) {
				if (temporary[i].parentNode === form) {
					form.removeChild(temporary[i]);
				}
			}
			for (i in previous) {
				if (previous[i] === null) {
					form.removeAttribute(i);
				} else {
					form.setAttribute(i, previous[i]);
				}
			}
		}
	}

	function retrySubmit(form, attempt) {
		var proto = window.HTMLFormElement.prototype;
		var button = attempt.submitter;
		var event;
		var legacy = hasClass(form, 'wpcf7-form') && 'clk' in form && window.jQuery && window.jQuery.fn &&
			typeof window.jQuery.fn.ajaxForm === 'function';
		var previous;
		if (legacy) {
			previous = [form.clk, form.clk_x, form.clk_y];
			form.clk = button;
			form.clk_x = attempt.x;
			form.clk_y = attempt.y;
		}
		try {
			if (typeof proto.requestSubmit === 'function' && (!button || button.type !== 'image')) {
				if (button) {
					proto.requestSubmit.call(form, button);
				} else {
					proto.requestSubmit.call(form);
				}
				return;
			}
			if (!form.hasAttribute('novalidate') && (!button || !button.hasAttribute('formnovalidate'))) {
				if (typeof proto.reportValidity === 'function' && !proto.reportValidity.call(form)) {
					return;
				}
				if (typeof proto.reportValidity !== 'function' && typeof proto.checkValidity === 'function' && !proto.checkValidity.call(form)) {
					return;
				}
			}
			if (typeof window.SubmitEvent === 'function') {
				try {
					event = new window.SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: button });
				} catch (error) {
					event = null;
				}
			}
			if (!event) {
				event = document.createEvent('Event');
				event.initEvent('submit', true, true);
				event.submitter = button;
			}
			if (form.dispatchEvent(event)) {
				nativeSubmit(form, attempt);
			}
		} finally {
			if (legacy) {
				form.clk = previous[0];
				form.clk_x = previous[1];
				form.clk_y = previous[2];
			}
		}
	}

	function resumeSubmit(form, controls, attempt) {
		var delay;
		if (controls.__bascf7RetryPending !== attempt) {
			return;
		}
		if (!document.documentElement.contains(form) || getControls(form) !== controls) {
			cancelPending(form, controls, false);
			return;
		}
		if (!sameAttempt(form, controls, attempt) || (form.wpcf7 && form.wpcf7.status === 'submitting')) {
			cancelPending(form, controls, true);
			return;
		}
		if (refreshLocks[getUnitTag(form)]) {
			refreshForms([form], function () {
				resumeSubmit(form, controls, attempt);
			});
			return;
		}
		if (!isReady(form) || controls.__bascf7RefreshFailed || challengeNeedsRefresh(form, true)) {
			cancelPending(form, controls, false);
			refreshNotice(form, true);
			return;
		}
		delay = submitDelay(form);
		if (delay > 0) {
			window.setTimeout(function () {
				resumeSubmit(form, controls, attempt);
			}, delay);
			return;
		}

		ensureFormState(form);
		if (controls.__bascf7Protocol === 4 && !sameValues(controls.__bascf7StaticValues, staticControlSnapshot(controls))) {
			if (attempt.staticRetry) {
				cancelPending(form, controls, false);
				restoreReadyIfFresh(form);
				refreshNotice(form, true);
				return;
			}
			attempt.staticRetry = true;
			markLoading(form);
			refreshForms([form], function () {
				resumeSubmit(form, controls, attempt);
			}, true);
			return;
		}

		controls.__bascf7RetryPending = null;
		controls.__bascf7Resuming = true;
		try {
			retrySubmit(form, attempt);
		} catch (error) {
			refreshNotice(form, true);
		} finally {
			controls.__bascf7Resuming = false;
		}
	}

	function bindSubmitGuard() {
		document.addEventListener('click', function (event) {
			var button = event.target;
			while (button && button.nodeType === 1 && !/^(input|button)$/i.test(button.tagName)) {
				button = button.parentNode;
			}
			var form = button && button.form;
			var controls = form && getControls(form);
			if (!controls || !submitButton(button, form)) {
				return;
			}
			var click = {
				button: button,
				x: Math.max(0, Math.floor(event.offsetX || 0)),
				y: Math.max(0, Math.floor(event.offsetY || 0))
			};
			controls.__bascf7Click = click;
			window.setTimeout(function () {
				if (controls.__bascf7Click === click) {
					controls.__bascf7Click = null;
				}
			}, 0);
		}, true);

		document.addEventListener('submit', function (event) {
			var form = event.target;
			var controls = getControls(form);
			var click;
			var submitter;
			var attempt;
			var refresh;
			var check;
			if (!controls) {
				return;
			}
			if (event.defaultPrevented) {
				cancelPending(form, controls, false);
				if (hasClass(form, 'wpcf7-form')) {
					event.stopImmediatePropagation();
				}
				return;
			}
			if (controls.__bascf7Resuming || (form.wpcf7 && form.wpcf7.status === 'submitting')) {
				return;
			}
			click = controls.__bascf7Click;
			submitter = event.submitter || (event.submitter === undefined && click ? click.button : null);
			if (submitter && !submitButton(submitter, form)) {
				event.preventDefault();
				event.stopImmediatePropagation();
				cancelPending(form, controls, true);
				refreshNotice(form, true, true);
				return;
			}
			if (controls.__bascf7RetryPending) {
				if (controls.__bascf7RetryPending.submitter === submitter && sameAttempt(form, controls, controls.__bascf7RetryPending)) {
					event.preventDefault();
					event.stopImmediatePropagation();
					return;
				}
				cancelPending(form, controls, false);
			}
			ensureFormState(form);
			refreshNotice(form, false);
			refresh = !isReady(form) || controls.__bascf7RefreshFailed || challengeNeedsRefresh(form);
			check = !refresh && controls.__bascf7Protocol === 4;
			if (!refresh && !check && !submitDelay(form)) {
				return;
			}
			event.preventDefault();
			event.stopImmediatePropagation();
			attempt = {
				submitter: submitter,
				tag: getUnitTag(form),
				values: formSnapshot(form, controls, submitter),
				staticRetry: false,
				x: click && click.button === submitter ? click.x : 0,
				y: click && click.button === submitter ? click.y : 0
			};
			controls.__bascf7RetryPending = attempt;
			if (refresh || check) {
				markLoading(form);
				refreshForms([form], function () {
					resumeSubmit(form, controls, attempt);
				}, check);
			} else {
				resumeSubmit(form, controls, attempt);
			}
		}, true);

		function cancelEdited(event) {
			var associated = associatedEventForm(event.target);
			var form = associated ? associated.form : event.target.form || closestForm(event.target);
			var controls = getControls(form);
			if (controls && !controls.contains(event.target) && controls.__bascf7RetryPending &&
				((associated && !associatedStateKnown(associated.field)) || !sameAttempt(form, controls, controls.__bascf7RetryPending))) {
				cancelPending(form, controls, true);
			}
		}
		document.addEventListener('input', cancelEdited, true);
		document.addEventListener('change', cancelEdited, true);
		document.addEventListener('reset', function (event) {
			cancelPending(event.target, getControls(event.target), true);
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
		var events = (BASCF7.refreshEvents || []).slice();
		var i;
		if (events.indexOf('wpcf7aborted') === -1) {
			events.push('wpcf7aborted');
		}
		function refreshAfterSubmit(event) {
			var controls = getControls(event.target);
			var form = closestForm(controls);
			if (!form) {
				return;
			}
			cancelPending(form, controls, false);
			if (event.type !== 'wpcf7invalid') {
				controls.__bascf7Spent = true;
				markLoading(form);
			}
			refreshOne(form, true);
		}
		for (i = 0; i < events.length; i++) {
			document.addEventListener(events[i], refreshAfterSubmit, false);
		}
		document.addEventListener('reset', function (event) {
			if (hasClass(event.target, 'wpcf7-form') && (!window.wpcf7 || typeof window.wpcf7.submit !== 'function')) {
				refreshAfterSubmit(event);
			}
		}, true);
		document.addEventListener('wpcf7submit', function (event) {
			if (event.detail && event.detail.status === 'aborted') {
				refreshAfterSubmit(event);
			}
		}, false);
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
				if (document.documentElement.contains(forms[i]) && getControls(forms[i]) && !isReady(forms[i]) && !getControls(forms[i]).__bascf7RefreshFailed) {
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
		document.addEventListener('visibilitychange', function () {
			if (!document.hidden) {
				refreshAgedForms();
			}
		});
		window.addEventListener('pagehide', function () {
			for (var i = 0; i < forms.length; i++) {
				cancelPending(forms[i], getControls(forms[i]), false);
			}
		});
		window.addEventListener('pageshow', function (event) {
			var i;
			var controls;
			if (event.persisted) {
				collectForms(document);
				for (i = 0; i < forms.length; i++) {
					controls = getControls(forms[i]);
					if (controls) {
						cancelPending(forms[i], controls, false);
						controls.__bascf7Spent = true;
						markLoading(forms[i]);
					}
				}
				refreshForms(forms);
			} else {
				refreshAgedForms();
			}
		});
		document.addEventListener('focusin', function (event) {
			var form = closestForm(event.target);
			if (form && getControls(form) && challengeNeedsRefresh(form)) {
				refreshForms([form]);
			}
		});
		bindDomWatcher();
		patchFormData();
		patchFetch();
		patchXhr();
	});
})();
