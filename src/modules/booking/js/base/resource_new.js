/* global resource_id, oTable1, oTable0, lang */

$(document).ready(function ()
{
	JqueryPortico.autocompleteHelper(phpGWLink('index.php', {menuaction: 'booking.uibuilding.index'}, true),
		'field_building_name', 'field_building_id', 'building_container');

	JqueryPortico.autocompleteHelper(phpGWLink('index.php', {menuaction: 'booking.boresource.get_outlook_resources'}, true),
	'field_outlook_item_name', 'field_outlook_item_id', 'outlook_container');

	$("#field_schema_activity_id").val($("#field_activity_id").val());

	get_custom_fields($("#field_activity_id").val(), default_schema);

	$("#field_activity_id").change(function ()
	{
		get_custom_fields($(this).val());
		populate_rescategory_select($(this).val());
	});

	$("#field_rescategory_id").change(function ()
	{
		var $option = $("#field_rescategory_id option:selected");
		var capacity = $option.attr('data-capacity');
		var e_lock = $option.attr('data-e_lock');

		if (capacity == 1)
		{
			$("#capacity_form").show();
		}
		else
		{
			$("#capacity_form").hide();
		}

		if (e_lock == 1)
		{
			$("#e_lock_form").show();
		}
		else
		{
			$("#e_lock_form").hide();
		}
	});


	$("#booking_day_horizon").change(function ()
	{
		$("#booking_month_horizon").val('');
	});

	$("#booking_month_horizon").change(function ()
	{
		$("#booking_day_horizon").val('');
	});

});

get_custom_fields = function (schema_activity_id, schema)
{
	$("#field_schema_activity_id").val(schema_activity_id);
	var oArgs = {menuaction: 'booking.uiresource.get_custom', resource_id: resource_id};
	var requestUrl = phpGWLink('index.php', oArgs);
	requestUrl += "&phpgw_return_as=stripped_html";
	schema = schema || default_schema;

	$.ajax({
		type: 'POST',
		data: {schema_activity_id: schema_activity_id, type: schema_type},
		dataType: 'html',
		url: requestUrl,
		success: function (data)
		{
			if (data != null && data.length > 0)
			{
				var custom_fields = data;
				$("#schema_name").html(schema);
				$("#custom_fields").html(custom_fields);
				$("#custom_data").show();
			}
		}
	});
};

addBuilding = function ()
{
	var oArgs = {menuaction: 'booking.uiresource.add_building'};
	var requestUrl = phpGWLink('index.php', oArgs, true);
	var building_id = $("#field_building_id").val();
	$.ajax({
		type: 'POST',
		data: {building_id: building_id, resource_id: resource_id},
		dataType: 'JSON',
		url: requestUrl,
		success: function (data)
		{
			if (data.ok == true)
			{
				oTable0.api().draw();
				$("#field_building_id").val('');
				$("#field_building_name").val('');
			}
			if (data.msg !== '')
			{
				alert(data.msg);
			}
		}
	});
};

removeBuilding = function ()
{
	var oArgs = {menuaction: 'booking.uiresource.remove_building'};
	var requestUrl = phpGWLink('index.php', oArgs, true);
	var building_id = $("#field_building_id").val();
	$.ajax({
		type: 'POST',
		data: {building_id: building_id, resource_id: resource_id},
		dataType: 'JSON',
		url: requestUrl,
		success: function (data)
		{
			if (data.ok == true)
			{
				oTable0.api().draw();
				$("#field_building_id").val('');
				$("#field_building_name").val('');
			}
			if (data.msg !== '')
			{
				alert(data.msg);
			}
		}
	});
};

