(function () {
	'use strict';

	var root = document.getElementById('application-show');
	if (!root) return;

	// Strip query string from base URL — phpgw_link() adds click_history etc.
	var apiUrl = root.dataset.apiUrl.split('?')[0];

	// ═══════════════════════════════════════════════════════════════════
	// Shared helpers
	// ═══════════════════════════════════════════════════════════════════

	function lang(key) {
		var el = root.dataset;
		if (el['lang' + key]) return el['lang' + key];
		var camelKey = 'lang' + key.split(/[-_]/).map(function (w) {
			return w.charAt(0).toUpperCase() + w.slice(1);
		}).join('');
		return el[camelKey] || key;
	}

	function esc(str) {
		if (str == null) return '';
		var div = document.createElement('div');
		div.textContent = String(str);
		return div.innerHTML;
	}

	function escNl(str) {
		return esc(str).replace(/\n/g, '<br>');
	}

	function fmtDate(str) {
		if (!str) return '';
		var d = new Date(str);
		if (isNaN(d)) return esc(str);
		return d.toLocaleDateString('nb-NO', {
			day: '2-digit', month: '2-digit', year: 'numeric',
			hour: '2-digit', minute: '2-digit'
		});
	}

	// Shared inline SVG icon set (Designsystemet-style line icons).
	var ICONS = {
		chevron: '<svg class="app-show__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>',
		reply: '<svg class="app-show__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 17 4 12l5-5"/><path d="M20 18v-2a4 4 0 0 0-4-4H4"/></svg>',
		send: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.5 9.5 21 3m0 0-6.5 18-4-8-8-4L21 3Z"/></svg>',
		message: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.38 8.38 0 0 1-9 8.3 9.6 9.6 0 0 1-3.5-.7L3 21l1.9-4.5A8.38 8.38 0 0 1 12 3a8.5 8.5 0 0 1 9 8.5Z"/></svg>',
		note: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3v4a1 1 0 0 0 1 1h4"/><path d="M17 21H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7l5 5v11a2 2 0 0 1-2 2Z"/><path d="M9 13h6M9 17h4"/></svg>',
		userCheck: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="m16 11 2 2 4-4"/></svg>',
		eye: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>',
		checkCircle: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21.8 10A9.5 9.5 0 1 1 14 3.5"/><path d="m9 11 3 3 9-9"/></svg>',
		xCircle: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9.5"/><path d="m15 9-6 6M9 9l6 6"/></svg>',
		swap: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m17 2 4 4-4 4"/><path d="M3 11V9a4 4 0 0 1 4-4h14M7 22l-4-4 4-4"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>',
		pdf: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3v4a1 1 0 0 0 1 1h4"/><path d="M19 9v9a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7Z"/><path d="M9 17v-4h1.5a1.5 1.5 0 0 1 0 3H9"/></svg>',
		edit: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/></svg>',
		back: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>',
		contact: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2.2"/><path d="M5.5 16a3.5 3.5 0 0 1 7 0M15 9h4M15 13h4"/></svg>',
		building: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 21h16M6 21V5a1 1 0 0 1 1-1h7a1 1 0 0 1 1 1v16M15 9h3a1 1 0 0 1 1 1v11"/><path d="M9 8h2M9 12h2"/></svg>',
		invoice: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 2h9l4 4v14a1 1 0 0 1-1.4.9L15 20l-2.5 1.6L10 20l-2.5 1.6L5 20l-1.6.9A1 1 0 0 1 2 20V4"/><path d="M9 8h6M9 12h6M9 16h4"/></svg>',
		text: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h10"/></svg>',
		target: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1.5"/></svg>',
		people: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13A4 4 0 0 1 16 11"/></svg>',
		cart: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="20" r="1.3"/><circle cx="18" cy="20" r="1.3"/><path d="M2 3h2.2l2.3 12.4a1 1 0 0 0 1 .8h8.7a1 1 0 0 0 1-.78L21 7H6"/></svg>',
		calendar: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>',
		repeat: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m17 2 4 4-4 4"/><path d="M3 11V9a4 4 0 0 1 4-4h14M7 22l-4-4 4-4"/><path d="M21 13v2a4 4 0 0 1-4 4H3"/></svg>',
		doc: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3v4a1 1 0 0 0 1 1h4"/><path d="M17 21H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7l5 5v11a2 2 0 0 1-2 2Z"/></svg>',
		link: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7 0l3-3a5 5 0 0 0-7-7l-1 1"/><path d="M14 11a5 5 0 0 0-7 0l-3 3a5 5 0 0 0 7 7l1-1"/></svg>'
	};

	// Designsystemet Spinner (SVG markup; sized via data-size).
	function spinner(size) {
		return '<svg class="booking-spinner ds-spinner" data-size="' + (size || 'md') + '" viewBox="0 0 50 50" role="img" aria-label="' + esc(lang('loading')) + '">' +
					'<circle class="booking-spinner__background ds-spinner__background" cx="25" cy="25" r="20" fill="none" stroke-width="5"></circle>' +
					'<circle class="booking-spinner__circle ds-spinner__circle" cx="25" cy="25" r="20" fill="none" stroke-width="5"></circle>' +
			'</svg>';
	}

	// bb_application.status is uppercase, the lang keys are lowercase — fold the
	// case before looking up. lang() echoes the key back on a miss, so fall back
	// to the raw value rather than render a lowercased status.
	function statusTag(status) {
		var colorMap = {
			'new': 'info', 'pending': 'warning',
			'accepted': 'success', 'rejected': 'danger'
		};
		var key = (status || '').toLowerCase();
		var color = colorMap[key] || 'neutral';
		var label = key ? lang(key) : '';
		if (!label || label === key) label = status || '';
		return '<span class="booking-tag ds-tag" data-color="' + color + '">' + esc(label) + '</span>';
	}

	// Stored enum values (article unit, association type, document category) are
	// their own lang keys — see class.uiarticle_mapping.inc.php:250, which looks up
	// lang($article['unit']) the same way. lang() echoes the key back on a miss, so
	// an unrecognised value keeps rendering exactly as it does today.
	// Callers must only use this for DISPLAY: the association type is also written
	// into data-assoc-type and POSTed back as an identifier, which must stay raw.
	// The two lang() implementations miss differently: the client echoes the key
	// back, while the PHP lang() that fills the attribute returns '!key'. Treat
	// both as a miss, or an uninstalled key renders as "!m2" instead of "m2".
	function enumLabel(value) {
		if (!value) return '';
		var label = lang(value);
		if (!label || label === value || label.charAt(0) === '!') return value;
		return label;
	}

	function isAssocActive(a) {
		return a.active === 1 || a.active === '1';
	}

	// Ids are only unique per type, so an element is identified by both.
	function assocRef(a) {
		return a.type + ':' + a.id;
	}

	// Same target as the legacy associations list (class.uiapplication.inc.php).
	function assocEditUrl(a) {
		return '/?menuaction=booking.ui' + encodeURIComponent(a.type) + '.edit&id=' + encodeURIComponent(a.id);
	}

	// "2026-10-22T09:00:00+02:00" or "2026-10-22 09:00:00" → "2026-10-22 09:00".
	// The dates API sends ISO 8601, associations and the recurring preview raw
	// PG timestamps; both are local time.
	function minuteKey(s) {
		return String(s || '').substring(0, 16).replace('T', ' ');
	}

	// An element's own time when it differs from the slot (date row or
	// occurrence) it is placed on, e.g. after its time was changed: "12:00–13:30",
	// with the date in front when the day differs too. Empty when it matches.
	function assocTimeText(a, slot) {
		if (!slot || !a.from_ || !a.to_) return '';
		var from = minuteKey(a.from_), to = minuteKey(a.to_);
		if (from === minuteKey(slot.from_) && to === minuteKey(slot.to_)) return '';
		var day = from.substring(0, 10) === minuteKey(slot.from_).substring(0, 10)
			? '' : from.substring(0, 10).split('-').reverse().slice(0, 2).join('.') + ' ';
		return day + from.substring(11) + '–' + to.substring(11);
	}

	// What a slot collides with, from collision details ({type, name}):
	// "allocation (Bølleball forening), event (…)".
	function conflictText(details) {
		return (details || []).map(function (c) {
			return c.type + (c.name ? ' (' + c.name + ')' : '');
		}).join(', ');
	}

	// ── Applications holding a date row's time (display only) ──────────
	// The dates API sends, per row, what else holds the requested time by the
	// rule a citizen's timeslot submit refuses on: other submitted applications
	// (competing_applications), other sessions' cart lines (cart_holds), and
	// whether the row's own application holds it (holds_slot).

	// "2027-01-02 15:00:00" (raw PG timestamp) → "02.01.2027, 15:00 – 03.01.2027, 12:00"
	function holdPeriodText(h) {
		function stamp(s) { return fmtDate(String(s || '').substring(0, 19).replace(' ', 'T')); }
		return stamp(h.from_) + ' – ' + stamp(h.to_);
	}

	// The badge of a row with nothing of its own on it and no foreign collision.
	// A bare «Ledig» only when nothing else holds the time either.
	function freeTagHtml(d) {
		var competing = d.competing_applications || [];
		var carts = d.cart_holds || [];
		if (!competing.length && !carts.length) {
			return '<span class="booking-tag ds-tag" data-color="success">' + esc(lang('noCollision')) + '</span>';
		}
		var ids = {};
		competing.forEach(function (c) { ids[c.id] = true; });
		var count = Object.keys(ids).length;
		var text = count === 1 ? lang('slotFreeOneOtherApplication')
			: count > 1 ? lang('slotFreeOtherApplications').replace('%1', count)
			: lang('slotFreeInCart');
		return '<span class="booking-tag ds-tag" data-color="warning">' + esc(text) + '</span>';
	}

	// Who else holds the row's time, and why: each competing application with
	// a link, its applicant, status and time; each cart line with its time.
	function holdsListHtml(d) {
		var items = (d.competing_applications || []).map(function (c) {
			return '<li><a class="booking-link ds-link" href="/booking/view/applications/' + encodeURIComponent(c.id) + '">#' + esc(c.id) + '</a> ' +
				(c.applicant ? esc(c.applicant) + ' ' : '') + statusTag(c.status) +
				' <span class="app-show__holds-time">' + esc(holdPeriodText(c)) + '</span></li>';
		}).concat((d.cart_holds || []).map(function (h) {
			return '<li>' + esc(lang('slotInCart')) +
				' <span class="app-show__holds-time">' + esc(holdPeriodText(h)) + '</span></li>';
		}));
		if (!items.length) return '';
		return '<div class="app-show__holds"><span class="app-show__holds-title">' + esc(lang('slotHeldBy')) + '</span><ul>' + items.join('') + '</ul></div>';
	}

	// Status cell: each linked element (allocation/booking/event) as a tag linking
	// to its edit page, one line per element. Its time when it differs from the
	// slot it sits on (assocTimeText), the cost only when there is one, and
	// "Inaktiv" only for a deactivated element. The link sits inside the tag: an
	// <a class="ds-tag"> loses the tag background to the unlayered a-rule in
	// pure-min.css.
	function assocTagsHtml(elements, slot) {
		return elements.map(function (a) {
			var html = '<div class="app-show__tags-row">' +
				'<span class="booking-tag ds-tag" data-color="neutral"><a class="booking-link ds-link" href="' + esc(assocEditUrl(a)) + '">' + esc(enumLabel(a.type)) + ' #' + esc(a.id) + '</a></span>';
			var time = assocTimeText(a, slot);
			if (time) {
				html += '<span class="booking-tag ds-tag" data-color="neutral">' + esc(time) + '</span>';
			}
			if (a.cost != null && a.cost !== '' && Number(a.cost) !== 0) {
				html += '<span class="booking-tag ds-tag" data-color="neutral">' + esc(lang('cost')) + ': ' + Number(a.cost).toFixed(2) + '</span>';
			}
			if (!isAssocActive(a)) {
				html += '<span class="booking-tag ds-tag" data-color="warning">' + esc(lang('inactive')) + '</span>';
			}
			var req = changeRequests[assocRef(a)];
			if (req) {
				html += '<span class="booking-tag ds-tag" data-color="warning">' + esc(lang('changeRequestedTime')) + ': ' + esc(changeTimeText(req)) + '</span>';
				if (req.stale) {
					html += '<span class="booking-tag ds-tag" data-color="neutral">' + esc(changeLang('changeRequestStale', req)) + '</span>';
				}
			}
			return html + '</div>';
		}).join('');
	}

	// The applicant's open requests for a new time on an element
	// (bb_application_change_request), by assocRef. Set from /change-requests
	// before the page renders.
	var changeRequests = {};

	// A change request text that names the element: an allocation has its own
	// (the event's say "Arrangementet").
	function changeLang(key, req) {
		return lang(req.element_type === 'allocation' ? key + 'Allocation' : key);
	}

	// The requested time: "18:00–20:00", with the date in front when it is
	// another day than the element's time when asked.
	function changeTimeText(req) {
		var from = minuteKey(req.new_from_), to = minuteKey(req.new_to_);
		var day = from.substring(0, 10) === minuteKey(req.old_from_).substring(0, 10)
			? '' : from.substring(0, 10).split('-').reverse().slice(0, 2).join('.') + ' ';
		return day + from.substring(11) + '–' + to.substring(11);
	}

	// This application's own elements, set in render(): what the case officer can
	// reply on in the comment modal (ref #1392).
	var commentElements = [];

	// "2026-12-04 17:00:00" (local, no offset) → "Fre 04.12 17:00". Built from the
	// parts, never through Date's string parsing, so no time zone shifts it.
	function elementDayTime(s) {
		var key = minuteKey(s);
		if (!key) return '';
		var weekday = new Date(+key.substring(0, 4), +key.substring(5, 7) - 1, +key.substring(8, 10))
			.toLocaleDateString('nb-NO', { weekday: 'short' }).replace('.', '');
		return weekday.charAt(0).toUpperCase() + weekday.slice(1) + ' ' +
			key.substring(8, 10) + '.' + key.substring(5, 7) + ' ' + key.substring(11);
	}

	// "Fre 04.12 17:00–20:00"; the end carries its own date when it is on another day.
	function elementTimeText(from_, to_) {
		var to = minuteKey(to_);
		var sameDay = to.substring(0, 10) === minuteKey(from_).substring(0, 10);
		return elementDayTime(from_) + '–' + (sameDay ? to.substring(11) : elementDayTime(to_));
	}

	// The element a comment is about, worded as the applicant sees it on Min side:
	// time and resources, "Inaktiv" once deactivated, a note when it no longer exists.
	function commentElementTag(element) {
		if (!element.exists) {
			return '<span class="booking-tag ds-tag" data-color="neutral">' + esc(lang('commentTimeRemoved')) + '</span>';
		}
		var text = elementTimeText(element.from_, element.to_);
		if (element.resource_names) text += ' · ' + element.resource_names;
		if (!element.active) text += ' · ' + lang('inactive');
		return '<span class="booking-tag ds-tag" data-color="info">' + esc(text) + '</span>';
	}

	// Handling cell for a row's elements, built like the create split (createSplitHtml):
	// "Endre" plus a caret menu holding the delete/activate item the delegated
	// handlers in renderDetails act on. Only the case officer gets that menu; anyone
	// else gets the plain edit button. Several elements share one menu button with
	// an entry per element. The menu carries data-booking-role="dropdown" so the
	// toolbar's placePopover anchors it under its button: a bare ds-dropdown sits
	// at the top of the document, out of view once the page is scrolled. Popover
	// ids only need to be unique on the page, and a counter stays unique when a
	// date row is re-rendered in place.
	var assocMenuSeq = 0;
	function assocActionsHtml(elements, isCO) {
		if (!elements.length) return '';
		var menuId = 'assocmenu-' + (++assocMenuSeq);
		// Icons as in the Handlinger menu: this page colours a menu item's icon, not
		// its text, by data-color.
		function toggleItem(a, suffix) {
			var active = isAssocActive(a);
			return '<li><button type="button" class="booking-dropdown__item ds-dropdown__item" data-booking-action="' + (active ? 'delete-association' : 'activate-association') + '"' +
				' data-color="' + (active ? 'danger' : 'success') + '" data-assoc-id="' + esc(a.id) + '" data-assoc-type="' + esc(a.type) + '">' +
				(active ? ICONS.xCircle : ICONS.checkCircle) + '<span>' + esc(lang(active ? 'delete' : 'activate') + suffix) + '</span></button></li>';
		}
		// "Godta endring" and "Avslå endring" for an open change request. Accept is
		// left out when the element's time moved after the request or the element
		// is inactive: the server refuses both, and rejecting is what is left.
		function changeItems(a, suffix) {
			var req = changeRequests[assocRef(a)];
			if (!req) return '';
			var html = '';
			if (!req.stale && req.element_active) {
				html += '<li><button type="button" class="booking-dropdown__item ds-dropdown__item" data-booking-action="change-request" data-change-action="accept"' +
					' data-color="success" data-change-ref="' + esc(assocRef(a)) + '">' + ICONS.checkCircle + '<span>' + esc(lang('acceptChange') + suffix) + '</span></button></li>';
			}
			return html + '<li><button type="button" class="booking-dropdown__item ds-dropdown__item" data-booking-action="change-request" data-change-action="reject"' +
				' data-color="danger" data-change-ref="' + esc(assocRef(a)) + '">' + ICONS.xCircle + '<span>' + esc(lang('rejectChange') + suffix) + '</span></button></li>';
		}
		function menu(listsHtml) {
			return '<div class="booking-dropdown ds-dropdown app-show__menu app-show__split-menu" data-booking-role="dropdown" popover id="' + menuId + '">' + listsHtml + '</div>';
		}
		if (elements.length === 1) {
			var a = elements[0];
			var edit = '<a class="booking-button ds-button" data-variant="secondary" data-color="accent" data-size="sm" href="' + esc(assocEditUrl(a)) + '">' + esc(lang('edit')) + '</a>';
			if (!isCO) return edit;
			return '<div class="app-show__split">' + edit +
				'<button type="button" class="booking-button ds-button app-show__split-toggle" data-variant="secondary" data-color="accent" data-size="sm" popovertarget="' + menuId + '" aria-label="' + esc(lang('actions')) + '">' + ICONS.chevron + '</button>' +
				menu('<ul>' + changeItems(a, '') + toggleItem(a, '') + '</ul>') + '</div>';
		}
		var lists = elements.map(function (a) {
			var suffix = ' #' + a.id;
			return '<ul><li><a class="booking-dropdown__item ds-dropdown__item" href="' + esc(assocEditUrl(a)) + '">' + ICONS.edit + '<span>' + esc(lang('edit') + suffix) + '</span></a></li>' +
				(isCO ? changeItems(a, suffix) + toggleItem(a, suffix) : '') + '</ul>';
		});
		return '<button type="button" class="booking-button ds-button app-show__menu-trigger" data-variant="secondary" data-color="accent" data-size="sm" popovertarget="' + menuId + '">' + esc(lang('edit')) + ICONS.chevron + '</button>' +
			menu(lists.join('<hr class="app-show__menu-sep">'));
	}

	// Elements that neither a date row nor the recurring table shows. placed holds
	// the assocRef of every element already rendered elsewhere on the page, so
	// nothing linked to the application drops out of view.
	function renderOtherAssociations(app, data, placed) {
		var el = document.getElementById('other-associations-section');
		if (!el) return;
		var isCO = app.toolbar && app.toolbar.case_officer_is_current_user;
		var isCombined = app.related_application_count > 1;
		var others = (data.associations || []).filter(function (a) {
			return !placed[assocRef(a)];
		});
		if (!others.length) {
			el.innerHTML = '';
			return;
		}
		var html = '<table class="booking-table ds-table" data-size="sm" data-zebra><thead><tr>';
		if (isCombined) html += '<th>' + lang('application') + '</th>';
		html += '<th>' + lang('from') + '</th><th>' + lang('to') + '</th><th>' + lang('status') + '</th><th>' + lang('handling') + '</th></tr></thead><tbody>';
		others.forEach(function (a) {
			html += '<tr>';
			if (isCombined) html += '<td>#' + esc(a.application_id) + '</td>';
			html += '<td>' + fmtDate(a.from_) + '</td><td>' + fmtDate(a.to_) + '</td><td>' + assocTagsHtml([a]) + '</td><td>' + assocActionsHtml([a], isCO) + '</td></tr>';
		});
		html += '</tbody></table>';
		el.innerHTML = section(lang('otherAssociatedItems'), html, { icon: ICONS.link });
	}

	// A titled card. opts.icon = ICONS key/svg, opts.aside = right-aligned header html.
	function section(title, bodyHtml, opts) {
		opts = opts || {};
		if (opts.hideEmpty && !bodyHtml) return '';
		var iconHtml = opts.icon ? '<span class="app-show__card-icon">' + opts.icon + '</span>' : '';
		var aside = opts.aside ? '<span class="app-show__card-aside">' + opts.aside + '</span>' : '';
		return '<section class="booking-card ds-card app-show__card">' +
			'<div class="app-show__card-head">' +
			'<div class="app-show__card-title">' + iconHtml + '<h2 class="booking-heading ds-heading" data-size="xs">' + esc(title) + '</h2></div>' +
			aside +
			'</div>' +
			(bodyHtml || '<p class="app-show__empty">&mdash;</p>') +
			'</section>';
	}

	// Wrap label/value items (from field()) in a definition grid.
	function defGrid(itemsHtml, cols) {
		if (!itemsHtml) return '';
		return '<dl class="app-show__def' + (cols === 3 ? ' app-show__def--3' : '') + '">' + itemsHtml + '</dl>';
	}

	function field(label, value) {
		if (value == null || value === '') return '';
		return '<div><dt>' + esc(label) + '</dt><dd>' + esc(value) + '</dd></div>';
	}

	function fieldHtml(label, valueHtml, wide) {
		if (!valueHtml) return '';
		return '<div' + (wide ? ' class="app-show__def-wide"' : '') + '><dt>' + esc(label) + '</dt><dd>' + valueHtml + '</dd></div>';
	}

	function showToast(message, type) {
		var toast = document.createElement('div');
		toast.className = 'booking-alert ds-alert app-show__toast';
		toast.setAttribute('data-color', type || 'success');
		toast.setAttribute('role', 'status');
		toast.innerHTML = '<p class="booking-paragraph ds-paragraph">' + esc(message) + '</p>';
		document.body.appendChild(toast);
		setTimeout(function () { toast.remove(); }, 3000);
	}

	function fetchJson(url) {
		return fetch(url, { credentials: 'same-origin' }).then(function (res) {
			if (!res.ok) throw new Error('HTTP ' + res.status);
			return res.json();
		});
	}

	function postJson(url) {
		return fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json' },
			body: '{}'
		}).then(function (res) {
			if (res.status === 401) throw new Error(lang('sessionExpiredLogInAgain'));
			if (!res.ok) throw new Error('HTTP ' + res.status);
			return res.json();
		});
	}

	function postJsonBody(url, data) {
		return fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(data || {})
		}).then(function (res) {
			// An expired session is answered 401. Where the server still redirects to
			// the login page, fetch follows silently — the body is then HTML, not JSON
			if (res.status === 401) throw new Error(lang('sessionExpiredLogInAgain'));
			if ((res.headers.get('content-type') || '').indexOf('application/json') === -1) {
				throw new Error(res.redirected ? lang('sessionExpiredLogInAgain') : 'HTTP ' + res.status);
			}
			return res.json().then(function (json) {
				if (!res.ok) throw new Error(json.error || 'HTTP ' + res.status);
				return json;
			});
		});
	}

	function postJsonToLegacy(url, data) {
		return fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(data)
		}).then(function (res) {
			// An expired session is answered 401, carried in errors so renderConflict shows it
			if (res.status === 401) throw { status: 401, errors: { session: [lang('sessionExpiredLogInAgain')] } };
			return res.json().then(function (json) {
				// Forward the FULL failure body (errors + conflict_details /
				// conflict_links / conflict_count) so callers can show overlaps.
				if (!res.ok) throw Object.assign({ status: res.status, errors: {} }, json);
				return json;
			});
		});
	}

	function buildDateParams(app, date, agegroups, audience) {
		// In a combined cart each date belongs to its own sub-application. Link the
		// created event/allocation/booking to THAT sub-application, not the app whose
		// page we happen to be viewing — otherwise associations are attributed to the
		// wrong application and the per-sub-app accept/reject logic breaks.
		var params = {
			from_: date.from_ || '',
			to_: date.to_ || '',
			cost: '0',
			application_id: date.application_id || app.id,
			reminder: '0'
		};

		var copyFields = [
			'activity_id', 'name', 'organizer', 'homepage', 'description',
			'equipment', 'contact_name', 'contact_email', 'contact_phone',
			'building_id', 'building_name', 'customer_identifier_type',
			'customer_ssn', 'customer_organization_number',
			'customer_organization_id', 'customer_organization_name'
		];
		copyFields.forEach(function (f) {
			params[f] = app[f] != null ? String(app[f]) : '';
		});
		// Prefer the date's own sub-application name when present (combined carts).
		if (date.application_name) {
			params.name = String(date.application_name);
		}

		var male = {}, female = {};
		(agegroups || []).forEach(function (ag) {
			male[ag.id] = ag.male || 0;
			female[ag.id] = ag.female || 0;
		});
		params.male = male;
		params.female = female;

		params.audience = (audience && audience.selected) || [];
		params.resources = (date.resources || []);

		return params;
	}

	// ═══════════════════════════════════════════════════════════════════
	// Data fetching & initialization
	// ═══════════════════════════════════════════════════════════════════

	Promise.all([
		fetchJson(apiUrl),                     // 0: core application
		fetchJson(apiUrl + '/dates'),          // 1: dates with collision
		fetchJson(apiUrl + '/resources'),      // 2: resources
		fetchJson(apiUrl + '/agegroups'),       // 3: agegroups
		fetchJson(apiUrl + '/audience'),        // 4: audience
		fetchJson(apiUrl + '/comments'),        // 5: comments
		fetchJson(apiUrl + '/internal-notes'),  // 6: internal notes
		fetchJson(apiUrl + '/documents'),       // 7: documents
		fetchJson(apiUrl + '/orders'),          // 8: orders
		fetchJson(apiUrl + '/related'),         // 9: related applications
		fetchJson(apiUrl + '/associations'),    // 10: associations
		fetchJson(apiUrl + '/change-requests'), // 11: open change requests
	]).then(function (results) {
		(results[11] || []).forEach(function (req) {
			changeRequests[req.element_type + ':' + req.element_id] = req;
		});
		render({
			application:    results[0],
			dates:          results[1],
			resources:      results[2],
			agegroups:      results[3],
			audience:       results[4],
			comments:       results[5],
			internal_notes: results[6],
			documents:      results[7],
			orders:         results[8],
			related:        results[9],
			associations:   results[10],
		});
	}).catch(function (err) {
		document.getElementById('application-loading').hidden = true;
		var errEl = document.getElementById('application-error');
		errEl.hidden = false;
		document.getElementById('application-error-message').textContent =
			lang('error') + ': ' + err.message;
	});

	// Tab switching
	root.addEventListener('click', function (e) {
		var tab = e.target.closest('[data-booking-role="tab"]');
		if (!tab) return;

		var tabName = tab.dataset.tab;
		root.querySelectorAll('[data-booking-role="tab"]').forEach(function (t) {
			var isActive = t === tab;
			t.classList.toggle('app-show__tab--active', isActive);
			t.setAttribute('aria-selected', isActive ? 'true' : 'false');
		});
		root.querySelectorAll('[data-booking-role="tab-panel"]').forEach(function (tc) {
			var id = tc.id.replace('tab-', '');
			tc.hidden = id !== tabName;
		});
		history.replaceState(null, '', '#' + tabName);
	});

	function render(data) {
		var app = data.application;

		document.getElementById('application-loading').hidden = true;
		document.getElementById('application-content').hidden = false;

		renderToolbar(app);
		renderHeader(app);
		renderDetails(app, data);
		renderTerms(app);
		renderNotes(data.internal_notes || []);
		// A comment lands on this application, so only its own elements can be replied on.
		commentElements = (data.associations || []).filter(function (a) {
			return String(a.application_id) === String(app.id);
		});
		renderComments(data.comments || [], app);
		renderHospitalityOrders(data);

		// Activate tab from URL hash
		var hash = window.location.hash.replace('#', '');
		if (hash && document.getElementById('tab-' + hash)) {
			var tab = root.querySelector('[data-booking-tab="' + hash + '"]');
			if (tab) tab.click();
		}
	}

	// Activate tab on external hash change
	window.addEventListener('hashchange', function () {
		var hash = window.location.hash.replace('#', '');
		var tab = root.querySelector('[data-booking-tab="' + hash + '"]');
		if (tab && !tab.classList.contains('app-show__tab--active')) tab.click();
	});

	// Building schedule popup from header meta
	root.addEventListener('click', function (e) {
		var link = e.target.closest('[data-booking-action="open-building-schedule"]');
		if (!link) return;
		e.preventDefault();
		var buildingId = link.dataset.buildingSchedule;
		var scheduleUrl = '/?menuaction=bookingfrontend.uibuilding.schedule&id=' + buildingId + '&backend=1';
		window.open(scheduleUrl, '', 'width=1048,height=600,scrollbars=yes');
	});

	// ═══════════════════════════════════════════════════════════════════
	// Toolbar
	// ═══════════════════════════════════════════════════════════════════

	function renderToolbar(app) {
		var tb = app.toolbar || {};
		var isCO = tb.case_officer_is_current_user;
		var hasCO = tb.has_case_officer;

		var icons = ICONS;

		function menuItem(label, opts) {
			opts = opts || {};
			var disabled = opts.disabled;
			var attrs = ' class="booking-dropdown__item ds-dropdown__item" data-booking-role="dropdown-item"';
			if (opts.color) attrs += ' data-color="' + esc(opts.color) + '"';
			if (disabled) attrs += ' aria-disabled="true" tabindex="-1"';
			if (opts.title) attrs += ' title="' + esc(opts.title) + '"';
			if (opts.action) attrs += ' data-booking-action="' + esc(opts.action) + '"';
			var inner = (opts.icon || '') + '<span>' + esc(label) +
				(opts.desc ? '<span class="booking-dropdown__item-desc ds-dropdown__item-desc">' + esc(opts.desc) + '</span>' : '') +
				'</span>';
			if (opts.href && !disabled) {
				return '<li><a' + attrs + ' href="' + esc(opts.href) + '">' + inner + '</a></li>';
			}
			return '<li><button type="button"' + attrs + '>' + inner + '</button></li>';
		}

		// Build a Designsystemet Dropdown (native Popover API).
		// triggerAttrs is the booking-button attribute string (variant/color);
		// groups is an array of { heading?, items: [<li>…] } separated by rules.
		function dropdown(id, triggerAttrs, triggerHtml, groups) {
			var html = '<button type="button" class="booking-button ds-button app-show__menu-trigger" data-booking-role="dropdown-trigger" ' + triggerAttrs + ' popovertarget="' + id + '">' + triggerHtml + '</button>';
			html += '<div class="booking-dropdown ds-dropdown app-show__menu" data-booking-role="dropdown" popover id="' + id + '">';
			groups.forEach(function (g, i) {
				if (i > 0) html += '<hr class="app-show__menu-sep">';
				if (g.heading) html += '<h3>' + esc(g.heading) + '</h3>';
				html += '<ul>' + g.items.filter(Boolean).join('') + '</ul>';
			});
			html += '</div>';
			return html;
		}

		var html = '<div class="app-show__toolbar">';

		// ── Reply / messages dropdown (secondary) ──
		var svarItems = [
			menuItem(lang('sendReplyToApplicant'), { disabled: !isCO, action: 'comment-modal', icon: icons.send }),
			menuItem(lang('sendMessageToCaseOfficer'), {
				disabled: !tb.messenger_enabled || isCO || !hasCO,
				action: 'messenger-modal', icon: icons.message
			}),
			menuItem(lang('createInternalNote'), { disabled: !isCO, action: 'internal-note-modal', icon: icons.note })
		];
		html += dropdown('menu-svar', 'data-variant="secondary" data-color="neutral"',
			icons.reply + esc(lang('reply')) + icons.chevron,
			[{ items: svarItems }]);

		// ── Actions dropdown (primary) ──
		var caseGroup = [];
		if (isCO) {
			caseGroup.push(menuItem(lang('unassignMe'), { action: 'unassign', icon: icons.userCheck }));
			var dashLabel = tb.display_in_dashboard === 1
				? lang('hideFromDashboard')
				: lang('displayInDashboard');
			caseGroup.push(menuItem(dashLabel, { action: 'toggle-dashboard', icon: icons.eye }));
		} else {
			var assignLabel = hasCO ? lang('reAssignToMe') : lang('assignToMe');
			caseGroup.push(menuItem(assignLabel, { action: 'assign', icon: icons.userCheck }));
		}
		caseGroup.push(menuItem(lang('changeCaseOfficer'), { action: 'change-user-modal', icon: icons.swap }));

		var decisionGroup = [];
		if (tb.show_accept) {
			// Gate on this application's OWN associations, not the group sum in
			// num_associations: the accept endpoint refuses a row that has none of
			// its own, even when a combined sibling has some.
			if (tb.num_own_associations === 0) {
				decisionGroup.push(menuItem(lang('acceptRequiresAssociations'), { disabled: true, color: 'success', icon: icons.checkCircle }));
			} else if (tb.hospitality_orders_pending > 0) {
				// Same gate, second reason: every hospitality order must have been
				// decided first. Only 'pending' counts — a cancelled order is a
				// decision that was made. Counted server-side alongside
				// num_associations, so the note at loadRecurringPreview applies here
				// too: anything that changes the count in-page must re-render the
				// toolbar rather than wait for a reload.
				decisionGroup.push(menuItem(lang('acceptRequiresHospitalityProcessed'), { disabled: true, color: 'success', icon: icons.checkCircle }));
			} else {
				decisionGroup.push(menuItem(lang('acceptApplication'), {
					disabled: !isCO, color: 'success', action: 'accept-modal', icon: icons.checkCircle,
					title: !isCO ? lang('notCaseOfficerWarning') : ''
				}));
			}
		}
		if (tb.show_reject) {
			decisionGroup.push(menuItem(lang('rejectApplication'), {
				disabled: !isCO, color: 'danger', action: 'reject-modal', icon: icons.xCircle,
				title: !isCO ? lang('notCaseOfficerWarning') : ''
			}));
		}

		var docGroup = [];
		if (tb.external_archive && !tb.external_archive_key) {
			docGroup.push(menuItem(lang('pdfExportToArchive'), { disabled: !isCO, action: 'export-pdf', icon: icons.pdf }));
			docGroup.push(menuItem(lang('preview'), { disabled: !isCO, action: 'export-pdf-preview', icon: icons.eye }));
		}
		docGroup.push(menuItem(lang('edit'), { disabled: !isCO, href: tb.edit_url, icon: icons.edit }));
		if (tb.show_edit_selection) {
			docGroup.push(menuItem(lang('editInvoicing'), { disabled: !isCO, href: tb.edit_invoicing_url, icon: icons.edit }));
		}

		var navGroup = [
			menuItem(lang('backToDashboard'), { href: tb.dashboard_url, icon: icons.back }),
			menuItem(lang('backToOverview'), { href: tb.applications_url, icon: icons.back })
		];

		var groups = [{ items: caseGroup }];
		if (decisionGroup.length) groups.push({ items: decisionGroup });
		groups.push({ items: docGroup });
		groups.push({ items: navGroup });

		html += dropdown('menu-handlinger', 'data-variant="primary" data-color="accent"',
			esc(lang('actions')) + icons.chevron, groups);

		html += '</div>';

		renderToolbar._toolbarHtml = html;

		var warningHtml = '';
		if (!isCO) {
			var warnText = !hasCO ? lang('noCaseOfficerWarning') : lang('differentCaseOfficerWarning');
			warningHtml = '<div class="booking-alert ds-alert app-show__alert" data-color="warning" role="alert">' +
				'<p class="booking-paragraph ds-paragraph">' + esc(warnText) + '</p></div>';
		}
		document.getElementById('application-toolbar').innerHTML = warningHtml;

		// Wire up the dropdown/action listeners exactly once. renderToolbar may be
		// called again to refresh the toolbar (e.g. after recurring allocations are
		// created); these handlers are delegated on root/document so they keep working
		// against the re-rendered markup without being re-attached (which would make
		// each action fire multiple times).
		if (renderToolbar._wired) return;
		renderToolbar._wired = true;

		// Close the dropdown once an enabled item is activated.
		root.addEventListener('click', function (e) {
				var item = e.target.closest('[data-booking-role="dropdown-item"]');
			if (!item || item.getAttribute('aria-disabled') === 'true') return;
				var pop = item.closest('[data-booking-role="dropdown"]');
			if (pop && pop.matches(':popover-open')) pop.hidePopover();
		});

		// Anchor each popover under its trigger (anchorless popover fallback).
		function placePopover(pop) {
			var trigger = document.querySelector('[popovertarget="' + pop.id + '"]');
			if (!trigger) return;
			var t = trigger.getBoundingClientRect();
			var p = pop.getBoundingClientRect();
			var gap = 6;
			var left = Math.max(8, Math.min(t.right - p.width, window.innerWidth - p.width - 8));
			var top = t.bottom + gap;
			if (top + p.height > window.innerHeight - 8) top = Math.max(8, t.top - p.height - gap);
			pop.style.position = 'fixed';
			pop.style.margin = '0';
			pop.style.left = left + 'px';
			pop.style.top = top + 'px';
		}
		document.addEventListener('toggle', function (e) {
			var pop = e.target;
				if (e.newState === 'open' && pop.dataset.bookingRole === 'dropdown') {
				placePopover(pop);
			}
		}, true);
		window.addEventListener('resize', function () {
				root.querySelectorAll('[data-booking-role="dropdown"]:popover-open').forEach(placePopover);
		});

		// Action handling
		root.addEventListener('click', function (e) {
			var item = e.target.closest('[data-booking-action]');
			if (!item || item.getAttribute('aria-disabled') === 'true') return;

			var action = item.dataset.bookingAction;

			if (action === 'assign') {
				item.textContent = '...';
				postJson(apiUrl + '/assign').then(function () {
					window.location.reload();
				}).catch(function (err) {
					alert(lang('error') + ': ' + err.message);
					item.textContent = lang('assignToMe');
				});
			} else if (action === 'unassign') {
				item.textContent = '...';
				postJson(apiUrl + '/unassign').then(function () {
					window.location.reload();
				}).catch(function (err) {
					alert(lang('error') + ': ' + err.message);
					item.textContent = lang('unassignMe');
				});
			} else if (action === 'toggle-dashboard') {
				item.textContent = '...';
				postJson(apiUrl + '/toggle-dashboard').then(function () {
					window.location.reload();
				}).catch(function (err) {
					alert(lang('error') + ': ' + err.message);
				});
			} else if (action === 'export-pdf') {
				if (confirm(lang('transferCaseConfirm'))) {
					window.location.href = tb.export_pdf_url;
				}
			} else if (action === 'export-pdf-preview') {
				window.open(tb.export_pdf_url + '&preview=1', '_blank');
			}
			// Modal actions
		if (action === 'comment-modal') showCommentModal(item.dataset.elementRef);
		else if (action === 'internal-note-modal') showInternalNoteModal();
		else if (action === 'messenger-modal') showMessengerModal();
		else if (action === 'accept-modal') showAcceptModal();
		else if (action === 'reject-modal') showRejectModal();
		else if (action === 'change-user-modal') showChangeUserModal();
		});
	}

	// ═══════════════════════════════════════════════════════════════════
	// Header
	// ═══════════════════════════════════════════════════════════════════

	function renderHeader(app) {
		var toolbarHtml = renderToolbar._toolbarHtml || '';
		var titleText = app.related_application_count > 1
			? lang('combinedApplication') + ' (' + app.related_application_count + ') — ' + esc(app.building_name)
			: lang('application') + ' #' + esc(app.id);
		var html = '<div class="app-show__title-row">' +
			'<div class="app-show__title-left">' +
			'<h1 class="booking-heading ds-heading app-show__title" data-size="lg">' + titleText + '</h1>' +
			statusTag(app.status) +
			'</div>' +
			toolbarHtml +
			'</div>';

		// Key facts as a definition grid inside a card.
		var buildingVal = esc(app.building_name);
		if (app.building_id) {
			buildingVal += ' <a href="javascript:void(0)" class="app-show__schedule-link" data-booking-action="open-building-schedule" data-building-schedule="' + esc(app.building_id) + '" title="' + lang('schedule') + '" aria-label="' + lang('schedule') + '">' + ICONS.calendar + '</a>';
		}
		var meta = '<dl><dt>' + lang('building') + '</dt><dd>' + buildingVal + '</dd></dl>';
		meta += '<dl><dt>' + lang('created') + '</dt><dd>' + fmtDate(app.created) + '</dd></dl>';
		if (app.modified) {
			meta += '<dl><dt>' + lang('modified') + '</dt><dd>' + fmtDate(app.modified) + '</dd></dl>';
		}
		var officerVal;
		if (app.case_officer_name) {
			officerVal = esc(app.case_officer_name);
			if (app.case_officer_is_current_user) {
				officerVal += ' <span class="booking-tag ds-tag" data-color="success" data-size="sm">&#10003;</span>';
			}
		} else {
			officerVal = '<em>' + lang('notAssigned') + '</em>';
		}
		meta += '<dl><dt>' + lang('caseOfficer') + '</dt><dd>' + officerVal + '</dd></dl>';
		if (app.related_application_count > 1) {
			meta += '<dl><dt>' + lang('relatedApps') + '</dt><dd>' + app.related_application_count + '</dd></dl>';
		}
		if (app.num_associations > 0) {
			meta += '<dl><dt>' + lang('associations') + '</dt><dd>' + app.num_associations + '</dd></dl>';
		}
		if (app.toolbar && app.toolbar.external_archive_key) {
			meta += '<dl><dt>' + lang('archiveKey') + '</dt><dd>' + esc(app.toolbar.external_archive_key) + '</dd></dl>';
		}
		html += '<section class="booking-card ds-card app-show__meta">' + meta + '</section>';

		document.getElementById('application-header').innerHTML = html;
	}

	// The accept ("Godta søknaden") gating is derived from the association count
	// captured server-side at page load. Anything that creates an association
	// in-page must re-fetch the application and re-render the toolbar (which sits
	// inside the header) — otherwise the button stays disabled until a reload.
	function refreshToolbar(app) {
		return fetchJson(apiUrl).then(function (freshApp) {
			if (freshApp && freshApp.toolbar) {
				app.toolbar = freshApp.toolbar;
				app.num_associations = freshApp.num_associations;
				renderToolbar(app);
				renderHeader(app);
			}
		}).catch(function () {
			// Non-fatal: leave the toolbar as-is if the refresh fails.
		});
	}

	// ═══════════════════════════════════════════════════════════════════
	// Details tab
	// ═══════════════════════════════════════════════════════════════════

	function renderDetails(app, data) {
		var html = '';
		var isCombined = app.related_application_count > 1;
		var isCO = app.toolbar && app.toolbar.case_officer_is_current_user;

		// Related application cards (at top for combined apps)
		var related = data.related || [];
		if (related.length > 1) {
			var relHtml = '<div class="app-show__card-grid">';
			related.forEach(function (rel) {
				var isCurrent = rel.id === app.id;
				relHtml += '<div class="booking-card ds-card app-show__app-card' + (isCurrent ? ' app-show__app-card--current' : '') + '">';
				relHtml += '<div class="app-show__app-card-header">';
				relHtml += '<span>' + lang('application') + ' #' + rel.id + '</span>';
				relHtml += ' ' + statusTag(rel.status);
				relHtml += '</div>';
				if (rel.name) {
					relHtml += '<div class="app-show__app-card-meta">' + esc(rel.name) + '</div>';
				}
				if (rel.date_ranges && rel.date_ranges.length) {
					relHtml += '<div class="app-show__app-card-dates">';
					rel.date_ranges.forEach(function (dr) {
						relHtml += '<div>' + fmtDate(dr.from_) + ' – ' + fmtDate(dr.to_) + '</div>';
					});
					relHtml += '</div>';
				}
				if (rel.resource_names && rel.resource_names.length) {
					relHtml += '<div class="app-show__app-card-field">' + lang('resources') + ': ' + rel.resource_names.map(esc).join(', ') + '</div>';
				}
				if (rel.description) {
					relHtml += '<div class="app-show__app-card-field">' + esc(rel.description) + '</div>';
				}
				var editUrl = '/?menuaction=booking.uiapplication.edit&id=' + rel.id + '&selected_app_id=' + rel.id + '&hide_invoicing=1';
				relHtml += '<div class="app-show__app-card-actions">';
				if (isCO) {
					relHtml += '<a class="booking-button ds-button" data-variant="secondary" data-color="neutral" data-size="sm" href="' + esc(editUrl) + '">' + lang('edit') + '</a>';
				} else {
					relHtml += '<span class="booking-button ds-button app-show__toolbar-disabled" data-variant="secondary" data-color="neutral" data-size="sm" aria-disabled="true">' + lang('edit') + '</span>';
				}
				relHtml += '</div>';
				relHtml += '</div>';
			});
			relHtml += '</div>';
			html += relHtml;
		}

		// Contact information
		var contactHtml = '';
		contactHtml += field(lang('contactName'), app.contact_name);
		contactHtml += field(lang('contactEmail'), app.contact_email);
		contactHtml += field(lang('contactPhone'), app.contact_phone);
		html += section(lang('contact'), defGrid(contactHtml, 3), { icon: ICONS.contact });

		// Organization
		if (app.organization) {
			var orgHtml = '';
			orgHtml += field(lang('name'), app.organization.name);
			orgHtml += field(lang('orgNumber'), app.organization.organization_number);
			if (app.organization.in_tax_register != null) {
				orgHtml += field(lang('inTaxRegister'),
					(app.organization.in_tax_register === 1 || app.organization.in_tax_register === '1') ? lang('yes') : lang('no'));
			}
			html += section(lang('organization'), defGrid(orgHtml, 3), { icon: ICONS.building });
		} else if (app.customer_identifier_type === 'ssn' && app.customer_ssn) {
			var ssnHtml = field(lang('ssn'), app.customer_ssn.substring(0, 6) + '*****');
			html += section(lang('invoice'), defGrid(ssnHtml, 3), { icon: ICONS.invoice });
		}

		// Invoice / Address
		var invoiceHtml = '';
		if (app.customer_identifier_type === 'organization_number') {
			invoiceHtml += field(lang('orgNumber'), app.customer_organization_number);
		}
		invoiceHtml += field(lang('street'), app.responsible_street);
		invoiceHtml += field(lang('zip'), app.responsible_zip_code);
		invoiceHtml += field(lang('city'), app.responsible_city);
		if (invoiceHtml) {
			html += section(lang('invoice'), defGrid(invoiceHtml, 3), { icon: ICONS.invoice });
		}

		// Declared at function scope, not inside the block below: the dates table
		// (further down) reads rawAgegroups too, and for a simple booking that
		// block never runs — leaving the hoisted var undefined and blanking the
		// whole page when it is dereferenced.
		var rawAgegroups = data.agegroups || [];

		// Event details, audience, agegroups (hidden for simple bookings)
		if (!app.simple) {
			var eventHtml = '';
			eventHtml += field(lang('activity'), app.activity_name);
			eventHtml += field(lang('eventName'), app.name);
			eventHtml += field(lang('organizer'), app.organizer);
			if (app.homepage) {
				eventHtml += fieldHtml(lang('homepage'), '<a href="' + esc(app.homepage) + '" target="_blank">' + esc(app.homepage) + '</a>');
			}
			eventHtml += fieldHtml(lang('description'), app.description ? escNl(app.description) : '', true);
			eventHtml += fieldHtml(lang('equipment'), app.equipment ? escNl(app.equipment) : '', true);
			html += section(lang('description'), defGrid(eventHtml, 2), { icon: ICONS.text });

			var audienceData = data.audience || {};
			var selected = audienceData.selected || [];
			var available = audienceData.available || [];
			if (selected.length > 0 && available.length > 0) {
				var audienceNames = [];
				available.forEach(function (a) {
					if (selected.indexOf(a.id) !== -1) audienceNames.push(a.name);
				});
				if (audienceNames.length > 0) {
					html += section(lang('targetAudience'),
						'<div class="app-show__tags-row">' + audienceNames.map(function (n) {
							return '<span class="booking-tag ds-tag">' + esc(n) + '</span>';
						}).join('') + '</div>',
						{ icon: ICONS.target });
				}
			}

			function renderAgTable(groups) {
				var tbl = '<table class="booking-table ds-table" data-size="sm" data-zebra>' +
					'<thead><tr><th>' + lang('name') + '</th><th class="app-show__num">' + lang('male') + '</th><th class="app-show__num">' + lang('female') + '</th></tr></thead><tbody>';
				var hasData = false;
				(groups || []).forEach(function (ag) {
					var m = parseInt(ag.male || 0);
					var f = parseInt(ag.female || 0);
					if (m > 0 || f > 0) {
						hasData = true;
						tbl += '<tr><td>' + esc(ag.name) + '</td><td class="app-show__num">' + m + '</td><td class="app-show__num">' + f + '</td></tr>';
					}
				});
				tbl += '</tbody></table>';
				return hasData ? tbl : '';
			}

			if (rawAgegroups.combined) {
				// Combined application — per-app or single depending on all_same
				if (rawAgegroups.all_same) {
					var agContent = renderAgTable((rawAgegroups.per_app[0] || {}).agegroups || []);
					if (agContent) html += section(lang('participants'), agContent, { icon: ICONS.people });
				} else {
					var agContent = '';
					(rawAgegroups.per_app || []).forEach(function (entry) {
						var tbl = renderAgTable(entry.agegroups || []);
						if (tbl) {
							var heading = esc(entry.application_name) + ' (#' + entry.application_id + ')';
							if (entry.dates && entry.dates.length === 1) {
								var f = entry.dates[0].from_ || '';
								var t = entry.dates[0].to_ || '';
								var fDay = f.substring(0, 10);
								var tDay = t.substring(0, 10);
								if (fDay === tDay) {
									heading += ' ' + fmtDate(f) + ' – ' + fmtDate(t).replace(/^.*,\s*/, '');
								} else {
									heading += ' ' + fmtDate(f) + ' – ' + fmtDate(t);
								}
							}
							agContent += '<h4>' + heading + '</h4>' + tbl;
						}
					});
					if (agContent) html += section(lang('participants'), agContent, { icon: ICONS.people });
				}
			} else if (rawAgegroups.length > 0) {
				// Single application — flat array
				var agContent = renderAgTable(rawAgegroups);
				if (agContent) html += section(lang('participants'), agContent, { icon: ICONS.people });
			}
		}

		// Dates — skip for recurring apps (the recurring preview table replaces this)
		var isRecurring = !!app.recurring_data;
		var dates = data.dates || [];

		// Dates API returns ISO 8601 ("2026-02-19T19:30:00+01:00"); strip the
		// timezone to a canonical "YYYY-MM-DDTHH:MM:SS".
		function normDate(s) {
			if (!s) return '';
			// Take only the first 19 chars ("2026-02-19T19:30:00" or "2026-02-19 19:30:00")
			// and normalise the separator to 'T'.
			return s.substring(0, 19).replace(' ', 'T');
		}

		// Build params map for each date (for the create dropdown)
		var dateParamsMap = {};
		var datesById = {};
		// assocRef of every element a date row shows; the rest go to "Andre elementer".
		var placedAssocs = {};

		// Allocations and bookings belong to an organisation. An individual/SSN
		// application has none to create them for, so for those two the officer
		// picks one in the create modal; organisation applications create them in
		// one click.
		var hasOrg = !!(app.customer_organization_id || app.customer_organization_number);

		// Split button — primary "Lag arrangement" + caret dropdown for the rest.
		function createSplitHtml(d) {
			if (!isCO) {
				return '<div class="app-show__split">' +
					'<button type="button" class="booking-button ds-button" data-variant="primary" data-color="accent" data-size="sm" disabled>' + esc(lang('createEvent')) + '</button>' +
					'<button type="button" class="booking-button ds-button app-show__split-toggle" data-variant="secondary" data-color="accent" data-size="sm" disabled aria-label="' + esc(lang('dateActions')) + '">' + ICONS.chevron + '</button>' +
					'</div>';
			}
			var menuId = 'datemenu-' + d.id;
			return '<div class="app-show__split">' +
				'<button type="button" class="booking-button ds-button" data-variant="primary" data-color="accent" data-size="sm" data-booking-action="create-date" data-create="event" data-date-id="' + d.id + '">' + esc(lang('createEvent')) + '</button>' +
				'<button type="button" class="booking-button ds-button app-show__split-toggle" data-variant="secondary" data-color="accent" data-size="sm" popovertarget="' + menuId + '" aria-label="' + esc(lang('dateActions')) + '">' + ICONS.chevron + '</button>' +
				'<div class="booking-dropdown ds-dropdown app-show__menu app-show__split-menu" data-booking-role="dropdown" popover id="' + menuId + '"><ul>' +
				'<li><button type="button" class="booking-dropdown__item ds-dropdown__item" data-booking-action="create-date" data-create="allocation" data-date-id="' + d.id + '"><span>' + esc(lang('createAllocation')) + '</span></button></li>' +
				'<li><button type="button" class="booking-dropdown__item ds-dropdown__item" data-booking-action="create-date" data-create="booking" data-date-id="' + d.id + '"><span>' + esc(lang('createBooking')) + '</span></button></li>' +
				// Reject only this sub-application (combined carts) — siblings stay open.
				(isCombined ? '<li><button type="button" class="booking-dropdown__item ds-dropdown__item" data-booking-action="reject-application" data-color="danger" data-reject-app="' + esc(d.application_id) + '"><span>' + esc(lang('rejectApplication')) + '</span></button></li>' : '') +
				'</ul></div></div>';
		}

		// The <td>s of one date row. The server places the row's own elements on it
		// (d.associations), also after their time was changed. A row counts as
		// created once it has an element of its own, active or not: delete only
		// deactivates, and accepting the application reactivates every element
		// linked to it, so a replacement created next to an inactive element would
		// end up double-booked. The inactive element stays inline with its activate
		// button instead. A collision is one with anything but the row's own
		// elements (d.collision_foreign), so it shows next to them too.
		function dateRowCells(d) {
			var elements = d.associations || [];
			elements.forEach(function (a) { placedAssocs[assocRef(a)] = true; });
			var hasAssoc = elements.length > 0;
			var collisionTag = '';
			if (d.collision_foreign) {
				collisionTag = '<span class="booking-tag ds-tag" data-color="danger">' + lang('collision') + '</span>';
				var conflict = conflictText(d.collision_foreign_details);
				if (conflict) collisionTag += ' <span class="app-show__conflict-text">' + esc(conflict) + '</span>';
			}
			if (hasAssoc) {
				collisionTag += assocTagsHtml(elements, d);
			} else if (!d.collision_foreign) {
				collisionTag = freeTagHtml(d);
				// Nothing of its own on the row yet, so «Ledig» for the case officer,
				// while the application itself already keeps citizens from picking the
				// time (explained once, under the table).
				if (d.holds_slot) {
					collisionTag += ' <span class="booking-tag ds-tag app-show__hold-tag" data-color="neutral" data-variant="outline">' + esc(lang('slotHoldsTime')) + '</span>';
				}
			}
			collisionTag += holdsListHtml(d);

			// Schedule link: show on collision + case officer
			var scheduleIcon = '';
			if (isCO && d.collision_foreign) {
				scheduleIcon = ' <a href="javascript:void(0)" class="app-show__schedule-link" data-booking-action="open-schedule" data-schedule-date="' + esc(d.from_) + '" title="' + lang('schedule') + '">' +
					'<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 9v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>' +
					'</a>';
			}

			// Build params for this date — extract flat agegroups for combined apps
			var flatAgegroups = rawAgegroups.combined
				? ((rawAgegroups.per_app || [])[0] || {}).agegroups || []
				: rawAgegroups || [];
			dateParamsMap[d.id] = buildDateParams(app, d, flatAgegroups, data.audience || {});

			// Action: the row's own elements, or the create split when it has none.
			var actionHtml = hasAssoc ? assocActionsHtml(elements, isCO) : createSplitHtml(d);

			var cells = '';
			if (isCombined) cells += '<td>#' + esc(d.application_id) + '</td>';
			return cells + '<td>' + fmtDate(d.from_) + '</td><td>' + fmtDate(d.to_) + '</td><td>' + esc(d.resource_names) + '</td><td>' + collisionTag + scheduleIcon + '</td><td>' + actionHtml + '</td>';
		}

		if (dates.length > 0 && !isRecurring) {
			// The table is wider than a phone, so it scrolls sideways in its own
			// region (the admin's pure-table-scroll), reachable by keyboard too.
			var datesHtml = '<div class="pure-table-scroll" role="region" tabindex="0" aria-label="' + esc(lang('dates')) + '">' +
				'<table class="booking-table ds-table" data-size="sm" data-zebra id="dates-table"><thead><tr>';
			if (isCombined) datesHtml += '<th>' + lang('application') + '</th>';
			datesHtml += '<th>' + lang('from') + '</th><th>' + lang('to') + '</th><th>' + lang('resources') + '</th><th>' + lang('status') + '</th><th>' + lang('handling') + '</th></tr></thead><tbody>';
			dates.forEach(function (d) {
				datesById[d.id] = d;
				datesHtml += '<tr data-date-id="' + esc(d.id) + '">' + dateRowCells(d) + '</tr>';
			});
			datesHtml += '</tbody></table></div>';
			var anyHold = dates.some(function (d) {
				return d.holds_slot && !(d.associations || []).length && !d.collision_foreign;
			});
			if (anyHold) {
				datesHtml += '<p class="app-show__hold-note">' + esc(lang('slotHeldByThisApplication')) + '</p>';
			}
			html += section(lang('dates'), datesHtml, { icon: ICONS.calendar });
		}

		// Decode HTML entities in a string. conflict_links[].link comes from the
		// legacy self::link() and is entity-encoded (&amp;). Setting it via the
		// .href *property* does NOT decode, so a bare &amp; would break the query
		// — decode first. (textarea.value is the standard, XSS-safe decode.)
		function decodeEntities(str) {
			if (str == null) return '';
			var ta = document.createElement('textarea');
			ta.innerHTML = String(str);
			return ta.value;
		}

		// Remove any inline overlap message from a date's action cell.
		function clearConflict(cell) {
			if (!cell) return;
			var prev = cell.querySelector('.app-show__conflict');
			if (prev) prev.remove();
		}

		// Render the inline overlap message for a failed create. On a real
		// overlap the endpoint returns conflict_links ({ item_N: {name,link,type} });
		// we show "Overlaps with: <edit links>" so the officer can resolve it
		// without navigating away. Falls back to plain error text otherwise.
		function renderConflict(cell, err) {
			if (!cell) return;
			clearConflict(cell);
			var box = document.createElement('div');
			box.className = 'app-show__conflict';
			box.setAttribute('role', 'alert');

			var links = err && err.conflict_links && typeof err.conflict_links === 'object'
				? Object.keys(err.conflict_links).map(function (k) { return err.conflict_links[k]; })
				: [];
			if (links.length) {
				box.appendChild(document.createTextNode(lang('overlapsWith') + ': '));
				links.forEach(function (c, i) {
					if (i) box.appendChild(document.createTextNode(', '));
					var a = document.createElement('a');
					a.href = decodeEntities(c.link) || '#';
					a.target = '_blank';
					a.rel = 'noopener noreferrer';
					a.textContent = decodeEntities(c.name) || ('#' + (i + 1));
					box.appendChild(a);
				});
			} else {
				var msg = lang('error');
				var flat = err && err.errors ? [].concat.apply([], Object.values(err.errors)).filter(Boolean) : [];
				if (flat.length) msg += ': ' + flat.join(', ');
				box.textContent = msg;
			}
			cell.appendChild(box);
		}

		// True when a create failed specifically because a group must be chosen.
		// Single-group orgs auto-derive server-side (Tier 1), so this only fires
		// for multi-group-org bookings that need an explicit choice.
		function needsGroup(err) {
			return !!(err && err.errors && Object.keys(err.errors).some(function (k) {
				return /group/i.test(k);
			}));
		}

		// Remove any inline group picker from a date's action cell.
		function clearGroupPicker(cell) {
			if (!cell) return;
			var prev = cell.querySelector('.app-show__group-picker');
			if (prev) prev.remove();
		}

		// Slot fulfilled: replace the whole split (all create options for this
		// date/slot) with a success check + in-place Edit link, and clear any
		// conflict / picker left in the cell. Different slots stay untouched.
		function collapseToEditLink(btn, cell, result) {
			var link = document.createElement('a');
			link.href = result.edit_url;
			link.className = 'booking-button ds-button';
			link.setAttribute('data-variant', 'tertiary');
			link.setAttribute('data-color', 'success');
			link.setAttribute('data-size', 'sm');
			link.setAttribute('data-created', btn.dataset.create);
			link.setAttribute('aria-label', lang('edit'));
			link.innerHTML = ICONS.checkCircle + '<span>' + esc(lang('edit')) + '</span>';
			var split = btn.closest('.app-show__split');
			(split || btn).replaceWith(link);
			clearConflict(cell);
			clearGroupPicker(cell);
			refreshToolbar(app);
			refreshDateRow(cell);
		}

		// Re-render a date row from freshly fetched dates (which carry the row's
		// elements), so an element created in-page shows inline with its delete
		// button without a reload. If the fetch fails the row keeps the ✓ + Edit
		// link left above.
		function refreshDateRow(cell) {
			var tr = cell && cell.closest('tr[data-date-id]');
			var d = tr && datesById[tr.dataset.dateId];
			if (!d) return;
			fetchJson(apiUrl + '/dates').then(function (freshDates) {
				var fresh = (freshDates || []).filter(function (x) { return String(x.id) === String(d.id); })[0];
				if (!fresh) return;
				datesById[fresh.id] = fresh;
				tr.innerHTML = dateRowCells(fresh);
			}).catch(function () {
				// Non-fatal: the ✓ + Edit link still leads to the element.
			});
		}

		// Inline group picker for multi-group-org bookings. The booking create
		// resolves the org from the application (customer_organization_number),
		// which can differ from customer_organization_id — so list groups for the
		// org the create actually used (err.organization_id), falling back to
		// customer_organization_id only if the backend didn't echo it.
		function renderGroupPicker(cell, btn, params, url, err) {
			if (!cell) return;
			clearConflict(cell);
			clearGroupPicker(cell);
			var orgId = (err && err.organization_id) || params.customer_organization_id;
			if (!orgId) { renderConflict(cell, err); return; }

			var box = document.createElement('div');
			box.className = 'app-show__group-picker';
			box.innerHTML = '<div class="booking-field ds-field" data-size="sm">' +
				'<label class="booking-label ds-label">' + esc(lang('selectGroup')) + '</label>' +
				'<select class="booking-input ds-input" data-size="sm"><option value="">' + esc(lang('loading')) + '…</option></select>' +
				'</div>';
			var select = box.querySelector('select');
			cell.appendChild(box);

			var groupsUrl = apiUrl.replace(/\/applications\/\d+.*$/, '/organizations/' + orgId + '/groups');
			fetchJson(groupsUrl).then(function (groups) {
				groups = groups || [];
				if (!groups.length) { clearGroupPicker(cell); renderConflict(cell, err); return; }
				select.innerHTML = '<option value="">' + esc(lang('selectGroup')) + '…</option>' +
					groups.map(function (g) {
						return '<option value="' + esc(g.id) + '">' + esc(g.name) + '</option>';
					}).join('');
				// Selecting a group resubmits the create with group_id set → on
				// success the slot collapses to ✓ + Edit (same as #59).
				select.addEventListener('change', function () {
					var gid = select.value;
					if (!gid) return;
					select.disabled = true;
					btn.disabled = true;
					// Resend WITH the resolved org id too, so the create pins to the
					// same org it first resolved (the chosen group belongs to it) —
					// not a re-resolution that might pick a different org.
					var p = Object.assign({}, params, { group_id: gid, organization_id: orgId });
					postJsonToLegacy(url, p).then(function (result) {
						collapseToEditLink(btn, cell, result);
					}).catch(function (err2) {
						btn.disabled = false;
						if (needsGroup(err2)) {
							renderGroupPicker(cell, btn, params, url, err2);
						} else {
							clearGroupPicker(cell);
							renderConflict(cell, err2);
						}
					});
				});
			}).catch(function () {
				clearGroupPicker(cell);
				renderConflict(cell, err);
			});
		}

		// Create modal for an applicant without an organisation. It recreates the
		// legacy allocation/booking form (organisation search, group, season,
		// time, resources, price) and creates through the REST layer only. The
		// building, activity, audience and agegroups come from the application
		// server-side, so the modal does not send them.
		function showCreateModal(kind, d) {
			if (!d) return;
			var isBooking = kind === 'booking';
			// In a combined cart the date belongs to its own sub-application.
			var appUrl = apiUrl.replace(/\/\d+$/, '/' + d.application_id);
			var restRoot = apiUrl.replace(/\/applications\/\d+.*$/, '');
			var dateResources = (d.resources || []).map(String);

			function modalField(id, label, controlHtml, description) {
				return '<div class="booking-field ds-field" data-size="sm">' +
					'<label class="booking-label ds-label" for="' + id + '">' + esc(label) + '</label>' +
					(description ? '<div data-field="description">' + esc(description) + '</div>' : '') +
					controlHtml + '</div>';
			}

			// "2030-10-14T10:00:00+02:00" → the datetime-local value "2030-10-14T10:00"
			function localValue(iso) {
				return normDate(iso).substring(0, 16);
			}

			function dayLabel(ymd) {
				return String(ymd || '').substring(0, 10).split('-').reverse().join('.');
			}

			var body = '<div class="app-show__create-form">' +
				'<div class="booking-alert ds-alert" data-color="danger" role="alert" data-create-errors hidden></div>' +
				'<p class="booking-paragraph ds-paragraph" data-size="sm">' + esc(lang('building')) + ': ' + esc(app.building_name) +
					(isCombined ? ' · ' + esc(lang('application')) + ' #' + esc(d.application_id) : '') + '</p>' +
				modalField('modal-create-org-q', lang('organization') + ' *',
					'<input type="search" id="modal-create-org-q" class="booking-input ds-input" autocomplete="off">',
					lang('searchOrganizationHint')) +
				'<div class="booking-field ds-field" data-size="sm" data-create-org-field hidden>' +
					'<label class="booking-label ds-label" for="modal-create-org">' + esc(lang('selectOrganization')) + '</label>' +
					'<select id="modal-create-org" class="booking-input ds-input"></select></div>' +
				'<p class="booking-paragraph ds-paragraph" data-size="sm" data-create-org-hint hidden></p>' +
				(isBooking ? modalField('modal-create-group', lang('selectGroup') + ' *',
					'<select id="modal-create-group" class="booking-input ds-input" disabled><option value="">' + esc(lang('selectGroup')) + '…</option></select>') : '') +
				modalField('modal-create-season', lang('season') + ' *',
					'<select id="modal-create-season" class="booking-input ds-input" disabled><option value="">' + esc(lang('loading')) + '…</option></select>') +
				modalField('modal-create-from', lang('from') + ' *',
					'<input type="datetime-local" id="modal-create-from" class="booking-input ds-input" value="' + esc(localValue(d.from_)) + '">') +
				modalField('modal-create-to', lang('to') + ' *',
					'<input type="datetime-local" id="modal-create-to" class="booking-input ds-input" value="' + esc(localValue(d.to_)) + '">') +
				'<fieldset class="booking-fieldset ds-fieldset" data-size="sm">' +
					'<legend class="booking-label ds-label">' + esc(lang('resources')) + ' *</legend>' +
					'<div class="app-show__create-resources" data-create-resources>' + esc(lang('loading')) + '…</div></fieldset>' +
				modalField('modal-create-cost', lang('cost'),
					'<input type="number" id="modal-create-cost" class="booking-input ds-input" min="0" step="0.01" value="0">') +
				(isBooking ? '' :
					modalField('modal-create-invoice', lang('additionalInvoiceInformation'),
						'<textarea id="modal-create-invoice" class="booking-input ds-input" rows="2"></textarea>') +
					'<div class="booking-field ds-field" data-size="sm"><input type="checkbox" class="booking-input ds-input" id="modal-create-skip-bas">' +
					'<label class="booking-label ds-label" for="modal-create-skip-bas">' + esc(lang('skipBas')) + '</label></div>') +
				'</div>';
			var footer = '<button type="button" class="booking-button ds-button" data-variant="secondary" data-color="neutral" data-modal-close>' + esc(lang('cancel')) + '</button>' +
				'<button type="button" class="booking-button ds-button" data-variant="primary" data-color="accent" data-create-submit>' + esc(lang('save')) + '</button>';

			var dlg = showModal('create-dialog', lang(isBooking ? 'createBooking' : 'createAllocation') + ' – ' + fmtDate(d.from_), body, footer);
			function q(selector) { return dlg.querySelector(selector); }

			var orgInput = q('#modal-create-org-q');
			var orgField = q('[data-create-org-field]');
			var orgSelect = q('#modal-create-org');
			var orgHint = q('[data-create-org-hint]');
			var groupSelect = q('#modal-create-group');
			var seasonSelect = q('#modal-create-season');
			var fromInput = q('#modal-create-from');
			var toInput = q('#modal-create-to');
			var resourcesBox = q('[data-create-resources]');
			var errorsBox = q('[data-create-errors]');
			var submitBtn = q('[data-create-submit]');

			// Each lookup renders only the answer to its latest request: debounced
			// searches and quick re-choices can come back out of order.
			var orgSeq = 0, groupSeq = 0, seasonSeq = 0;
			var searchTimer = null;

			function showOrgHint(text) {
				orgHint.textContent = text || '';
				orgHint.hidden = !text;
			}

			function resetGroups() {
				if (!groupSelect) return;
				groupSeq++;
				groupSelect.innerHTML = '<option value="">' + esc(lang('selectGroup')) + '…</option>';
				groupSelect.disabled = true;
			}

			function searchOrganizations() {
				var query = orgInput.value.trim();
				var seq = ++orgSeq;
				orgSelect.innerHTML = '';
				orgField.hidden = true;
				resetGroups();
				if (query.length < 2) {
					showOrgHint('');
					return;
				}
				fetchJson(appUrl + '/organizations?query=' + encodeURIComponent(query)).then(function (res) {
					if (seq !== orgSeq) return;
					var rows = (res && res.results) || [];
					if (!rows.length) {
						showOrgHint(lang('noOrganizationsFound'));
						return;
					}
					showOrgHint('');
					orgSelect.innerHTML = '<option value="">' + esc(lang('selectOrganization')) + '…</option>' +
						rows.map(function (o) {
							return '<option value="' + esc(o.id) + '">' + esc(o.name) +
								(o.organization_number ? ' (' + esc(o.organization_number) + ')' : '') + '</option>';
						}).join('') +
						(res.total > rows.length ? '<option value="" disabled>' + esc(lang('refineOrganizationSearch')) + '</option>' : '');
					orgField.hidden = false;
				}).catch(function () {
					if (seq === orgSeq) showOrgHint(lang('error'));
				});
			}

			orgInput.addEventListener('input', function () {
				orgSeq++;
				clearTimeout(searchTimer);
				searchTimer = setTimeout(searchOrganizations, 300);
			});

			function loadGroups(orgId) {
				var seq = ++groupSeq;
				groupSelect.innerHTML = '<option value="">' + esc(lang('loading')) + '…</option>';
				groupSelect.disabled = true;
				fetchJson(restRoot + '/organizations/' + encodeURIComponent(orgId) + '/groups').then(function (groups) {
					if (seq !== groupSeq) return;
					groups = groups || [];
					groupSelect.innerHTML = '<option value="">' + esc(lang('selectGroup')) + '…</option>' +
						groups.map(function (g) {
							return '<option value="' + esc(g.id) + '">' + esc(g.name) + '</option>';
						}).join('');
					// A single active group is the one the server would pick anyway.
					if (groups.length === 1) groupSelect.value = String(groups[0].id);
					groupSelect.disabled = false;
				}).catch(function () {
					if (seq === groupSeq) groupSelect.innerHTML = '<option value="">' + esc(lang('error')) + '</option>';
				});
			}

			orgSelect.addEventListener('change', function () {
				if (!groupSelect) return;
				if (orgSelect.value) loadGroups(orgSelect.value);
				else resetGroups();
			});

			// Seasons of the building covering the start date: one is preselected,
			// several (overlapping seasons) are left for the officer to choose.
			function loadSeasons() {
				var date = fromInput.value.substring(0, 10);
				var seq = ++seasonSeq;
				seasonSelect.disabled = true;
				seasonSelect.innerHTML = '<option value="">' + esc(lang('loading')) + '…</option>';
				if (!date) return;
				fetchJson(appUrl + '/seasons?date=' + encodeURIComponent(date)).then(function (seasons) {
					if (seq !== seasonSeq) return;
					seasons = seasons || [];
					if (!seasons.length) {
						seasonSelect.innerHTML = '<option value="">' + esc(lang('noSeasonForDate')) + '</option>';
						return;
					}
					seasonSelect.innerHTML = (seasons.length > 1 ? '<option value="">' + esc(lang('selectSeason')) + '</option>' : '') +
						seasons.map(function (s) {
							return '<option value="' + esc(s.id) + '">' + esc(s.name) +
								' (' + esc(dayLabel(s.from_)) + ' – ' + esc(dayLabel(s.to_)) + ')</option>';
						}).join('');
					seasonSelect.disabled = false;
				}).catch(function () {
					if (seq === seasonSeq) seasonSelect.innerHTML = '<option value="">' + esc(lang('error')) + '</option>';
				});
			}

			fromInput.addEventListener('change', loadSeasons);
			loadSeasons();

			// The building's resources, with the date's own resources checked.
			fetchJson(restRoot + '/buildings/' + encodeURIComponent(app.building_id) + '/resources').then(function (resources) {
				resourcesBox.innerHTML = (resources || []).map(function (r) {
					var id = 'modal-create-res-' + r.id;
					return '<div class="booking-field ds-field" data-size="sm">' +
						'<input type="checkbox" class="booking-input ds-input" id="' + esc(id) + '" value="' + esc(r.id) + '"' +
						(dateResources.indexOf(String(r.id)) !== -1 ? ' checked' : '') + '>' +
						'<label class="booking-label ds-label" for="' + esc(id) + '">' + esc(r.name) + '</label></div>';
				}).join('');
			}).catch(function () {
				resourcesBox.textContent = lang('error');
			});

			function showErrors(messages) {
				errorsBox.innerHTML = messages.map(function (m) {
					return '<p class="booking-paragraph ds-paragraph" data-size="sm">' + esc(m) + '</p>';
				}).join('');
				errorsBox.hidden = !messages.length;
				if (messages.length) errorsBox.scrollIntoView({ block: 'nearest' });
			}

			// datetime-local "2030-10-14T10:00" → naive local time with seconds
			function serverTime(value) {
				return value ? value.substring(0, 16) + ':00' : '';
			}

			// One create POST per Lagre; the server validates everything.
			submitBtn.addEventListener('click', function () {
				var payload = {
					organization_id: parseInt(orgSelect.value, 10) || 0,
					season_id: parseInt(seasonSelect.value, 10) || 0,
					from_: serverTime(fromInput.value),
					to_: serverTime(toInput.value),
					resource_ids: Array.prototype.map.call(resourcesBox.querySelectorAll('input[type="checkbox"]:checked'), function (c) {
						return parseInt(c.value, 10);
					}),
					cost: parseFloat(q('#modal-create-cost').value) || 0
				};
				if (isBooking) {
					payload.group_id = parseInt(groupSelect.value, 10) || 0;
				} else {
					payload.skip_bas = q('#modal-create-skip-bas').checked ? 1 : 0;
					payload.additional_invoice_information = q('#modal-create-invoice').value;
				}

				submitBtn.disabled = true;
				submitBtn.setAttribute('aria-busy', 'true');
				showErrors([]);

				fetch(appUrl + (isBooking ? '/bookings' : '/allocations'), {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify(payload)
				}).then(function (res) {
					return res.json().catch(function () { return {}; }).then(function (json) {
						if (!res.ok) throw { status: res.status, body: json };
						return json;
					});
				}).then(function () {
					closeModal('create-dialog');
					showToast(lang('successfullyCreated'));
					refreshToolbar(app);
					var tr = root.querySelector('tr[data-date-id="' + d.id + '"]');
					if (tr) refreshDateRow(tr.cells[tr.cells.length - 1]);
				}).catch(function (err) {
					submitBtn.disabled = false;
					submitBtn.removeAttribute('aria-busy');
					var res = (err && err.body) || {};
					var messages = res.errors
						? [].concat.apply([], Object.keys(res.errors).map(function (k) { return [].concat(res.errors[k]); }))
						: [];
					if (!messages.length) {
						messages = [lang('error') + ': ' + (res.error || (err && err.status ? 'HTTP ' + err.status : (err && err.message) || ''))];
					}
					showErrors(messages);
				});
			});
		}

		// Delegated event: date action split button (primary + dropdown items)
		root.addEventListener('click', function (e) {
					var btn = e.target.closest('[data-booking-action="create-date"]');
			if (!btn || btn.disabled) return;

			var params = dateParamsMap[btn.dataset.dateId];
			if (!params) return;

			var urls = {
				allocation: '/?menuaction=booking.uiallocation.add',
				booking: '/?menuaction=booking.uibooking.add',
				event: '/?menuaction=booking.uievent.add'
			};
			var url = urls[btn.dataset.create];
			if (!url) return;

			// No organisation on the application: the officer picks one in the
			// create modal, which posts nothing until Lagre.
			if (!hasOrg && (btn.dataset.create === 'allocation' || btn.dataset.create === 'booking')) {
				var pop = btn.closest('[data-booking-role="dropdown"]');
				if (pop && pop.matches(':popover-open')) pop.hidePopover();
				showCreateModal(btn.dataset.create, datesById[btn.dataset.dateId]);
				return;
			}

			// Disable only the clicked button while submitting. The three
			// create actions (allocation/booking/event) for a date are
			// independent, so creating one must not lock the others.
			btn.disabled = true;
			btn.setAttribute('aria-busy', 'true');

			// Clear any overlap message / picker left from a previous attempt.
			var cell = btn.closest('td');
			clearConflict(cell);
			clearGroupPicker(cell);

			postJsonToLegacy(url, params).then(function (result) {
				// Success: the slot is fulfilled — collapse the whole split to a
				// ✓ + in-place Edit link (see collapseToEditLink).
				collapseToEditLink(btn, cell, result);
			}).catch(function (err) {
				// Failure: re-enable so the officer can retry. A multi-group-org
				// booking that needs a group gets an inline group picker; overlaps
				// and other errors render inline — no navigation, no alert
				// (#pe-queue/59, /116).
				btn.disabled = false;
				btn.removeAttribute('aria-busy');
				if (btn.dataset.create === 'booking' && needsGroup(err)) {
					renderGroupPicker(cell, btn, params, url, err);
				} else {
					renderConflict(cell, err);
				}
			});
		});

		// Delegated event: per-date "Avslå" — reject only this sub-application.
		root.addEventListener('click', function (e) {
					var btn = e.target.closest('[data-booking-action="reject-application"]');
			if (!btn) return;
			var pop = btn.closest('[data-booking-role="dropdown"]');
			if (pop && pop.matches(':popover-open')) pop.hidePopover();
			showRejectModal({ appId: parseInt(btn.dataset.rejectApp, 10), single: true });
		});

		// Delegated event: schedule link popup
		root.addEventListener('click', function (e) {
					var link = e.target.closest('[data-booking-action="open-schedule"]');
			if (!link) return;
			e.preventDefault();
			var dateStr = link.dataset.scheduleDate || '';
			var scheduleUrl = '/?menuaction=bookingfrontend.uibuilding.schedule&id=' + app.building_id + '&backend=1&date=' + dateStr.substring(0, 10);
			window.open(scheduleUrl, '', 'width=1048,height=600,scrollbars=yes');
		});

		// Delegated event: association delete button
		root.addEventListener('click', function (e) {
			var btn = e.target.closest('[data-booking-action="delete-association"]');
			if (!btn) return;
			if (!confirm(lang('deleteAssociationConfirm'))) return;
			var assocId = btn.dataset.assocId;
			var assocType = btn.dataset.assocType;
			btn.disabled = true;
			btn.textContent = '...';
			fetch(apiUrl + '/associations/' + assocId, {
				method: 'DELETE',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ type: assocType })
			}).then(function (res) {
				if (!res.ok) throw new Error('HTTP ' + res.status);
				return res.json();
			}).then(function () {
				window.location.reload();
			}).catch(function (err) {
				btn.disabled = false;
				btn.textContent = lang('delete');
				alert(lang('error') + ': ' + err.message);
			});
		});

		// Delegated event: association activate button
		root.addEventListener('click', function (e) {
			var btn = e.target.closest('[data-booking-action="activate-association"]');
			if (!btn) return;
			if (!confirm(lang('activateAssociationConfirm'))) return;
			var assocId = btn.dataset.assocId;
			var assocType = btn.dataset.assocType;
			btn.disabled = true;
			btn.textContent = '...';
			fetch(apiUrl + '/associations/' + assocId + '/activate', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify({ type: assocType })
			}).then(function (res) {
				if (!res.ok) throw new Error('HTTP ' + res.status);
				return res.json();
			}).then(function () {
				window.location.reload();
			}).catch(function (err) {
				btn.disabled = false;
				btn.textContent = lang('activate');
				alert(lang('error') + ': ' + err.message);
			});
		});

		// Delegated event: "Godta endring" / "Avslå endring" on an element
		root.addEventListener('click', function (e) {
			var btn = e.target.closest('[data-booking-action="change-request"]');
			if (!btn) return;
			var pop = btn.closest('[data-booking-role="dropdown"]');
			if (pop && pop.matches(':popover-open')) pop.hidePopover();
			var req = changeRequests[btn.dataset.changeRef];
			if (req) showChangeRequestModal(req, btn.dataset.changeAction === 'accept');
		});

		// Documents: always shown, so the case officer can add the first one. The
		// list re-renders in place after an upload or a delete.
		html += section(lang('documents'),
			'<div id="application-documents">' + documentsHtml(data.documents || [], isCO) + '</div>' +
			(isCO ? documentUploadHtml() : ''),
			{ icon: ICONS.doc });
		bindDocuments(isCO);

		// Orders (only when articles config is enabled)
		// Aggregate all order lines by article into a single summary table (matches legacy).
		// Lines priced differently stay apart: the price the citizen chose and
		// the unit price the row shows are part of the key, so one row never
		// stands for two prices, also for lines saved without a chosen price.
		var orders = data.orders || [];
		if (app.activate_application_articles && orders.length > 0) {
			var articleMap = {};
			var grandTotal = 0;
			orders.forEach(function (order) {
				(order.lines || []).forEach(function (line) {
					var lineAmount = Number(line.amount) || 0;
					var lineTax = Number(line.tax) || 0;
					// Derive unit price from the line (amount / quantity)
					var qty = Number(line.quantity) || 1;
					var unitPrice = lineAmount / qty;
					var key = (line.article_mapping_id || line.name) + '|' +
						(line.article_price_id || '') + '|' + (line.price_label || '') + '|' +
						unitPrice.toFixed(2);
					if (!articleMap[key]) {
						articleMap[key] = {
							name: line.name,
							price_label: line.price_label || '',
							unit: line.unit,
							unit_price: 0,
							tax_per_unit: 0,
							quantity: 0,
							total: 0
						};
					}
					articleMap[key].quantity += Number(line.quantity) || 0;
					articleMap[key].total += lineAmount + lineTax;
					articleMap[key].unit_price = unitPrice;
					articleMap[key].tax_per_unit = (lineTax / qty);
					grandTotal += lineAmount + lineTax;
				});
			});

			var articleKeys = Object.keys(articleMap);
			if (articleKeys.length > 0) {
				var ordersHtml = '';
				if (isCombined) {
					ordersHtml += '<p>' + orders.length + ' ' + lang('orders') + '</p>';
				}
				ordersHtml += '<table class="booking-table ds-table" data-size="sm" data-zebra>' +
					'<thead><tr><th>' + lang('article') + '</th><th>' + lang('unit') + '</th><th class="app-show__num">' + lang('unitPrice') + '</th><th class="app-show__num">' + lang('tax') + '</th><th class="app-show__num">' + lang('quantity') + '</th><th class="app-show__num">' + lang('sum') + '</th></tr></thead><tbody>';
				articleKeys.forEach(function (key) {
					var a = articleMap[key];
					var priceCategory = a.price_label
						? '<div class="booking-paragraph ds-paragraph" data-size="sm">' + esc(lang('price_category')) + ': ' + esc(a.price_label) + '</div>'
						: '';
					ordersHtml += '<tr><td>' + esc(a.name) + priceCategory + '</td><td>' + esc(enumLabel(a.unit)) + '</td><td class="app-show__num">' + a.unit_price.toFixed(2) + '</td><td class="app-show__num">' + a.tax_per_unit.toFixed(2) + '</td><td class="app-show__num">' + a.quantity + '</td><td class="app-show__num">' + a.total.toFixed(2) + '</td></tr>';
				});
				ordersHtml += '</tbody>' +
					'<tfoot><tr><td colspan="5">' + lang('sum') + ':</td><td class="app-show__num">' + grandTotal.toFixed(2) + '</td></tr></tfoot>' +
					'</table>';
				html += section(lang('orders'), ordersHtml, { icon: ICONS.cart });
			}
		}

		// Linked elements that no date row shows ("Andre elementer"). Filled once
		// the rows are known; for a recurring app, after its preview has placed
		// the elements it carries.
		html += '<div id="other-associations-section"></div>';

		// Recurring info — async loaded section
		if (app.recurring_data) {
			html += '<div id="recurring-section">' +
				section(lang('recurring'),
					'<div class="app-show__loading-inline">' + spinner('sm') + '</div>',
					{ icon: ICONS.repeat }) +
				'</div>';
		}

		document.getElementById('application-details').innerHTML = html;

		// Load recurring preview asynchronously after initial render
		if (app.recurring_data) {
			loadRecurringPreview(app, data);
		} else {
			renderOtherAssociations(app, data, placedAssocs);
		}
	}

	// ═══════════════════════════════════════════════════════════════════
	// Documents (attachments)
	// ═══════════════════════════════════════════════════════════════════

	function documentsHtml(docs, isCO) {
		if (!docs.length) {
			return '<p class="app-show__empty">' + esc(lang('noAttachments')) + '</p>';
		}
		var html = '<table class="booking-table ds-table" data-size="sm" data-zebra>' +
			'<thead><tr><th>' + esc(lang('name')) + '</th><th>' + esc(lang('category')) + '</th>' +
			(isCO ? '<th>' + esc(lang('delete')) + '</th>' : '') + '</tr></thead><tbody>';
		docs.forEach(function (doc) {
			var nameCell = doc.download_url
				? '<a href="' + esc(doc.download_url) + '">' + esc(doc.name) + '</a>'
				: esc(doc.name);
			html += '<tr><td>' + nameCell + '</td><td>' + esc(enumLabel(doc.category)) + '</td>';
			if (isCO) {
				html += '<td><button type="button" class="booking-button ds-button" data-variant="tertiary" data-color="danger" data-size="sm"' +
					' data-booking-action="delete-document" data-doc-id="' + esc(doc.id) + '">' + esc(lang('delete')) + '</button></td>';
			}
			html += '</tr>';
		});
		return html + '</tbody></table>';
	}

	// The case officer's upload form: one file per upload.
	function documentUploadHtml() {
		return '<div class="app-show__upload-form">' +
			'<div class="booking-field ds-field" data-size="sm">' +
				'<label class="booking-label ds-label" for="application-document-file">' + esc(lang('addAttachment')) + '</label>' +
				'<div data-field="description">' + esc(lang('attachmentHint')) + '</div>' +
				'<input type="file" class="booking-input ds-input" id="application-document-file" accept="' + esc(root.dataset.attachmentAccept || '') + '">' +
			'</div>' +
			'<div class="booking-alert ds-alert" data-color="danger" role="alert" data-document-errors hidden></div>' +
			'<button type="button" class="booking-button ds-button" data-variant="secondary" data-color="accent" data-size="sm" data-booking-action="upload-document">' + esc(lang('upload')) + '</button>' +
		'</div>';
	}

	function showDocumentErrors(messages) {
		var box = root.querySelector('[data-document-errors]');
		if (!box) return;
		box.innerHTML = messages.map(function (m) {
			return '<p class="booking-paragraph ds-paragraph" data-size="sm">' + esc(m) + '</p>';
		}).join('');
		box.hidden = !messages.length;
	}

	// The messages of a failed request: the server's {errors} or {error}. A body
	// that is not JSON comes from in front of the app: a 413 there means too large.
	function documentErrorMessages(status, body) {
		if (body && body.errors) {
			return [].concat.apply([], Object.keys(body.errors).map(function (k) { return [].concat(body.errors[k]); }));
		}
		if (body && body.error) return [body.error];
		if (status === 413) return [lang('attachmentTooLarge')];
		return [lang('attachmentUploadFailed') + (status ? ' (HTTP ' + status + ')' : '')];
	}

	function sendDocumentRequest(url, options) {
		return fetch(url, Object.assign({ credentials: 'same-origin' }, options)).then(function (res) {
			if (res.ok) return res;
			return res.json().catch(function () { return null; }).then(function (body) {
				throw { messages: documentErrorMessages(res.status, body) };
			});
		}, function () {
			throw { messages: [lang('attachmentUploadFailed')] };
		});
	}

	function refreshDocuments(isCO) {
		var container = document.getElementById('application-documents');
		return fetchJson(apiUrl + '/documents').then(function (docs) {
			container.innerHTML = documentsHtml(docs || [], isCO);
		}).catch(function (err) {
			container.innerHTML = '<p class="app-show__empty">' + esc(lang('error')) + ': ' + esc(err.message) + '</p>';
		});
	}

	function bindDocuments(isCO) {
		if (!isCO) return;

		// One POST per click: the button stays disabled until the request settles,
		// so a double click lands on a disabled button.
		root.addEventListener('click', function (e) {
			var btn = e.target.closest('[data-booking-action="upload-document"]');
			if (!btn || btn.disabled) return;
			var input = document.getElementById('application-document-file');
			var file = input.files && input.files[0];
			if (!file) {
				showDocumentErrors([lang('missingFileForDocument')]);
				return;
			}
			if (file.size > Number(root.dataset.attachmentMaxBytes)) {
				showDocumentErrors([lang('attachmentTooLarge')]);
				return;
			}

			var body = new FormData();
			body.append('file', file);
			btn.disabled = true;
			btn.setAttribute('aria-busy', 'true');
			input.disabled = true;
			showDocumentErrors([]);

			sendDocumentRequest(apiUrl + '/documents', { method: 'POST', body: body }).then(function () {
				input.value = '';
				showToast(lang('attachmentUploaded'));
				return refreshDocuments(isCO);
			}, function (err) {
				showDocumentErrors(err.messages);
			}).then(function () {
				btn.disabled = false;
				btn.removeAttribute('aria-busy');
				input.disabled = false;
			});
		});

		root.addEventListener('click', function (e) {
			var btn = e.target.closest('[data-booking-action="delete-document"]');
			if (!btn || btn.disabled) return;
			if (!confirm(lang('deleteAttachmentConfirm'))) return;
			btn.disabled = true;
			showDocumentErrors([]);

			sendDocumentRequest(apiUrl + '/documents/' + encodeURIComponent(btn.dataset.docId), { method: 'DELETE' }).then(function () {
				showToast(lang('attachmentDeleted'));
				return refreshDocuments(isCO);
			}, function (err) {
				btn.disabled = false;
				showDocumentErrors(err.messages);
			});
		});
	}

	// ═══════════════════════════════════════════════════════════════════
	// Terms tab
	// ═══════════════════════════════════════════════════════════════════

	function renderTerms(app) {
		var html = '';

		// System-wide terms text (plain text from config textarea, must be escaped)
		if (app.application_terms) {
			html += '<section class="booking-card ds-card app-show__card">' + esc(app.application_terms) + '</section>';
		}

		// Regulation documents (building + resource docs)
		var regDocs = app.regulation_documents || [];
		if (regDocs.length > 0) {
			var docsHtml = '<table class="booking-table ds-table" data-size="sm" data-zebra>' +
				'<thead><tr><th>' + lang('name') + '</th></tr></thead><tbody>';
			regDocs.forEach(function (doc) {
				docsHtml += '<tr><td><a href="' + esc(doc.download_url) + '">' + esc(doc.display_name) + '</a></td></tr>';
			});
			docsHtml += '</tbody></table>';
			html += section(lang('document'), docsHtml, { icon: ICONS.doc });
		}

		// Footer text
		if (app.application_terms || regDocs.length > 0) {
			html += '<p class="app-show__terms-footer">' + esc(lang('termsFooter')) + '</p>';
		}

		// Per-application agreement requirements — intentionally unescaped.
		// This field is admin-authored rich text (via rich_text_editor), rendered
		// with |raw in legacy Twig and disable-output-escaping in legacy XSL.
		if (app.agreement_requirements) {
			html += section(lang('additionalRequirements'), app.agreement_requirements, { icon: ICONS.doc });
		}

		if (!html) {
			html = '<p class="app-show__empty">' + lang('termsAndConditions') + ': &mdash;</p>';
		}
		document.getElementById('application-terms').innerHTML = html;
	}

	// ═══════════════════════════════════════════════════════════════════
	// Internal notes tab
	// ═══════════════════════════════════════════════════════════════════

	function renderNotes(notes) {
		if (!notes || notes.length === 0) {
			document.getElementById('application-notes').innerHTML =
				'<p class="app-show__empty">' + lang('internalNotes') + ': &mdash;</p>';
			return;
		}
		var html = '';
		notes.forEach(function (note) {
			html += '<div class="app-show__comment">' +
				'<div class="app-show__comment-meta">' +
				esc(note.author_name || 'Unknown') + ' &mdash; ' + fmtDate(note.created) +
				'</div>' +
				'<div class="app-show__comment-text">' + escNl(note.content) + '</div>' +
				'</div>';
		});
		document.getElementById('application-notes').innerHTML = html;
	}

	// ═══════════════════════════════════════════════════════════════════
	// History / comments tab
	// ═══════════════════════════════════════════════════════════════════

	function renderComments(comments, app) {
		if (!comments || comments.length === 0) {
			document.getElementById('application-comments').innerHTML =
				'<p class="app-show__empty">' + lang('comments') + ': &mdash;</p>';
			return;
		}
		var isCO = app && app.toolbar && app.toolbar.case_officer_is_current_user;
		var html = '';
		comments.forEach(function (comment) {
			var typeTag = '';
			if (comment.type && comment.type !== 'comment') {
				// A catering change by the applicant (GH #1425) comes with its tag already translated.
				typeTag = ' <span class="booking-tag ds-tag" data-color="neutral">' + esc(comment.type_label || comment.type) + '</span>';
			}
			// The element the comment is about (ref #1392), and for the case officer a
			// reply on that same element through the comment modal.
			var elementTag = '';
			var replyOnElement = '';
			if (comment.element) {
				elementTag = ' ' + commentElementTag(comment.element);
				if (isCO && comment.element.exists) {
					replyOnElement = '<div><button type="button" class="booking-button ds-button" data-variant="tertiary" data-size="sm" data-booking-action="comment-modal" data-element-ref="' +
						esc(comment.element.type + ':' + comment.element.id) + '">' + ICONS.reply + esc(lang('replyOnThisTime')) + '</button></div>';
				}
			}
			html += '<div class="app-show__comment">' +
				'<div class="app-show__comment-meta">' +
				esc(comment.author || comment.name || 'System') + ' &mdash; ' + fmtDate(comment.time) +
				typeTag + elementTag +
				'</div>' +
				'<div class="app-show__comment-text">' + escNl(comment.comment) + '</div>' +
				replyOnElement +
				'</div>';
		});
		document.getElementById('application-comments').innerHTML = html;
	}

	// ═══════════════════════════════════════════════════════════════════
	// Recurring preview (async)
	// ═══════════════════════════════════════════════════════════════════

	function loadRecurringPreview(app, data, lastResult) {
		fetchJson(apiUrl + '/recurring-preview').then(function (preview) {
			renderRecurringSection(app, preview, data, lastResult);
		}).catch(function (err) {
			var el = document.getElementById('recurring-section');
			if (el) {
				el.innerHTML = section(lang('recurring'),
					'<p class="app-show__empty">' + lang('error') + ': ' + esc(err.message) + '</p>',
					{ icon: ICONS.repeat });
			}
			// Without the preview no element is placed: list them all.
			renderOtherAssociations(app, data, {});
		});
	}

	function renderRecurringSection(app, preview, data, lastResult) {
		var el = document.getElementById('recurring-section');
		if (!el) return;

		var isCO = app.toolbar && app.toolbar.case_officer_is_current_user;
		var counts = preview.counts || {};
		var items = preview.items || [];
		var season = preview.season_info;
		var html = '';

		// Season info alert
		if (season) {
			html += '<div class="booking-alert ds-alert app-show__alert" data-color="info">' +
				'<p class="booking-paragraph ds-paragraph">' + esc(lang('season')) + ': <strong>' + esc(season.name) + '</strong> (' +
				esc(season.from_) + ' — ' + esc(season.to_) + ')</p>' +
				'</div>';
		}

		// Recurring badges
		html += '<div class="app-show__recurring-badges">';
		html += '<span class="booking-tag ds-tag" data-color="accent">' +
			esc(lang('interval')) + ': ' + esc(preview.interval_weeks) + ' ' + esc(lang('weeks')) + '</span>';
		if (items.length > 0) {
			html += '<span class="booking-tag ds-tag" data-color="accent">' +
				esc(items[0].day_name) + '</span>';
		}
		html += '<span class="booking-tag ds-tag" data-color="neutral">' +
			esc(counts.total) + ' ' + esc(lang('dates')) + '</span>';
		if (counts.existing > 0) {
			html += '<span class="booking-tag ds-tag" data-color="success">' +
				esc(counts.existing) + ' ' + esc(lang('dateCreated')).replace(/^- | -$/g, '') + '</span>';
		}
		if (counts.conflict > 0) {
			html += '<span class="booking-tag ds-tag" data-color="danger">' +
				esc(counts.conflict) + ' ' + esc(lang('collision')) + '</span>';
		}

		// Create button — sits on the same row as the tags, pushed to the right
		if (counts.creatable > 0 && isCO) {
			var btnLabel = counts.conflict > 0
				? lang('createNonConflictingAllocations')
				: lang('createAllAllocations');
			html += '<button class="booking-button ds-button app-show__recurring-create" data-variant="secondary" type="button" data-color="neutral" data-size="sm" id="recurring-create-btn">' +
				esc(btnLabel) + ' <span class="booking-badge ds-badge" data-color="neutral" data-count="' + esc(counts.creatable) + '"></span></button>';
		} else if (counts.creatable === 0 && counts.existing > 0 && !counts.inactive) {
			// Not with a deactivated date: "all created" would be false beside the
			// reactivate button below.
			html += '<button type="button" class="booking-button ds-button app-show__recurring-create" data-variant="secondary" data-color="neutral" data-size="sm" disabled>' +
				esc(lang('allAllocationsCreated')) + '</button>';
		} else if (!isCO && counts.creatable > 0) {
			html += '<button type="button" class="booking-button ds-button app-show__recurring-create" data-variant="secondary" data-color="neutral" data-size="sm" disabled title="' + esc(lang('notCaseOfficerWarning')) + '">' +
				esc(lang('createAllAllocations')) + ' <span class="booking-badge ds-badge" data-color="neutral" data-count="' + esc(counts.creatable) + '"></span></button>';
		}

		// Reactivate button — for the dates whose own element is deactivated, which
		// the create button leaves alone (counts.inactive). Like the "Aktiver" of
		// a row, case officer only and in every application status.
		if (counts.inactive > 0 && isCO) {
			html += '<button class="booking-button ds-button app-show__recurring-create" data-variant="secondary" type="button" data-color="neutral" data-size="sm" id="recurring-reactivate-btn">' +
				esc(lang('reactivate')) + ' <span class="booking-badge ds-badge" data-color="neutral" data-count="' + esc(counts.inactive) + '"></span></button>';
		}
		html += '</div>';

		// Show summary from the last create action (persists across re-renders)
		html += '<div id="recurring-summary">';
		if (lastResult) {
			if (lastResult.created && lastResult.created.length > 0) {
				html += '<div class="booking-alert ds-alert app-show__alert" data-color="success"><p class="booking-paragraph ds-paragraph">' +
					esc(lastResult.created.length) + ' ' + esc(lang('successfullyCreated')) + '</p></div>';
			}
			if (lastResult.failed && lastResult.failed.length > 0) {
				html += '<div class="booking-alert ds-alert app-show__alert" data-color="danger"><p class="booking-paragraph ds-paragraph">' +
					esc(lastResult.failed.length) + ' ' + esc(lang('collision')) + '</p></div>';
			}
		}
		html += '</div>';

		// Preview table. Linked elements that match no occurrence exactly come in
		// their own key (outside_series, never part of items or the counts) and are
		// merged in by start, tagged "Utenfor serien".
		var outside = preview.outside_series || [];
		var placed = {};
		if (items.length > 0 || outside.length > 0) {
			html += '<table class="booking-table ds-table" data-size="sm" data-zebra id="recurring-table">' +
				'<thead><tr>' +
				'<th>' + esc(lang('dates')) + '</th>' +
				'<th>' + lang('from') + ' - ' + lang('to') + '</th>' +
				'<th>' + esc(lang('resources')) + '</th>' +
				'<th>' + esc(lang('status')) + '</th>' +
				'<th>' + esc(lang('handling')) + '</th>' +
				'</tr></thead><tbody>';

			// Sort is stable, and occurrences go in first: an occurrence stays
			// ahead of an element with the same start.
			var rows = items.map(function (item) { return { from: item.from_, item: item }; })
				.concat(outside.map(function (a) { return { from: a.from_, outside: a }; }));
			rows.sort(function (x, y) {
				var fx = String(x.from || '').substring(0, 16), fy = String(y.from || '').substring(0, 16);
				return fx < fy ? -1 : (fx > fy ? 1 : 0);
			});

			rows.forEach(function (row) {
				if (row.outside) {
					var a = row.outside;
					placed[assocRef(a)] = true;
					html += '<tr>';
					html += '<td>' + esc(a.day_name) + ' ' + esc(a.date_display) + '</td>';
					html += '<td>' + esc(a.time_display) + '</td>';
					html += '<td>&mdash;</td>';
					html += '<td><span class="booking-tag ds-tag" data-color="warning">' + esc(lang('outsideSeries')) + '</span>' + assocTagsHtml([a]) + '</td>';
					html += '<td>' + assocActionsHtml([a], isCO) + '</td>';
					html += '</tr>';
					return;
				}

				var item = row.item;
				html += '<tr>';
				html += '<td>' + esc(item.day_name) + ' ' + esc(item.date_display) + '</td>';
				html += '<td>' + esc(item.time_display) + '</td>';
				html += '<td>' + esc(item.resource_display) + '</td>';

				// Status column. The elements placed on this occurrence (also after
				// their time was changed) stand in for "Opprettet"; a collision or "not
				// yet created" keeps its tag above them. An existing occurrence shows
				// a collision with anything but its own elements (collision_foreign).
				var elements = item.associations || [];
				function collisionHtml(details) {
					var text = conflictText(details);
					return '<span class="booking-tag ds-tag" data-color="danger">' + esc(lang('collision')) + '</span>' +
						(text ? ' <span class="app-show__conflict-text">' + esc(text) + '</span>' : '');
				}
				if (item.exists && elements.length) {
					html += '<td>' + (item.collision_foreign ? collisionHtml(item.collision_foreign_details) : '') +
						assocTagsHtml(elements, item) + '</td>';
				} else if (item.exists) {
					html += '<td><span class="booking-tag ds-tag" data-color="success">' + esc(lang('dateCreated')).replace(/^- | -$/g, '') + '</span></td>';
				} else if (item.has_conflict) {
					html += '<td>' + collisionHtml(item.conflict_details) + assocTagsHtml(elements, item) + '</td>';
				} else {
					html += '<td><span class="booking-tag ds-tag" data-color="neutral">' + esc(lang('notYetCreated')) + '</span>' + assocTagsHtml(elements, item) + '</td>';
				}

				// Action column: the elements placed on this occurrence, then the
				// schedule link for a conflict.
				elements.forEach(function (a) { placed[assocRef(a)] = true; });
				var actionHtml = assocActionsHtml(elements, isCO);
				if (item.exists && !elements.length) {
					// A preview without associations: link the allocation as before.
					actionHtml = '<a class="booking-button ds-button" data-variant="secondary" data-color="neutral" data-size="sm" href="/?menuaction=booking.uiallocation.edit&id=' + esc(item.allocation_id) + '">' + esc(lang('show')) + '</a>';
				} else if (item.has_conflict || item.collision_foreign) {
					actionHtml += (actionHtml ? ' ' : '') + '<a class="booking-button ds-button" data-variant="secondary" data-color="neutral" data-size="sm" href="' + esc(item.schedule_link) + '" target="_blank">' + esc(lang('schedule')) + '</a>';
				}
				html += '<td>' + (actionHtml || '&mdash;') + '</td>';

				html += '</tr>';
			});

			html += '</tbody></table>';
		}

		el.innerHTML = section(lang('recurring'), html, { icon: ICONS.repeat });
		renderOtherAssociations(app, data, placed);

		// Create button handler
		var createBtn = document.getElementById('recurring-create-btn');
		if (createBtn) {
			createBtn.addEventListener('click', function () {
				createBtn.disabled = true;
				createBtn.textContent = lang('creatingAllocations') + '...';

				postJson(apiUrl + '/create-recurring-allocations').then(function (result) {
					return refreshToolbar(app).then(function () {
						// Refresh the section, passing result so the summary persists
						loadRecurringPreview(app, data, result);
					});
				}).catch(function (err) {
					createBtn.disabled = false;
					createBtn.textContent = lang('createAllAllocations');
					alert(lang('error') + ': ' + err.message);
				});
			});
		}

		// Reactivate button handler. One request per element, the one the "Aktiver"
		// of its row sends, so each is allowed or refused exactly as that action
		// would be. The elements are the ones this page shows: an inactive_only
		// date holds no active element (that would make it `exists`), so these are
		// all of its elements, of any type. No collision test, as on the row.
		var reactivateBtn = document.getElementById('recurring-reactivate-btn');
		if (reactivateBtn) {
			reactivateBtn.addEventListener('click', function () {
				var elements = [];
				items.forEach(function (item) {
					if (!item.inactive_only) return;
					(item.associations || []).forEach(function (a) {
						if (!isAssocActive(a)) elements.push(a);
					});
				});

				reactivateBtn.disabled = true;
				reactivateBtn.textContent = '...';

				var failed = 0, firstError = '';
				elements.reduce(function (chain, a) {
					return chain.then(function () {
						return postJsonBody(apiUrl + '/associations/' + a.id + '/activate', { type: a.type })
							.catch(function (err) {
								failed++;
								firstError = firstError || err.message;
							});
					});
				}, Promise.resolve()).then(function () {
					if (failed) alert(lang('error') + ' (' + failed + '): ' + firstError);
					// As after the row's "Aktiver": the page shows the real state, also after a failure
					window.location.reload();
				});
			});
		}
	}

	// ═══════════════════════════════════════════════════════════════════
	// Hospitality orders tab
	// ═══════════════════════════════════════════════════════════════════

	var _hospOrdersHospitalities = []; // cached for create modal
	var _hospOrdersAppIds = []; // the related applications the tab lists orders for

	// Total order count on the tab button, using the same booking-badge idiom as the
	// recurring section. Like those call sites, no badge is rendered at zero.
	// The digit comes from content:attr(data-count) in the design system CSS, so
	// data-count is the value — the button's text content never carries it.
	function setHospitalityTabBadge(count) {
		var tabBtn = document.getElementById('tab-btn-hospitality-orders');
		if (!tabBtn) return;

			var badge = tabBtn.querySelector('[data-booking-role="order-count"]');
		if (!count) {
			if (badge) badge.remove();
			return;
		}
		if (!badge) {
			badge = document.createElement('span');
				badge.className = 'booking-badge ds-badge';
				badge.setAttribute('data-booking-role', 'order-count');
			badge.setAttribute('data-color', 'neutral');
			tabBtn.appendChild(document.createTextNode(' '));
			tabBtn.appendChild(badge);
		}
		badge.setAttribute('data-count', count);
	}

	function renderHospitalityOrders(data) {
		var container = document.getElementById('application-hospitality-orders');
		var tabBtn = document.getElementById('tab-btn-hospitality-orders');
		if (!container) return;

		var hospOrdersUrl = root.dataset.hospitalityOrdersUrl;
		if (!hospOrdersUrl) return;
		hospOrdersUrl = hospOrdersUrl.split('?')[0];

		var app = data.application;

		// First: check if any active hospitalities serve this application's resources
		fetchJson(apiUrl + '/hospitalities').then(function (hospitalities) {
			if (!hospitalities || hospitalities.length === 0) {
				// No hospitalities — hide tab entirely
				if (tabBtn) tabBtn.hidden = true;
				return;
			}

			_hospOrdersHospitalities = hospitalities;

			// Show the tab button
			if (tabBtn) tabBtn.hidden = false;

			// Collect all application IDs
			var related = data.related || [];
			var appIds = [];
			if (related.length > 1) {
				related.forEach(function (rel) { appIds.push(rel.id); });
			} else {
				appIds.push(app.id);
			}
			_hospOrdersAppIds = appIds;

			// Build query string
			var queryParts = appIds.map(function (id) {
				return 'application_id[]=' + encodeURIComponent(id);
			});
			var url = hospOrdersUrl + '?' + queryParts.join('&');

			container.innerHTML = '<div class="app-show__loading-inline">' + spinner('sm') + '</div>';

			fetchJson(url).then(function (orders) {
				var html = '';

				setHospitalityTabBadge((orders || []).length);

				// Create order button
				html += '<div class="hosp-show__tab-actions" style="margin-bottom:0.75rem">' +
					'<button type="button" class="booking-button ds-button" data-variant="primary" data-color="accent" data-booking-action="create-hospitality-order">' +
					esc(lang('createHospitalityOrderForApplication')) + '</button></div>';

				html += '<div id="application-hospitality-orders-list"></div>';
				container.innerHTML = html;

				new HospitalityOrderList(document.getElementById('application-hospitality-orders-list'), {
					orders: orders,
					lang: lang,
					columns: { application: false, hospitality: true },
					emptyText: lang('noOrders'),
					applicationId: parseInt(root.dataset.applicationId, 10)
				});
			}).catch(function (err) {
				container.innerHTML = '<p class="app-show__empty">' + esc(lang('error')) + ': ' + esc(err.message) + '</p>';
			});
		}).catch(function () {
			// Endpoint failed — hide tab
			if (tabBtn) tabBtn.hidden = true;
		});
	}

	// Create hospitality order from application page
	root.addEventListener('click', function (e) {
		if (!e.target.closest('[data-booking-action="create-hospitality-order"]')) return;

		var app = null;
		// Extract current application ID from the URL
		var appId = parseInt(root.dataset.applicationId, 10);

		var hospitalityBaseUrl = root.dataset.hospitalityBaseUrl;
		if (hospitalityBaseUrl) hospitalityBaseUrl = hospitalityBaseUrl.split('?')[0];

		var applicationsBaseUrl = root.dataset.applicationsBaseUrl;
		if (applicationsBaseUrl) applicationsBaseUrl = applicationsBaseUrl.split('?')[0];

		var ordersStoreUrl = root.dataset.hospitalityOrdersUrl;
		if (ordersStoreUrl) ordersStoreUrl = ordersStoreUrl.split('?')[0];

		// The kitchen's opening hours (seasons and the server setting), read as the citizen dialog does
		var seasonsBaseUrl = root.dataset.seasonsBaseUrl;
		if (seasonsBaseUrl) seasonsBaseUrl = seasonsBaseUrl.split('?')[0];

		var serverSettingsUrl = root.dataset.serverSettingsUrl;
		if (serverSettingsUrl) serverSettingsUrl = serverSettingsUrl.split('?')[0];

		HospitalityOrderModal.open({
			applicationId: appId,
			hospitalities: _hospOrdersHospitalities,
			ordersStoreUrl: ordersStoreUrl,
			applicationsBaseUrl: applicationsBaseUrl,
			deliveryLocationsBaseUrl: hospitalityBaseUrl,
			seasonsBaseUrl: seasonsBaseUrl,
			serverSettingsUrl: serverSettingsUrl,
			lang: lang,
			esc: esc,
			fetchJson: fetchJson,
			postJson: postJsonBody,
			showModal: showModal,
			closeModal: closeModal,
			showToast: showToast,
			onSuccess: function () {
				// Re-fetch and re-render the hospitality orders tab
				// We need to pass data again — simplest: just reload
				var container = document.getElementById('application-hospitality-orders');
				if (container) {
					container.innerHTML = '<div class="app-show__loading-inline">' + spinner('sm') + '</div>';
				}
				var hospOrdersUrl = root.dataset.hospitalityOrdersUrl.split('?')[0];
				// Same applications the first render listed, not just this one —
				// otherwise a combined group loses its siblings' orders (and the
				// tab badge with them) until the page is reloaded.
				var appIds = _hospOrdersAppIds.length ? _hospOrdersAppIds : [appId];
				var queryParts = appIds.map(function (id) {
					return 'application_id[]=' + encodeURIComponent(id);
				});
				fetchJson(hospOrdersUrl + '?' + queryParts.join('&')).then(function (orders) {
					setHospitalityTabBadge((orders || []).length);
					if (container) {
						var html = '<div class="hosp-show__tab-actions" style="margin-bottom:0.75rem">' +
							'<button type="button" class="booking-button ds-button" data-variant="primary" data-color="accent" data-size="sm" data-booking-action="create-hospitality-order">' +
							esc(lang('createHospitalityOrderForApplication')) + '</button></div>' +
							'<div id="application-hospitality-orders-list"></div>';
						container.innerHTML = html;
						new HospitalityOrderList(document.getElementById('application-hospitality-orders-list'), {
							orders: orders,
							lang: lang,
							columns: { application: false, hospitality: true },
							emptyText: lang('noOrders'),
							applicationId: appId
						});
					}
				});

				// A newly created order is 'pending', so it LOCKS accept. The
				// gating count is captured server-side at page load, so re-fetch
				// the application and re-render the toolbar — same remedy as the
				// create-allocations handler above, for the same reason.
				// renderToolbar only reads .toolbar, and the local `app` in this
				// handler is null, so render straight from the fresh payload.
				fetchJson(apiUrl).then(function (freshApp) {
					if (freshApp && freshApp.toolbar) {
						renderToolbar(freshApp);
					}
				}).catch(function () {
					// Non-fatal: leave the toolbar as-is if the refresh fails.
				});
			}
		});
	});

	// ═══════════════════════════════════════════════════════════════════
	// Modal system
	// ═══════════════════════════════════════════════════════════════════

	function showModal(id, title, bodyHtml, footerHtml) {
		var existing = document.getElementById(id);
		if (existing) existing.remove();

		var dlg = document.createElement('dialog');
		dlg.id = id;
		dlg.className = 'booking-dialog ds-dialog app-show__dialog';
		dlg.innerHTML =
			'<button type="button" class="app-show__dialog-close" data-command="close" data-modal-close aria-label="' + esc(lang('cancel')) + '"></button>' +
			'<div class="booking-dialog__block ds-dialog__block"><h2 class="booking-heading ds-heading" data-size="sm">' + esc(title) + '</h2></div>' +
			'<div class="booking-dialog__block ds-dialog__block">' + bodyHtml + '</div>' +
			'<div class="booking-dialog__block ds-dialog__block app-show__dialog-footer">' + footerHtml + '</div>';

		document.body.appendChild(dlg);

		// Close handlers: backdrop click + any [data-modal-close]; remove on close.
		dlg.addEventListener('click', function (e) {
			if (e.target === dlg || e.target.closest('[data-modal-close]')) closeModal(id);
		});
		dlg.addEventListener('close', function () { dlg.remove(); });

		if (typeof dlg.showModal === 'function') dlg.showModal();

		// Focus first input
		var firstInput = dlg.querySelector('textarea, select, input');
		if (firstInput) setTimeout(function () { firstInput.focus(); }, 50);

		return dlg;
	}

	function closeModal(id) {
		var dlg = document.getElementById(id);
		if (!dlg) return;
		if (dlg.open) dlg.close(); // 'close' listener removes it
		else dlg.remove();
	}

	// ── Comment modal (reply to applicant) ─────────────────────────────

	// elementRef ("allocation:123") preselects the element the reply is about.
	function showCommentModal(elementRef) {
		var regarding = '';
		if (commentElements.length) {
			var options = '<option value="">' + esc(lang('wholeApplication')) + '</option>';
			commentElements.forEach(function (a) {
				var ref = assocRef(a);
				// The id tells apart elements of one type at the same time, as the
				// page's own element tags do ("Tildeling #498388").
				var label = enumLabel(a.type) + ' #' + a.id + ' · ' + elementTimeText(a.from_, a.to_) +
					(isAssocActive(a) ? '' : ' · ' + lang('inactive'));
				options += '<option value="' + esc(ref) + '"' + (ref === elementRef ? ' selected' : '') + '>' + esc(label) + '</option>';
			});
			regarding = '<div class="booking-field ds-field" data-size="sm">' +
				'<label class="booking-label ds-label" for="modal-comment-element">' + esc(lang('commentRegarding')) + '</label>' +
				'<select id="modal-comment-element" class="booking-input ds-input">' + options + '</select></div>';
		}
		var body = regarding + '<div class="booking-field ds-field" data-size="sm">' +
			'<label class="booking-label ds-label" for="modal-comment-text">' + esc(lang('writeReplyToApplicant')) + '</label>' +
			'<textarea id="modal-comment-text" class="booking-input ds-input" rows="5"></textarea></div>';
		var footer = '<button type="button" class="booking-button ds-button" data-variant="secondary" data-color="neutral" data-modal-close>' + esc(lang('cancel')) + '</button>' +
			'<button type="button" class="booking-button ds-button" data-variant="primary" data-color="success" id="modal-comment-submit">' + esc(lang('send')) + '</button>';

		showModal('comment-dialog', lang('sendReplyToApplicant'), body, footer);

		document.getElementById('modal-comment-submit').addEventListener('click', function () {
			var text = document.getElementById('modal-comment-text').value.trim();
			if (!text) return;
			var btn = this;
			btn.disabled = true;
			btn.textContent = '...';

			var payload = { comment: text };
			var elementSelect = document.getElementById('modal-comment-element');
			if (elementSelect && elementSelect.value) {
				var parts = elementSelect.value.split(':');
				payload.element_type = parts[0];
				payload.element_id = Number(parts[1]);
			}

			postJsonBody(apiUrl + '/comment', payload).then(function () {
				closeModal('comment-dialog');
				showToast(lang('commentSent'));
				setTimeout(function () { window.location.reload(); }, 800);
			}).catch(function (err) {
				btn.disabled = false;
				btn.textContent = lang('send');
				alert(lang('error') + ': ' + err.message);
			});
		});
	}

	// ── Internal note modal ────────────────────────────────────────────

	function showInternalNoteModal() {
		var body = '<div class="booking-field ds-field" data-size="sm">' +
			'<label class="booking-label ds-label" for="modal-note-text">' + esc(lang('noteContent')) + '</label>' +
			'<textarea id="modal-note-text" class="booking-input ds-input" rows="5"></textarea></div>';
		var footer = '<button type="button" class="booking-button ds-button" data-variant="secondary" data-color="neutral" data-modal-close>' + esc(lang('cancel')) + '</button>' +
			'<button type="button" class="booking-button ds-button" data-variant="primary" data-color="success" id="modal-note-submit">' + esc(lang('send')) + '</button>';

		showModal('note-dialog', lang('createInternalNote'), body, footer);

		document.getElementById('modal-note-submit').addEventListener('click', function () {
			var text = document.getElementById('modal-note-text').value.trim();
			if (!text) return;
			var btn = this;
			btn.disabled = true;
			btn.textContent = '...';

			postJsonBody(apiUrl + '/internal-note', { content: text }).then(function () {
				closeModal('note-dialog');
				showToast(lang('noteSaved'));
				setTimeout(function () { window.location.reload(); }, 800);
			}).catch(function (err) {
				btn.disabled = false;
				btn.textContent = lang('send');
				alert(lang('error') + ': ' + err.message);
			});
		});
	}

	// ── Accept modal ───────────────────────────────────────────────────

	function showAcceptModal() {
		var body = '<div class="booking-field ds-field" data-size="sm">' +
			'<label class="booking-label ds-label" for="modal-accept-text">' + esc(lang('acceptanceMessage')) + '</label>' +
			'<textarea id="modal-accept-text" class="booking-input ds-input" rows="4" placeholder="' + esc(lang('optional')) + '"></textarea></div>' +
			'<div class="booking-field ds-field" data-size="sm"><input type="checkbox" class="booking-input ds-input" id="modal-accept-email" checked>' +
			'<label class="booking-label ds-label" for="modal-accept-email">' + esc(lang('sendEmailToApplicant')) + '</label></div>';
		var footer = '<button type="button" class="booking-button ds-button" data-variant="secondary" data-color="neutral" data-modal-close>' + esc(lang('cancel')) + '</button>' +
			'<button type="button" class="booking-button ds-button" data-variant="primary" data-color="success" id="modal-accept-submit">' + esc(lang('approve')) + '</button>';

		showModal('accept-dialog', lang('acceptApplication'), body, footer);

		document.getElementById('modal-accept-submit').addEventListener('click', function () {
			var btn = this;
			btn.disabled = true;
			btn.textContent = '...';

			var message = document.getElementById('modal-accept-text').value.trim();
			var sendEmail = document.getElementById('modal-accept-email').checked;

			postJsonBody(apiUrl + '/accept', { message: message, send_email: sendEmail }).then(function () {
				closeModal('accept-dialog');
				showToast(lang('applicationAccepted'));
				setTimeout(function () { window.location.reload(); }, 800);
			}).catch(function (err) {
				btn.disabled = false;
				btn.textContent = lang('approve');
				alert(lang('error') + ': ' + err.message);
			});
		});
	}

	// ── Change request modal (Godta endring / Avslå endring) ───────────

	// The applicant's request for a new time on one element. Accepting moves the
	// element to that time once the server has checked it against everything else
	// on the resources; a refusal is shown here, nothing is written and the
	// request stays open. Rejecting keeps the element's time. Neither notifies
	// the applicant.
	function showChangeRequestModal(req, accept) {
		var dialogId = 'change-request-dialog';
		var times = defGrid(
			field(enumLabel(req.element_type), '#' + req.element_id) +
			field(lang('currentTime'), fmtDate(req.old_from_) + ' – ' + minuteKey(req.old_to_).substring(11)) +
			field(lang('changeRequestedTime'), fmtDate(req.new_from_) + ' – ' + minuteKey(req.new_to_).substring(11))
		);
		var body = '<div class="booking-alert ds-alert" data-color="danger" role="alert" id="modal-change-error" hidden></div>' +
			'<p class="booking-paragraph ds-paragraph" data-size="sm">' + esc(changeLang(accept ? 'acceptChangeHelp' : 'rejectChangeHelp', req)) + '</p>' +
			times +
			(accept && req.price_review
				? '<div class="booking-alert ds-alert" data-color="warning"><p class="booking-paragraph ds-paragraph">' + esc(changeLang('changePriceNotRecalculated', req)) + '</p></div>'
				: '');
		var label = lang(accept ? 'acceptChange' : 'rejectChange');
		var footer = '<button type="button" class="booking-button ds-button" data-variant="secondary" data-color="neutral" data-modal-close>' + esc(lang('cancel')) + '</button>' +
			'<button type="button" class="booking-button ds-button" data-variant="primary" data-color="' + (accept ? 'success' : 'danger') + '" id="modal-change-submit">' + esc(label) + '</button>';

		showModal(dialogId, label, body, footer);

		document.getElementById('modal-change-submit').addEventListener('click', function () {
			var btn = this;
			var errorBox = document.getElementById('modal-change-error');
			errorBox.hidden = true;
			btn.disabled = true;
			btn.textContent = '...';

			postJsonBody(apiUrl + '/change-requests/' + encodeURIComponent(req.id) + '/' + (accept ? 'accept' : 'reject'), {}).then(function (result) {
				closeModal(dialogId);
				var done = !accept ? lang('changeRejected')
					: req.element_type === 'allocation' ? lang('changeAppliedAllocation')
					: result && result.application_date_shared ? lang('changeAppliedSharedApplicationDate')
					: (result && result.application_date_id == null ? lang('changeAppliedWithoutApplicationDate') : lang('changeAccepted'));
				showToast(done);
				setTimeout(function () { window.location.reload(); }, 800);
			}).catch(function (err) {
				btn.disabled = false;
				btn.textContent = label;
				errorBox.innerHTML = '<p class="booking-paragraph ds-paragraph" data-size="sm">' + esc(err.message) + '</p>';
				errorBox.hidden = false;
			});
		});
	}

	// ── Reject modal ───────────────────────────────────────────────────

	// opts.appId + opts.single → reject only that sub-application (no cascade to the
	// combined-cart siblings). No opts → reject this application and its whole group.
	function showRejectModal(opts) {
		opts = opts || {};
		var single = !!opts.single;
		var targetId = opts.appId || null;
		var rejectUrl = targetId
			? apiUrl.replace(/\/\d+$/, '/' + targetId) + '/reject'
			: apiUrl + '/reject';
		var title = single && targetId
			? lang('rejectApplication') + ' #' + targetId
			: lang('rejectApplication');

		var body = '<div class="booking-field ds-field" data-size="sm">' +
			'<label class="booking-label ds-label" for="modal-reject-text">' + esc(lang('rejectionReason')) + ' *</label>' +
			'<textarea id="modal-reject-text" class="booking-input ds-input" rows="4" required aria-describedby="modal-reject-error"></textarea>' +
			'<p id="modal-reject-error" class="booking-validation-message ds-validation-message" data-color="danger" hidden>' + esc(lang('rejectionReasonRequired')) + '</p></div>' +
			'<div class="booking-field ds-field" data-size="sm"><input type="checkbox" class="booking-input ds-input" id="modal-reject-email" checked>' +
			'<label class="booking-label ds-label" for="modal-reject-email">' + esc(lang('sendEmailToApplicant')) + '</label></div>';
		var footer = '<button type="button" class="booking-button ds-button" data-variant="secondary" data-color="neutral" data-modal-close>' + esc(lang('cancel')) + '</button>' +
			'<button type="button" class="booking-button ds-button" data-variant="primary" data-color="danger" id="modal-reject-submit">' + esc(lang('rejectBtn')) + '</button>';

		showModal('reject-dialog', title, body, footer);

		document.getElementById('modal-reject-submit').addEventListener('click', function () {
			var textarea = document.getElementById('modal-reject-text');
			var text = textarea.value.trim();
			var error = document.getElementById('modal-reject-error');
			error.hidden = !!text;
			if (!text) {
				textarea.setAttribute('aria-invalid', 'true');
				textarea.focus();
				return;
			}
			textarea.removeAttribute('aria-invalid');
			var btn = this;
			btn.disabled = true;
			btn.textContent = '...';

			var sendEmail = document.getElementById('modal-reject-email').checked;

			postJsonBody(rejectUrl, { reason: text, send_email: sendEmail, single: single }).then(function () {
				closeModal('reject-dialog');
				showToast(lang('applicationRejected'));
				setTimeout(function () { window.location.reload(); }, 800);
			}).catch(function (err) {
				btn.disabled = false;
				btn.textContent = lang('rejectBtn');
				alert(lang('error') + ': ' + err.message);
			});
		});
	}

	// ── Messenger modal ───────────────────────────────────────────────

	function showMessengerModal() {
		var body = '<div class="booking-field ds-field" data-size="sm">' +
			'<label class="booking-label ds-label" for="modal-messenger-subject">' + esc(lang('subject')) + '</label>' +
			'<input type="text" id="modal-messenger-subject" class="booking-input ds-input"></div>' +
			'<div class="booking-field ds-field" data-size="sm">' +
			'<label class="booking-label ds-label" for="modal-messenger-content">' + esc(lang('message')) + '</label>' +
			'<textarea id="modal-messenger-content" class="booking-input ds-input" rows="5"></textarea></div>';
		var footer = '<button type="button" class="booking-button ds-button" data-variant="secondary" data-color="neutral" data-modal-close>' + esc(lang('cancel')) + '</button>' +
			'<button type="button" class="booking-button ds-button" data-variant="primary" data-color="success" id="modal-messenger-submit">' + esc(lang('send')) + '</button>';

		showModal('messenger-dialog', lang('sendMessageToCaseOfficer'), body, footer);

		document.getElementById('modal-messenger-submit').addEventListener('click', function () {
			var subject = document.getElementById('modal-messenger-subject').value.trim();
			var content = document.getElementById('modal-messenger-content').value.trim();
			if (!content) {
				document.getElementById('modal-messenger-content').focus();
				return;
			}
			var btn = this;
			btn.disabled = true;
			btn.textContent = '...';

			postJsonBody(apiUrl + '/message', { subject: subject, content: content }).then(function () {
				closeModal('messenger-dialog');
				showToast(lang('messageSent'));
			}).catch(function (err) {
				btn.disabled = false;
				btn.textContent = lang('send');
				alert(lang('error') + ': ' + err.message);
			});
		});
	}

	// ── Change case officer modal ──────────────────────────────────────

	function showChangeUserModal() {
		var body = '<div class="booking-field ds-field" data-size="sm">' +
			'<label class="booking-label ds-label" for="modal-user-select">' + esc(lang('selectCaseOfficer')) + '</label>' +
			'<select id="modal-user-select" class="booking-input ds-input">' +
			'<option value="">' + esc(lang('loading')) + '...</option></select></div>';
		var footer = '<button type="button" class="booking-button ds-button" data-variant="secondary" data-color="neutral" data-modal-close>' + esc(lang('cancel')) + '</button>' +
			'<button type="button" class="booking-button ds-button" data-variant="primary" data-color="accent" id="modal-user-submit" disabled>' + esc(lang('send')) + '</button>';

		showModal('user-dialog', lang('changeCaseOfficer'), body, footer);

		var select = document.getElementById('modal-user-select');
		var submitBtn = document.getElementById('modal-user-submit');

		fetchJson(apiUrl + '/user-list').then(function (users) {
			select.innerHTML = '<option value="">-- ' + esc(lang('selectCaseOfficer')) + ' --</option>';
			users.forEach(function (u) {
				select.innerHTML += '<option value="' + esc(u.id) + '">' + esc(u.name) + '</option>';
			});
			submitBtn.disabled = false;
		}).catch(function (err) {
			select.innerHTML = '<option value="">' + esc(lang('error')) + '</option>';
		});

		submitBtn.addEventListener('click', function () {
			var userId = parseInt(select.value, 10);
			if (!userId) return;

			var btn = this;
			btn.disabled = true;
			btn.textContent = '...';

			postJsonBody(apiUrl + '/reassign', { user_id: userId }).then(function () {
				closeModal('user-dialog');
				showToast(lang('caseOfficerChanged'));
				setTimeout(function () { window.location.reload(); }, 800);
			}).catch(function (err) {
				btn.disabled = false;
				btn.textContent = lang('send');
				alert(lang('error') + ': ' + err.message);
			});
		});
	}

})();
