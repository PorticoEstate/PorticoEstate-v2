/**
 * The court table on the building form (part of GH issue 1583): the courts of the building's saved Banedagboka venue,
 * each with the resources of the building it is linked to. The page is rendered with the saved links; this adds the
 * venue's other courts, from the Next client's courts route. The route is asked for the building, never for a venue, so
 * a venue that is typed but not saved gives no courts. Without an answer the saved links stay as they are.
 */
$(document).ready(function ()
{
	var $section = $('#banedagbok_courts');
	if (!$section.length)
	{
		return;
	}

	// The route answers within the 10 seconds it gives Banedagboka (token and matches).
	var TIMEOUT_MS = 15000;

	var $venue = $('#field_banedagbok_venue_unit_id');
	var $status = $('#banedagbok_courts_status');
	var $table = $('#banedagbok_courts_table');
	var $rows = $table.children('tbody');
	var saved_venue = String($section.attr('data-venue-unit-id') || '');
	var next_index = $rows.children('tr').length + 1;
	var fetch_state = '';

	/** Two spellings of one court have the same key, as in external-matches-handler.ts and BanedagbokCourtLinkRepository. */
	function court_key(name)
	{
		return String(name).normalize('NFC').replace(/\s+/g, ' ').trim().toLowerCase();
	}

	function row_court($row)
	{
		return $row.find('.banedagbok-courts__name').text();
	}

	function show_status()
	{
		var typed_venue = $venue.val().trim();
		var state = typed_venue !== '' && typed_venue !== saved_venue ? 'save-first' : fetch_state;
		$status.text(state ? $section.attr('data-text-' + state) : '').prop('hidden', !state);
		$table.prop('hidden', !$rows.children('tr').length);
		$section.prop('hidden', !state && !saved_venue && !$('#banedagbok_courts_stale').length);
	}

	function init_select($row)
	{
		var $select = $row.find('select');
		if (!$select.length)
		{
			return;
		}
		$select.porticoMultiselect({placeholder: $section.attr('data-text-unlinked')});
		$select.data('select2').$container.find('.select2-selection').attr('aria-label', $select.attr('aria-label'));
	}

	function add_court(name)
	{
		var $row = $($('#banedagbok_court_row').prop('content')).children('tr').clone();
		var field = 'banedagbok_court_links[' + next_index++ + ']';
		$row.find('.banedagbok-courts__name').text(name);
		$row.find('input').attr('name', field + '[court]').val(name);
		$row.find('select').attr('name', field + '[resource_ids][]').attr('aria-label', name);

		var $after = $rows.children('tr').filter(function ()
		{
			return row_court($(this)).localeCompare(name, 'nb', {numeric: true}) > 0;
		}).first();
		if ($after.length)
		{
			$row.insertBefore($after);
		}
		else
		{
			$row.appendTo($rows);
		}
		init_select($row);
	}

	function show_courts(courts)
	{
		var coming = new Map();
		$.each(courts, function (index, name)
		{
			coming.set(court_key(name), name);
		});
		$rows.children('tr').each(function ()
		{
			var key = court_key(row_court($(this)));
			$(this).find('.banedagbok-courts__no-upcoming').prop('hidden', coming.has(key));
			coming.delete(key);
		});
		coming.forEach(add_court);
	}

	$rows.children('tr').each(function ()
	{
		init_select($(this));
	});
	$venue.on('input change', show_status);

	if (saved_venue)
	{
		fetch_state = 'loading';
		$.ajax({
			url: '/bookingfrontend/client/api/external-matches/courts',
			data: {building_id: $section.attr('data-building-id')},
			dataType: 'json',
			cache: false,
			timeout: TIMEOUT_MS
		}).done(function (body)
		{
			if (!body || body.status !== 'ok' || !Array.isArray(body.courts))
			{
				fetch_state = 'unavailable';
				return;
			}
			show_courts(body.courts);
			fetch_state = body.courts.length ? '' : 'none';
		}).fail(function ()
		{
			fetch_state = 'unavailable';
		}).always(show_status);
	}
	show_status();
});