addoutlook = function ()
{
	var oArgs = { menuaction: 'booking.uiresource.add_outlook_item' };
	var requestUrl = phpGWLink('index.php', oArgs, true);
	var outlook_item_id = $("#field_outlook_item_id").val();
	var outlook_item_name = $("#field_outlook_item_name").val();
	$.ajax({
		type: 'POST',
		data: { outlook_item_id: outlook_item_id, outlook_item_name: outlook_item_name, resource_id: resource_id },
		dataType: 'JSON',
		url: requestUrl,
		success: function (data)
		{
			if (data.ok == true)
			{
				$("#no_outlook_mapping").hide();
				$("#outlook_items").append(
					'<tr id="outlook_item_' + outlook_item_id + '">' +
					'<td>' + outlook_item_name + '</td>' +
					'<td><a class="button" onclick="removeoutlook(' + resource_id + ',\'' + outlook_item_id + '\')">' +
					lang['Delete'] + '</a></td>' +
					'</tr>'
				);
				$("#field_outlook_item_id").val('');
				$("#field_outlook_item_name").val('');
				$("#outlook_items").show();
				// Show the outlook items table if it was hidden
				// If this is the first item added, hide the no mapping message
			}
			if (data.msg !== '')
			{
				alert(data.msg);
			}
		}
	});
};

removeoutlook = function (resource_id, outlook_item_id)
{
	// Add confirmation dialog
	if (!confirm('Are you sure you want to remove this Outlook item?')) {
		return;
	}
	
	// Proceed with the removal
	var oArgs = {menuaction: 'booking.uiresource.remove_outlook_item'};
	var requestUrl = phpGWLink('index.php', oArgs, true);
	$.ajax({
		type: 'POST',
		data: {outlook_item_id: outlook_item_id, resource_id: resource_id},
		dataType: 'JSON',
		url: requestUrl,
		success: function (data)
		{
			if (data.ok == true)
			{
				//remove the row with id 'outlook_item_' + outlook_item_id
				$("#outlook_item_" + outlook_item_id).remove();
			}
			if (data.msg !== '')
			{
				alert(data.msg);
			}
		}
	});
}

ChangeSchema = function (key, oData)
{
	var schema_activity_id = oData['activity_id'];
	var activity_name = oData[key];
	if (resource_id > 0)
	{
		return '<a class="button" onclick="get_custom_fields(' + schema_activity_id + ",'" + activity_name + "'" + ')">' + activity_name + '</a>';
	}
	else
	{
		return oData[key];
	}
};


populate_rescategory_select = function (activity_id)
{
	var oArgs = {menuaction: 'booking.uiresource.get_rescategories', activity_id: $("#field_activity_id").val()};
	var requestUrl = phpGWLink('index.php', oArgs, true);
	$.ajax({
		type: 'POST',
		dataType: 'JSON',
		url: requestUrl,
		success: function (data)
		{
			if (data != null)
			{
				var selected = $("#field_rescategory_id").val();
				var $select = $("#field_rescategory_id");
				$select.empty();
				$select.append($("<option></option>").attr("value", "").text(lang['Select category...']));
				$.each(data, function (key, value)
				{

					var option = $("<option></option>").attr("value", value.id).attr("data-capacity", value.capacity).attr("data-e_lock", value.e_lock).text(value.name);

					if (value.disabled)
					{
						option.attr("disabled", true);
					}
					if (selected == value.id)
					{
						option.attr("selected", true);
					}
					$select.append(option);
				});
			}
		}
	});
};

addELock = function ()
{
	var oArgs = {menuaction: 'booking.uiresource.add_e_lock'};
	var requestUrl = phpGWLink('index.php', oArgs, true);
	var e_lock_system_id = $("#e_lock_system_id").val();
	var e_lock_resource_id = $("#e_lock_resource_id").val();
	var e_lock_name = $("#e_lock_name").val();
	var access_code_format = $("#access_code_format").val();
	var access_instruction = $("#access_instruction").val();

	$.ajax({
		type: 'POST',
		data: {
			e_lock_system_id: e_lock_system_id,
			e_lock_resource_id: e_lock_resource_id,
			e_lock_name: e_lock_name,
			access_code_format: access_code_format,
			"resource_id": resource_id,
			access_instruction:access_instruction
		},
		dataType: 'JSON',
		url: requestUrl,
		success: function (data)
		{
			if (data.ok == 1 || data.ok == 2)
			{
				oTable1.api().draw();
				$("#e_lock_system_id").val('');
				$("#e_lock_resource_id").val('');
				$("#e_lock_name").val('');
				$("#access_code_format").val('');
				$("#access_instruction").val('');
			}
			if (data.msg !== '')
			{
				alert(data.msg);
			}
		}
	});
};

