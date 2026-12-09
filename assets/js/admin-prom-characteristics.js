/**
 * «Prom.ua» block in the product editor: category picker and characteristics.
 *
 * An empty field follows the mapping; anything chosen is set by hand. The
 * status of each row and the counters follow the fields as they change.
 */
/* global jQuery */
(function ($) {
	'use strict';

	var cfg = window.f2000csPromChars || {};
	var states = cfg.states || {};
	var i18n = cfg.i18n || {};
	var values = cfg.values || {};
	var MAPPED_CATEGORY = values.mappedCategory || 'map';
	var DO_NOT_SEND = values.doNotSend || '__off';

	function rowState($tr) {
		if ($tr.attr('data-state') === 'axis') {
			return 'axis';
		}

		var $off = $tr.find('.f2000cs-prom-chars__off input');

		if ($off.length && $off.prop('checked')) {
			return 'off';
		}

		var val = $tr.find('[data-f2000cs-prom-value]').val();

		if ($.isArray(val)) {
			val = val.length ? 'x' : '';
		}

		val = String(val || '').trim();

		if (val === DO_NOT_SEND) {
			return 'off';
		}

		if (val !== '') {
			return 'manual';
		}

		return $tr.attr('data-has-mapped') === '1' ? 'mapped' : 'empty';
	}

	function paint($tr) {
		var state = rowState($tr);

		$tr.attr('data-state', state);
		$tr.find('.f2000cs-prom-badge').attr('class', 'f2000cs-prom-badge is-' + state).text(states[state] || '');
		$tr.find('.f2000cs-prom-chars__from').prop('hidden', state !== 'mapped');
		$tr.find('.f2000cs-prom-chars__reset').prop('hidden', state !== 'manual' && state !== 'off');
	}

	function count($box) {
		var filled = 0;
		var manual = 0;

		$box.find('tr[data-key]').each(function () {
			var state = $(this).attr('data-state');

			if (state === 'mapped' || state === 'manual' || state === 'axis') {
				filled++;
			}

			if (state === 'manual' || state === 'off') {
				manual++;
			}
		});

		$box.find('[data-f2000cs-filled]').text(filled);
		$box.find('[data-f2000cs-manual]').text(manual);
	}

	function enhance($box) {
		if (!$.fn.selectWoo) {
			return;
		}

		$box.find('select.f2000cs-prom-chars__multi, select.f2000cs-prom-chars__search').each(function () {
			var $select = $(this);

			if ($select.data('select2')) {
				return;
			}

			var multiple = $select.prop('multiple');

			$select.selectWoo({
				width: '100%',
				placeholder: multiple ? $select.attr('data-placeholder') || '' : undefined,
				allowClear: multiple
			});
		});
	}

	function reset($tr) {
		var $control = $tr.find('[data-f2000cs-prom-value]');

		$tr.find('.f2000cs-prom-chars__off input').prop('checked', false);
		$control.val($control.prop('multiple') ? [] : '').trigger('change');
		paint($tr);
	}

	// ------------------------------------------------------------ characteristics

	var $chars = $('[data-f2000cs-prom-chars]');

	$chars.on('change input', '[data-f2000cs-prom-value], .f2000cs-prom-chars__off input', function () {
		paint($(this).closest('tr'));
		count($chars);
	});

	$chars.on('click', '.f2000cs-prom-chars__reset', function (event) {
		event.preventDefault();
		reset($(this).closest('tr'));
		count($chars);
	});

	enhance($chars);

	// ------------------------------------------------------------ category

	var $wrap = $('[data-f2000cs-prom-cat]');
	var $select = $('#f2000cs-prom-cat-select');

	if (!$wrap.length || !$select.length) {
		return;
	}

	var mapped = String($wrap.attr('data-mapped') || '');
	var groups = [];

	try {
		groups = JSON.parse($select.attr('data-groups') || '[]');
	} catch (e) {
		groups = [];
	}

	var current = $chars.find('input[name="f2000cs_prom_chars_cat"]').val() || '';
	var request = null;

	function chosen() {
		var value = String($select.val() || MAPPED_CATEGORY);

		return value === MAPPED_CATEGORY || value === mapped ? '' : value;
	}

	function paintCategory() {
		var hand = chosen();
		var state = hand !== '' ? 'manual' : (mapped !== '' ? 'mapped' : 'empty');

		$wrap.find('.f2000cs-prom-badge').attr('class', 'f2000cs-prom-badge is-' + state).text(states[state] || '');
		$wrap.find('.f2000cs-prom-cat-reset').prop('hidden', hand === '');

		return hand !== '' ? hand : mapped;
	}

	function load(category) {
		if (category === current) {
			return;
		}

		current = category;

		if (request) {
			request.abort();
		}

		$chars.addClass('is-loading');

		request = $.post(cfg.ajaxUrl, {
			action: cfg.action,
			nonce: cfg.nonce,
			post_id: $wrap.attr('data-post'),
			category: category
		}).done(function (response) {
			if (response && response.success && response.data) {
				$chars.html(response.data.html);
				enhance($chars);
			} else {
				$chars.find('.f2000cs-prom-chars__summary').text(i18n.failed || '');
			}
		}).fail(function (xhr, status) {
			if (status !== 'abort') {
				$chars.find('.f2000cs-prom-chars__summary').text(i18n.failed || '');
			}
		}).always(function () {
			$chars.removeClass('is-loading');
		});
	}

	if ($.fn.selectWoo) {
		$select.selectWoo({
			width: 'resolve',
			minimumInputLength: 0,
			ajax: {
				delay: 250,
				data: function (params) {
					return { q: params.term || '' };
				},
				transport: function (params, success, failure) {
					var term = String((params.data && params.data.q) || '').trim();

					if (term.length < 2) {
						success({ groups: true });

						return { abort: function () {} };
					}

					return $.ajax({
						url: cfg.ajaxUrl,
						type: 'GET',
						dataType: 'json',
						data: { action: 'f2000cs_prom_category_search', nonce: cfg.searchNonce, q: term }
					}).done(success).fail(failure);
				},
				processResults: function (response) {
					if (response && response.groups) {
						return { results: groups };
					}

					var items = response && response.success ? response.data || [] : [];

					return {
						results: [{
							text: i18n.others || '',
							children: items.map(function (item) {
								return { id: String(item.id), text: item.path };
							})
						}]
					};
				}
			},
			language: {
				searching: function () { return i18n.searching || ''; },
				noResults: function () { return i18n.nothing || ''; }
			}
		});
	}

	$select.on('change', function () {
		load(paintCategory());
	});

	$wrap.on('click', '.f2000cs-prom-cat-reset', function (event) {
		event.preventDefault();

		if (!$select.find('option').filter(function () { return this.value === MAPPED_CATEGORY; }).length) {
			$select.append(new Option(groups.length ? groups[0].children[0].text : '', MAPPED_CATEGORY, false, false));
		}

		$select.val(MAPPED_CATEGORY).trigger('change');
	});
})(jQuery);
