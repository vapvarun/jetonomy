/**
 * Jetonomy — Setup wizard.
 *
 * Wizard run from the standalone setup page: the steps the page renders (basics, first space; a host can remove
 * either with the jetonomy_setup_steps filter) and a closing Done step. Steps are found in page order. Reads ajax URL,
 * nonce, site URL and the one label-dependent string from
 * window.jetonomySetup; the rest are translated with wp.i18n.
 */
(function () {
	'use strict';

	var cfg = window.jetonomySetup || {};
	var ajaxUrl = cfg.ajaxUrl;
	var nonce = cfg.nonce;
	var siteUrl = cfg.siteUrl;
	var i18n = cfg.i18n || {};
	var __ = wp.i18n.__;

	if (!ajaxUrl || !nonce || !siteUrl) { return; }

	var communityUrl = siteUrl + 'community/';

	var steps = document.querySelectorAll('.jt-step');
	var stepDots = document.querySelectorAll('.jt-setup-step-dot');
	var connectors = document.querySelectorAll('.jt-setup-step-connector');
	var lastStep = steps.length;

	function showStep(n) {
		steps.forEach(function (el, i) {
			el.classList.toggle('jt-step--active', i + 1 === n);
		});
		stepDots.forEach(function (dot, i) {
			var num = i + 1;
			dot.classList.toggle('jt-setup-step-dot--active', num === n);
			dot.classList.toggle('jt-setup-step-dot--done', num < n);
		});
		connectors.forEach(function (conn, i) {
			conn.classList.toggle('jt-setup-step-connector--done', n > i + 1);
		});
		window.scrollTo({ top: 0, behavior: 'smooth' });
	}

	function showError(id, msg) {
		var el = document.getElementById(id);
		if (el) { el.textContent = msg; el.style.display = 'block'; }
	}

	function hideError(id) {
		var el = document.getElementById(id);
		if (el) { el.style.display = 'none'; }
	}

	function setLoading(btn, loading) {
		btn.classList.toggle('jt-btn--loading', loading);
		btn.disabled = loading;
	}

	function sanitizeSlug(raw) {
		return raw.replace(/[^a-z0-9-]/gi, '-').replace(/-+/g, '-').replace(/^-|-$/g, '').toLowerCase() || 'community';
	}

	var slugInput = document.getElementById('jt-base-slug');
	var urlSlugEl = document.getElementById('jt-url-slug');
	var visitBtn = document.getElementById('jt-visit-community');

	if (slugInput) {
		slugInput.addEventListener('input', function () {
			var slug = sanitizeSlug(this.value);
			communityUrl = siteUrl + slug + '/';
			if (urlSlugEl) {
				urlSlugEl.textContent = slug;
			}
		});
	}

	var next1 = document.getElementById('jt-next-1');
	var hasSpaceStep = !!document.getElementById('jt-step-2');

	function typeValue() {
		var typeEl = document.querySelector('input[name="jt-default-type"]:checked');
		return typeEl ? typeEl.value : '';
	}

	if (next1) {
		next1.addEventListener('click', function () {
			hideError('jt-error-1');
			var slug = slugInput ? sanitizeSlug(slugInput.value) : '';
			if (!slug) {
				showError('jt-error-1', __( 'Please enter a community URL slug.', 'jetonomy' ));
				return;
			}
			if (hasSpaceStep) {
				showStep(2);
				return;
			}
			// No first-space step (a host removed it): save the basics and finish.
			doAjax('jetonomy_setup_save', { base_slug: slug, default_space_type: typeValue() || 'forum' }, next1, 'jt-error-1', function () {
				communityUrl = siteUrl + slug + '/';
				if (visitBtn) { visitBtn.href = communityUrl; }
				showStep(lastStep);
			});
		});
	}

	var back2 = document.getElementById('jt-back-2');
	if (back2) {
		back2.addEventListener('click', function () { showStep(1); });
	}

	function doAjax(action, data, btn, errorId, onSuccess) {
		setLoading(btn, true);
		hideError(errorId);

		var params = new URLSearchParams();
		params.append('action', action);
		params.append('nonce', nonce);
		Object.keys(data).forEach(function (k) { params.append(k, data[k]); });

		fetch(ajaxUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: params.toString()
		}).then(function (r) { return r.json(); }).then(function (res) {
			setLoading(btn, false);
			if (res.success) {
				onSuccess(res.data);
			} else {
				var msg = (res.data && typeof res.data === 'object' && res.data.message)
					? String(res.data.message)
					: __( 'Something went wrong. Please try again.', 'jetonomy' );
				// The community already has its own content: ask once, then send force.
				if (res.data && 'jetonomy_demo_real_content' === res.data.code && !data.force && window.confirm(msg)) {
					doAjax(action, Object.assign({}, data, { force: 1 }), btn, errorId, onSuccess);
					return;
				}
				showError(errorId, msg);
			}
		}).catch(function () {
			setLoading(btn, false);
			showError(errorId, __( 'Network error. Please try again.', 'jetonomy' ));
		});
	}

	var next2 = document.getElementById('jt-next-2');
	if (next2) {
		next2.addEventListener('click', function () {
			var slug = slugInput ? sanitizeSlug(slugInput.value) : '';
			var type = typeValue();
			var catNameEl = document.getElementById('jt-cat-name');
			var spaceNameEl = document.getElementById('jt-space-name');
			var spaceDescEl = document.getElementById('jt-space-desc');
			var catName = catNameEl ? catNameEl.value : __( 'General', 'jetonomy' );
			var spaceName = spaceNameEl ? spaceNameEl.value : __( 'Community Discussion', 'jetonomy' );
			var spaceDesc = spaceDescEl ? spaceDescEl.value : '';

			if (!catName.trim() || !spaceName.trim()) {
				showError('jt-error-2', i18n.fillCategoryAndSpace);
				return;
			}

			// A basics field the page does not show is not sent, so the saved value stays.
			var payload = { category_name: catName, space_name: spaceName, space_description: spaceDesc };
			if (slug) { payload.base_slug = slug; }
			if (type) { payload.default_space_type = type; }
			doAjax('jetonomy_setup_save', payload, next2, 'jt-error-2', function () {
				if (slug) { communityUrl = siteUrl + slug + '/'; }
				if (visitBtn) { visitBtn.href = communityUrl; }
				showStep(lastStep);
			});
		});
	}

	var sampleBtn = document.getElementById('jt-create-sample');
	if (sampleBtn) {
		sampleBtn.addEventListener('click', function () {
			var slug = slugInput ? sanitizeSlug(slugInput.value) : '';
			var type = typeValue();
			var payload = {};
			if (slug) { payload.base_slug = slug; }
			if (type) { payload.default_space_type = type; }

			doAjax('jetonomy_setup_create_sample', payload, sampleBtn, 'jt-error-2', function () {
				if (slug) { communityUrl = siteUrl + slug + '/'; }
				if (visitBtn) { visitBtn.href = communityUrl; }
				showStep(lastStep);
			});
		});
	}
})();
