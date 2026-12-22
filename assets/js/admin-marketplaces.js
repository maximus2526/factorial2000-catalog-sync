(function ($) {
	'use strict';

	if (typeof f2000csMarketplaces === 'undefined') {
		return;
	}

	var cfg = f2000csMarketplaces;
	var i18n = cfg.i18n || {};

	/**
	 * Drive the chunked feed build: one AJAX request per slice until the server says it is done.
	 *
	 * @param {jQuery} $button Clicked button.
	 * @param {string} mode    'start' a fresh build, 'resume' the running one, or 'force'
	 *                         a fresh build that is published even if the feed shrank.
	 */
	function run($button, mode) {
		var feed = $button.data('feed');
		var $progress = $button.closest('p').find('.f2000cs-mp-progress');
		var $buttons = $button.closest('p').find('.f2000cs-mp-build');

		$buttons.prop('disabled', true);
		$progress.text(i18n.running || '');

		$.post(cfg.ajaxUrl, {
			action: 'f2000cs_marketplace_step',
			nonce: cfg.nonce,
			feed: feed,
			restart: mode === 'start' ? '1' : '0',
			// Follow-up requests must never start a new build: if another process
			// finished the one we were waiting for, the server reports its result.
			resume: mode === 'resume' ? '1' : '0',
			force: mode === 'force' ? '1' : '0'
		})
			.done(function (response) {
				if (!response || !response.success) {
					var message = response && response.data && response.data.message ? response.data.message : (i18n.failed || '');
					$progress.text(message);
					$buttons.prop('disabled', false);
					return;
				}

				var data = response.data;

				if (data.status === 'running') {
					$progress.text((i18n.running || '') + ' ' + (data.exported || 0) + ' ' + (i18n.offers || ''));
					run($button, 'resume');
					return;
				}

				if (data.status === 'locked') {
					$progress.text(i18n.waiting || '');
					window.setTimeout(function () {
						run($button, 'resume');
					}, 3000);
					return;
				}

				if (data.status === 'done') {
					$progress.text((i18n.done || '') + ' ' + (data.exported || 0) + ' ' + (i18n.offers || ''));
					window.setTimeout(function () {
						window.location.reload();
					}, 800);
					return;
				}

				$progress.text(data.message || (i18n.failed || ''));

				// A shrunken feed was held back: reload to show the «publish anyway» button.
				if (data.drop) {
					window.setTimeout(function () {
						window.location.reload();
					}, 2500);
					return;
				}

				$buttons.prop('disabled', false);
			})
			.fail(function () {
				$progress.text(i18n.failed || '');
				$buttons.prop('disabled', false);
			});
	}

	$(document).on('click', '.f2000cs-mp-build', function () {
		var $button = $(this);
		var mode = 'start';

		if (String($button.data('force')) === '1') {
			mode = 'force';
		} else if (String($button.data('resume')) === '1') {
			mode = 'resume';
		}

		run($button, mode);
	});

	// Preset selects: show the free input only for the "custom" choice.
	$(document).on('change', '.f2000cs-mp-preset', function () {
		var $custom = $('#' + $(this).data('custom-input'));

		if ($custom.length) {
			$custom.prop('hidden', $(this).val() !== '__custom__');
		}
	});

	/**
	 * Show a settings row only while its controlling field has the expected value.
	 */
	function toggleConditionalRows() {
		$('.f2000cs-mp-show-if').each(function () {
			var $row = $(this);
			var field = String($row.attr('data-show-if-field') || '');
			var expected = String($row.attr('data-show-if-value') || '');
			var $control = $('#f2000cs-mp-' + field);
			var value = '';

			if ($control.is(':checkbox')) {
				value = $control.is(':checked') ? '1' : '0';
			} else {
				value = String($control.val() || '');
			}

			$row.toggle(value === expected);
		});
	}

	$(document).on('change', 'input[name^="mp["], select[name^="mp["]', toggleConditionalRows);
	$(toggleConditionalRows);

	/**
	 * Select2 with free input for brand names: pick a suggestion or type a new name.
	 *
	 * @param {jQuery} $scope Container.
	 */
	function enhanceTags($scope) {
		if (!$.fn.selectWoo) {
			return;
		}

		$scope.find('select.f2000cs-mp-tags').each(function () {
			var $select = $(this);

			if ($select.data('select2')) {
				return;
			}

			$select.selectWoo({
				width: '100%',
				tags: true,
				allowClear: true,
				placeholder: $select.data('placeholder') || '',
				createTag: function (params) {
					var term = $.trim(params.term).replace(/[=\r\n]+/g, ' ');

					return term === '' ? null : { id: term, text: term };
				}
			});
		});
	}

	// The library can arrive after this file when scripts are deferred or reordered: wait for it.
	(function waitForSelectWoo(attempt) {
		if ($.fn.selectWoo) {
			enhanceTags($(document));
		} else if (attempt < 100) {
			window.setTimeout(function () {
				waitForSelectWoo(attempt + 1);
			}, 100);
		}
	})(0);

	// "left = right" repeaters.
	$(document).on('click', '.f2000cs-mp-row-add', function () {
		var $table = $('.f2000cs-mp-pairs[data-key="' + $(this).data('target') + '"]');
		var $body = $table.find('tbody');
		var $last = $body.find('tr').last();
		var index = $body.find('tr').length;

		// Clone a row without Select2 on it, then enhance the copy.
		$last.find('select.f2000cs-mp-tags').each(function () {
			if ($(this).data('select2')) {
				$(this).selectWoo('destroy');
			}
		});

		var $row = $last.clone();

		$row.find('input, select').each(function () {
			this.name = this.name.replace(/\[\d+\]\[(l|r)\]$/, '[' + index + '][$1]');

			if (this.tagName === 'SELECT') {
				$(this).val('');
			} else {
				this.value = '';
			}
		});
		$body.append($row);
		enhanceTags($last);
		enhanceTags($row);
		$row.find('select').first().selectWoo('open');
	});

	$(document).on('click', '.f2000cs-mp-row-remove', function () {
		var $body = $(this).closest('tbody');

		if ($body.find('tr').length > 1) {
			$(this).closest('tr').remove();
		} else {
			$(this).closest('tr').find('input').val('');
			$(this).closest('tr').find('select').val('').trigger('change');
		}
	});

	// Brand table search.
	$(document).on('input', '.f2000cs-mp-brand-filter', function () {
		var q = $(this).val().toLowerCase();

		$('.f2000cs-mp-brand-table tbody tr').each(function () {
			var name = String($(this).data('name') || '');

			// The rows for other brands (no data-name) stay visible: they are being edited.
			$(this).toggle(name === '' || name.indexOf(q) !== -1);
		});
	});

	// Category table search.
	$(document).on('input', '.f2000cs-mp-cat-filter', function () {
		var q = $(this).val().toLowerCase();

		$('.f2000cs-mp-cat-table tbody tr').each(function () {
			$(this).toggle(String($(this).data('name')).indexOf(q) !== -1);
		});
	});

	// Prom recommended attributes: category -> Prom characteristic -> site attribute.
	var promAttributesBusy = false;

	function promAttributeMap($dialog) {
		var map = {};

		$dialog.find('[data-f2000cs-prom-row]').each(function () {
			var $row = $(this);
			var category = String($row.attr('data-category') || '');
			var prom = String($row.attr('data-prom') || '');
			var value = $.trim(String($row.find('select.f2000cs-mp-attr-select').val() || ''));

			if (category && prom && value) {
				if (!map[category]) {
					map[category] = {};
				}
				map[category][prom] = value;
			}
		});

		return map;
	}

	// The table arrives on first open: until then the stored mapping stays as it is.
	function promAttributeLoaded($dialog) {
		return !$dialog.find('[data-f2000cs-prom-rows]').is('[data-f2000cs-prom-lazy]');
	}

	function promAttributeSync($dialog) {
		var $input = $dialog.closest('form').find('[data-f2000cs-prom-map]');

		if ($input.length && promAttributeLoaded($dialog)) {
			$input.val(JSON.stringify(promAttributeMap($dialog)));
		}
	}

	function promAttributeSnapshot($dialog) {
		var values = {};

		$dialog.find('[data-f2000cs-prom-row]').each(function () {
			var $row = $(this);
			var key = String($row.attr('data-category')) + '\x1f' + String($row.attr('data-prom'));

			values[key] = String($row.find('select.f2000cs-mp-attr-select').val() || '');
		});

		return values;
	}

	function promAttributeStatus($row) {
		var $select = $row.find('select.f2000cs-mp-attr-select');
		var value = String($select.val() || '');
		var auto = String($row.attr('data-auto') || '');
		var status = 'none';

		if (value !== '') {
			status = auto !== '' && value === auto ? 'auto' : 'manual';
		}

		$row.attr('data-status', status);
		$row.find('[data-f2000cs-status]')
			.removeClass('is-auto is-manual is-none')
			.addClass('is-' + status)
			.text((i18n[status] || status));
	}

	// A select arrives with only its own value and the automatic match: a category
	// can have a hundred characteristics. The full list is filled in on first use.
	function promAttributeEnhance($select, $dialog) {
		if ($select.data('f2000cs-full')) {
			return false;
		}

		var value = String($select.val() || '');
		var $current = $select.find('option').filter(function () {
			return this.value !== '' && this.value === value;
		}).clone();
		var template = $dialog.find('template[data-f2000cs-prom-options]')[0];

		$select.data('f2000cs-full', true);

		if (template) {
			$select.html(template.innerHTML);
		}

		if (value !== '' && !$select.find('option').filter(function () { return this.value === value; }).length) {
			$select.append($current);
		}

		$select.val(value);

		if ($.fn.selectWoo && !$select.data('select2')) {
			$select.selectWoo({
				width: '100%',
				allowClear: true,
				dropdownParent: $dialog,
				placeholder: $select.data('placeholder') || 'Наш атрибут',
				tags: true,
				createTag: function (params) {
					var term = $.trim(params.term);

					return term === '' ? null : { id: 'custom:' + term, text: term + ' (кастомний)' };
				}
			});

			return true;
		}

		return false;
	}

	function promAttributeInit($dialog) {
		$dialog.off('mousedown.f2000cs focusin.f2000cs', 'select.f2000cs-mp-attr-select').on('mousedown.f2000cs focusin.f2000cs', 'select.f2000cs-mp-attr-select', function (event) {
			var $select = $(this);

			if (promAttributeEnhance($select, $dialog)) {
				event.preventDefault();
				$select.selectWoo('open');
			}
		});

		if ($.fn.selectWoo) {

			$dialog.off('select2:open.f2000cs').on('select2:open.f2000cs', 'select.f2000cs-mp-attr-select', function () {
				var $select = $(this);
				var instance = $select.data('select2');

				if (!instance || !instance.$dropdown || !instance.$dropdown.length) {
					return;
				}

				window.setTimeout(function () {
					var anchorRect = instance.$container[0].getBoundingClientRect();
					var dialogRect = $dialog[0].getBoundingClientRect();
					var dropHeight = instance.$dropdown.find('.select2-dropdown').outerHeight() || 0;
					var openAbove = dropHeight > 0 && (window.innerHeight - anchorRect.bottom) < (dropHeight + 8) && anchorRect.top > (dropHeight + 8);
					var top = openAbove ? anchorRect.top - dialogRect.top - dropHeight : anchorRect.bottom - dialogRect.top;

					instance.$dropdown.toggleClass('f2000cs-select2--above', openAbove);
					instance.$dropdown.css({
						position: 'absolute',
						top: top + 'px',
						left: (anchorRect.left - dialogRect.left) + 'px',
						zIndex: 1000000
					});
					instance.$dropdown[0].style.setProperty('width', anchorRect.width + 'px', 'important');
					instance.$dropdown.find('.select2-dropdown').each(function () {
						this.style.setProperty('width', anchorRect.width + 'px', 'important');
						this.style.setProperty('z-index', '1000000', 'important');
					});
				}, 0);
			});
		}

		$dialog.find('.f2000cs-modal__body').off('scroll.f2000cs').on('scroll.f2000cs', function () {
			$dialog.find('select.f2000cs-mp-attr-select').each(function () {
				var instance = $(this).data('select2');

				if (instance) {
					instance.close();
				}
			});
		});

		$dialog.off('change.f2000cs', 'select.f2000cs-mp-attr-select').on('change.f2000cs', 'select.f2000cs-mp-attr-select', function () {
			var $row = $(this).closest('[data-f2000cs-prom-row]');

			promAttributeStatus($row);
			promAttributeSync($dialog);
		});
	}

	function promAttributeFilter($dialog) {
		var q = $.trim(String($dialog.find('.f2000cs-prom-search').val() || '')).toLowerCase();
		var onlyEmpty = $dialog.find('.f2000cs-prom-only-empty').prop('checked');
		var onlyRecommended = $dialog.find('.f2000cs-prom-only-recommended').prop('checked');

		$dialog.find('[data-f2000cs-prom-group]').each(function () {
			var $group = $(this);
			var $rows = $group.nextUntil('[data-f2000cs-prom-group]');
			var groupText = String($group.attr('data-search') || '');
			var groupMatch = q === '' || groupText.indexOf(q) !== -1;
			var anyRowMatch = false;
			var anyEmpty = false;

			$rows.each(function () {
				var $row = $(this);
				var rowText = String($row.attr('data-search') || '');
				var matches = (q === '' || groupMatch || rowText.indexOf(q) !== -1) && (!onlyRecommended || $row.attr('data-recommended') === '1');
				var isEmpty = $row.is('[data-f2000cs-prom-empty]');
				var status = String($row.attr('data-status') || '');

				if (matches && !isEmpty) {
					anyRowMatch = true;
				}
				if (matches && status === 'none') {
					anyEmpty = true;
				}

				if (isEmpty) {
					$row.toggle(matches && !onlyEmpty && !onlyRecommended);
				} else {
					$row.toggle(matches && (!onlyEmpty || status === 'none'));
				}
			});

			$group.toggle((q === '' || groupMatch || anyRowMatch) && (!onlyEmpty || anyEmpty) && (!onlyRecommended || anyRowMatch));
		});
	}

	function promAttributeRestore($dialog) {
		var values = $dialog.data('f2000cs-initialValues') || {};

		$dialog.find('[data-f2000cs-prom-row]').each(function () {
			var $row = $(this);
			var key = String($row.attr('data-category')) + '\x1f' + String($row.attr('data-prom'));
			var $select = $row.find('select.f2000cs-mp-attr-select');

			if (Object.prototype.hasOwnProperty.call(values, key)) {
				$select.val(values[key]);
			}

			promAttributeStatus($row);
		});

		var $input = $dialog.closest('form').find('[data-f2000cs-prom-map]');

		if ($input.length) {
			$input.val($dialog.data('f2000cs-initialMap') || '');
		}
	}

	// Rebuild the table on the server for the categories now in the form.
	function promAttributeLoad($dialog, map, always) {
		if (promAttributesBusy) {
			return;
		}

		promAttributesBusy = true;
		$dialog.find('.f2000cs-prom-save').prop('disabled', true);

		$.post(cfg.ajaxUrl, {
			action: cfg.promRowsAction || 'f2000cs_marketplace_prom_rows',
			nonce: cfg.promRowsNonce || '',
			ids: promAttributeCollectIds(),
			map: map
		})
			.done(function (response) {
				if (!response || !response.success || !response.data) {
					window.alert(i18n.pullFailed || '');
					return;
				}

				var data = response.data;

				$dialog.find('[data-f2000cs-prom-rows]').removeAttr('data-f2000cs-prom-lazy').html(data.rows || '');
				$dialog.find('[data-f2000cs-prom-summary], [data-f2000cs-prom-summary-field]').text(data.summary || '');
				$dialog.closest('td').find('[data-f2000cs-prom-map]').val(data.map || '');
				$dialog.data('f2000cs-initialMap', data.map || '');
				promAttributeInit($dialog);
				$dialog.data('f2000cs-initialValues', promAttributeSnapshot($dialog));
				promAttributeFilter($dialog);
			})
			.fail(function () {
				window.alert(i18n.pullFailed || '');
			})
			.always(function () {
				promAttributesBusy = false;
				$dialog.find('.f2000cs-prom-save').prop('disabled', !promAttributeLoaded($dialog));

				if (always) {
					always();
				}
			});
	}

	function promAttributeOpen($dialog) {
		var $input = $dialog.closest('form').find('[data-f2000cs-prom-map]');

		$dialog.data('f2000cs-initialMap', $input.length ? String($input.val() || '') : '');

		if (promAttributeLoaded($dialog)) {
			promAttributeInit($dialog);
			$dialog.data('f2000cs-initialValues', promAttributeSnapshot($dialog));
			promAttributeSync($dialog);
			promAttributeFilter($dialog);
		} else {
			promAttributeLoad($dialog, $input.length ? String($input.val() || '') : '');
		}

		if ($dialog[0] && typeof $dialog[0].showModal === 'function' && !$dialog[0].open) {
			$dialog[0].showModal();
		} else {
			$dialog.attr('open', 'open');
		}

		$dialog.find('.f2000cs-prom-search').trigger('focus');
	}

	function promAttributeClose($dialog, restore) {
		if (restore) {
			promAttributeRestore($dialog);
		}

		if ($dialog[0] && typeof $dialog[0].close === 'function' && $dialog[0].open) {
			$dialog[0].close();
		} else {
			$dialog.removeAttr('open');
		}
	}

	function promAttributeCollectIds() {
		var ids = [];
		var push = function (value) {
			var id = String(value || '').replace(/[^0-9]/g, '');

			if (id && ids.indexOf(id) === -1) {
				ids.push(id);
			}
		};

		$('input[name^="mp_map[portal_category_rules]"], select[name^="mp_map[portal_category_rules]"]').each(function () {
			push($(this).val());
		});

		$('select[name="mp[default_portal_category_id]"]').each(function () {
			push($(this).val());
		});

		var extra = String($('textarea[name="mp_extra[portal_category_rules]"]').val() || '');

		extra.replace(/=(\d+)/g, function (all, id) {
			push(id);
			return all;
		});

		return ids;
	}

	$(document).on('click', '.f2000cs-mp-open-attributes', function () {
		var id = String($(this).attr('data-f2000cs-target') || '');
		var $dialog = $('#' + id);

		if ($dialog.length) {
			promAttributeOpen($dialog);
		}
	});

	$(document).on('click', '[data-f2000cs-close], .f2000cs-prom-cancel', function () {
		promAttributeClose($(this).closest('.f2000cs-prom-attrs-dialog'), true);
	});

	$(document).on('click', '.f2000cs-prom-attrs-dialog', function (event) {
		if (event.target === this) {
			promAttributeClose($(this), true);
		}
	});

	$(document).on('cancel', '.f2000cs-prom-attrs-dialog', function (event) {
		event.preventDefault();
		promAttributeClose($(this), true);
	});

	$(document).on('click', '.f2000cs-prom-save', function () {
		var $dialog = $(this).closest('.f2000cs-prom-attrs-dialog');
		var $form = $dialog.closest('form');

		promAttributeSync($dialog);
		promAttributeClose($dialog, false);

		if ($form.length && typeof $form[0].requestSubmit === 'function') {
			$form[0].requestSubmit();
		} else if ($form.length) {
			$form.trigger('submit');
		}
	});

	$(document).on('click', '.f2000cs-prom-auto', function () {
		var $dialog = $(this).closest('.f2000cs-prom-attrs-dialog');

		$dialog.find('[data-f2000cs-prom-row]').each(function () {
			var $row = $(this);
			var $select = $row.find('select.f2000cs-mp-attr-select');
			var auto = String($row.attr('data-auto') || '');

			if (String($select.val() || '') === '' && auto !== '') {
				$select.val(auto).trigger('change');
			}
		});

		promAttributeSync($dialog);
		promAttributeFilter($dialog);
	});

	// The table can have thousands of rows: filter once typing pauses.
	var promFilterTimer = null;

	$(document).on('input change', '.f2000cs-prom-search, .f2000cs-prom-only-empty, .f2000cs-prom-only-recommended', function () {
		var $dialog = $(this).closest('.f2000cs-prom-attrs-dialog');

		window.clearTimeout(promFilterTimer);
		promFilterTimer = window.setTimeout(function () {
			promAttributeFilter($dialog);
		}, 150);
	});

	$(document).on('keydown', '.f2000cs-prom-search', function (event) {
		if (event.key === 'Enter') {
			event.preventDefault();
		}
	});

	$(document).on('change', '.f2000cs-prom-only-empty', function () {
		promAttributeFilter($(this).closest('.f2000cs-prom-attrs-dialog'));
	});

	$(document).on('click', '.f2000cs-prom-pull', function () {
		var $button = $(this);
		var $dialog = $button.closest('.f2000cs-prom-attrs-dialog');
		var oldText = $button.text();
		var $input = $dialog.closest('form').find('[data-f2000cs-prom-map]');
		var map = promAttributeLoaded($dialog) ? JSON.stringify(promAttributeMap($dialog)) : String($input.val() || '');

		if (promAttributesBusy) {
			return;
		}

		$button.prop('disabled', true).text(i18n.pulling || oldText);
		promAttributeSync($dialog);
		promAttributeLoad($dialog, map, function () {
			$button.prop('disabled', false).text(oldText);
		});
	});

	// Product filter rules: «action · field · condition · value» rows.
	function filterRowState($row) {
		var field = $row.find('.f2000cs-mp-filter__field').val();
		var lists = $row.closest('.f2000cs-mp-filters').data('lists');
		var $op = $row.find('.f2000cs-mp-filter__op');
		var isStock = field === 'stock';
		var isPrice = field === 'price';

		$row.attr('data-field', field);
		$row.find('.f2000cs-mp-filter__attr').toggle(field === 'attribute');
		$row.find('.f2000cs-mp-filter__value').toggle(!isStock)
			.attr('list', (field === 'brand' || field === 'category') ? lists + '-' + field : null)
			.attr('inputmode', isPrice ? 'decimal' : null);
		$row.find('.f2000cs-mp-filter__stock').toggle(isStock);

		// Only the conditions that make sense for the field.
		$op.find('option').each(function () {
			var v = this.value;
			var ok = isStock ? (v === 'is' || v === 'is_not')
				: isPrice ? (v === 'is' || v === 'is_not' || v === 'gt' || v === 'lt')
				: (v !== 'gt' && v !== 'lt');

			$(this).prop('disabled', !ok).toggle(ok);
		});

		if ($op.find('option:selected').prop('disabled')) {
			$op.val('is');
		}
	}

	$('.f2000cs-mp-filter').each(function () {
		filterRowState($(this));
	});

	$(document).on('change', '.f2000cs-mp-filter__field', function () {
		filterRowState($(this).closest('tr'));
	});

	$(document).on('click', '.f2000cs-mp-filter__add', function () {
		var $body = $('.f2000cs-mp-filters[data-key="' + $(this).data('target') + '"] tbody');
		var $row = $body.find('tr').last().clone();
		var index = 0;

		$body.find('tr').each(function () {
			$(this).find('[name]').each(function () {
				var m = this.name.match(/\]\[(\d+)\]\[/);
				if (m) {
					index = Math.max(index, parseInt(m[1], 10) + 1);
				}
			});
		});

		$row.find('[name]').each(function () {
			this.name = this.name.replace(/\]\[\d+\]\[/, '][' + index + '][');
		});
		$row.find('input').val('');
		$row.find('.f2000cs-mp-filter__action').val('exclude');
		$row.find('.f2000cs-mp-filter__field').val('brand');
		$row.find('.f2000cs-mp-filter__op').val('is');
		$body.append($row);
		filterRowState($row);
		$row.find('.f2000cs-mp-filter__value').trigger('focus');
	});

	$(document).on('click', '.f2000cs-mp-filter__remove', function () {
		var $row = $(this).closest('tr');

		if ($row.siblings().length) {
			$row.remove();
		} else {
			$row.find('input').val('');
			$row.find('.f2000cs-mp-filter__field').val('brand');
			$row.find('.f2000cs-mp-filter__op').val('is');
			filterRowState($row);
		}
	});

	// Dynamic prices (ProSale): row button, apply-all, reset-all and search filter.
	$(document).on('input change', '.f2000cs-prom-pricing-comm', function () {
		var $row = $(this).closest('tr');
		var val = $.trim(String($(this).val() || ''));

		$row.find('.f2000cs-prom-pricing-apply-row').prop('disabled', val === '');
	});

	$(document).on('click', '.f2000cs-prom-pricing-apply-row', function () {
		var $row = $(this).closest('tr');
		var comm = $.trim(String($row.find('.f2000cs-prom-pricing-comm').val() || ''));

		if (comm === '') {
			return;
		}

		$row.find('.f2000cs-prom-pricing-type').val('margin');
		$row.find('.f2000cs-prom-pricing-val').val(comm);
	});

	$(document).on('click', '.f2000cs-prom-pricing-apply-all', function () {
		$('.f2000cs-prom-pricing-table tbody tr:visible').each(function () {
			var $row = $(this);
			var comm = $.trim(String($row.find('.f2000cs-prom-pricing-comm').val() || ''));

			if (comm !== '') {
				$row.find('.f2000cs-prom-pricing-type').val('margin');
				$row.find('.f2000cs-prom-pricing-val').val(comm);
			}
		});
	});

	$(document).on('click', '.f2000cs-prom-pricing-reset-all', function () {
		$('.f2000cs-prom-pricing-table tbody tr:visible').each(function () {
			var $row = $(this);

			$row.find('.f2000cs-prom-pricing-type').val('margin');
			$row.find('.f2000cs-prom-pricing-val').val('0');
		});
	});

	// One JSON field instead of three fields per category: PHP drops fields past max_input_vars.
	$(document).on('submit', '.f2000cs-prom-pricing-form', function () {
		var $form = $(this);
		var rules = {};

		$form.find('.f2000cs-prom-pricing-table tbody tr').each(function () {
			var $row = $(this);
			var match = String($row.find('.f2000cs-prom-pricing-comm').attr('name') || '').match(/\[rules\]\[(\d+)\]/);

			if (match) {
				rules[match[1]] = {
					commission: String($row.find('.f2000cs-prom-pricing-comm').val() || ''),
					type: String($row.find('.f2000cs-prom-pricing-type').val() || ''),
					value: String($row.find('.f2000cs-prom-pricing-val').val() || '')
				};
			}
		});

		$form.find('[data-f2000cs-pricing-rules]').val(JSON.stringify(rules));
		$form.find('.f2000cs-prom-pricing-table').find('input, select').prop('disabled', true);
	});

	$(document).on('input search', '.f2000cs-prom-pricing-search', function () {
		var q = $.trim(String($(this).val() || '')).toLowerCase();

		$('.f2000cs-prom-pricing-table tbody tr').each(function () {
			var text = String($(this).attr('data-search') || '');

			$(this).toggle(q === '' || text.indexOf(q) !== -1);
		});
	});
})(jQuery);