removeELock = function ()
{
	var oArgs = {menuaction: 'booking.uiresource.remove_e_lock'};
	var requestUrl = phpGWLink('index.php', oArgs, true);
	var e_lock_system_id = $("#e_lock_system_id").val();
	var e_lock_resource_id = $("#e_lock_resource_id").val();
	$.ajax({
		type: 'POST',
		data: {e_lock_system_id: e_lock_system_id, e_lock_resource_id: e_lock_resource_id, resource_id: resource_id},
		dataType: 'JSON',
		url: requestUrl,
		success: function (data)
		{
			if (data.ok == true)
			{
				oTable1.api().draw();
				$("#field_building_id").val('');
				$("#field_building_name").val('');
			}
			if (data.msg !== '')
			{
				alert(data.msg);
			}
		}
	});
};


add_participant_limit = function ()
{
	var oArgs = {menuaction: 'booking.uiresource.add_participant_limit'};
	var requestUrl = phpGWLink('index.php', oArgs, true);
	var limit_from = $("#participant_limit_from").val();
	var limit_quantity = $("#participant_limit_quantity").val();

	$.ajax({
		type: 'POST',
		data: {limit_from: limit_from, limit_quantity: limit_quantity, resource_id: resource_id},
		dataType: 'JSON',
		url: requestUrl,
		success: function (data)
		{
			if (data.ok == 1 || data.ok == 2)
			{
				oTable2.api().draw();
				$("#participant_limit_from").val('');
				$("#participant_limit_quantity").val('');
			}
			if (data.msg !== '')
			{
				alert(data.msg);
			}
		}
	});
};

/**
 * The court hint on the resource form (part of GH issue 1583): the court names the citizen calendar has fetched for
 * the resource's linked Banedagboka venue, offered as suggestions for the court filter, so it can be written exactly
 * as Banedagboka writes it. The Next route answers from memory only and never asks Banedagboka for it. Only on a
 * saved resource; a resource that is not linked, an error or no answer leaves the field as it is.
 */
$(document).ready(show_banedagbok_courts);

function show_banedagbok_courts()
{
	var $input = $('#field_banedagbok_court_name');
	if (!$input.length || typeof resource_id === 'undefined' || !/^[1-9][0-9]*$/.test(String(resource_id)))
	{
		return;
	}
	$.ajax({
		url: '/bookingfrontend/client/api/external-matches/courts',
		data: {resource_id: resource_id},
		dataType: 'json',
		cache: false
	}).done(function (body)
	{
		if (!body || body.status !== 'ok' || !Array.isArray(body.courts))
		{
			return;
		}
		var $hint = $('<div class="pure-form-message-inline" id="field_banedagbok_court_name_known"></div>');
		if (body.courts.length === 0)
		{
			$hint.text($input.attr('data-courts-none'));
		}
		else
		{
			var $list = $('<datalist id="field_banedagbok_court_name_list"></datalist>');
			$.each(body.courts, function (index, name)
			{
				$list.append($('<option></option>').attr('value', name));
			});
			$input.attr('list', 'field_banedagbok_court_name_list').after($list);
			$hint.text($input.attr('data-courts-known') + ' ' + body.courts.join(', '));
		}
		$('#field_banedagbok_court_name_help').after($hint);
		$input.attr('aria-describedby', 'field_banedagbok_court_name_help field_banedagbok_court_name_known');
	});
}
