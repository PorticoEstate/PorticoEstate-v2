
/* global lang, alertify, tax_code_list, template_set, initialSelection, date_format */
var custom_tax_code;

function populateTableChkArticles(selection, resources, application_id, reservation_type, reservation_id, alloc_template_id = null, edit = false)
{

	var oArgs = {
		menuaction: 'booking.uiarticle_mapping.get_articles',
		sort: 'name',
		application_id: application_id,
		reservation_type: reservation_type,
		reservation_id: reservation_id,
		alloc_template_id: alloc_template_id,
		edit: edit,
		resources: resources
	};
	if (typeof completed_reservation_id !== 'undefined')
	{
		oArgs.completed_reservation_id = completed_reservation_id;
	}
	var url = phpGWLink('index.php', oArgs, true);
	if (typeof completed_reservation_id !== 'undefined')
	{
		$(document).on('ajaxComplete', function (event, xhr, settings)
		{
			if (settings.url === url && (xhr.status < 200 || xhr.status >= 300
				|| !xhr.responseJSON || !Array.isArray(xhr.responseJSON.data)))
			{
				var message = lang['Unable to load articles'];
				$('#articles_container').text(message && message.charAt(0) !== '!' ? message : 'Unable to load articles.');
			}
		});
	}

	var container = 'articles_container';
	var colDefsRegulations = [
		{//0
			label: lang['Select'],
			attrs: [{ name: 'class', value: "align-middle" }],
			object: [
				{
					type: 'button',
					attrs: [
						{ name: 'type', value: 'button' },
						//		{name: 'disabled', value: true},
						{ name: 'class', value: 'btn btn-success' },
						{ name: 'onClick', value: 'add_to_bastet(this);' },
						{ name: 'innerHTML', value: 'Legg til <i class="fas fa-shopping-basket"></i>' }
					]
				}
			]
		},
		{//1
			/**
			 * Hidden field for holding article id
			 */
			attrs: [{ name: 'style', value: "display:none;" }],
			object: [
				{
					type: 'input', attrs: [
						{ name: 'type', value: 'hidden' }
					]
				}
			], value: 'id'
		},
		{//2
			key: 'name',
			label: lang['article'],
			attrs: [{ name: 'class', value: "align-middle" }]
		},
		{//3
			key: 'unit',
			label: lang['unit'],
			attrs: [
				{ name: 'class', value: "unit" }, { name: 'style', value: "display:none;" }
			]
		},
		{//4
			key: 'lang_unit',
			label: lang['unit'],
			attrs: [
				{ name: 'class', value: "align-middle" }, { name: 'style', value: "text-align:center;" }
			]
		},
		{//5
			key: 'tax_code',
			label: lang['tax code'],
			attrs: [
				{ name: 'class', value: "align-middle" }, { name: 'style', value: "text-align:center;" }
			]
		},
		{//6
			key: 'tax_percent',
			label: lang['percent'],
			attrs: [
				{ name: 'class', value: "align-middle" }, { name: 'style', value: "text-align:center;" }
			]
		},
		{//7
			key: 'ex_tax_price',
			label: lang['unit cost'],
			attrs: [
				{ name: 'class', value: "align-middle" }, { name: 'style', value: "text-align:right;" }
			]
		},
		{//8
			key: 'tax',
			label: lang['tax'],
			attrs: [
				{ name: 'class', value: "text-right align-middle" }, { name: 'style', value: "text-align:right;" }
			]
		},
		{//9
			key: 'quantity',
			label: lang['quantity'],
			attrs: [{ name: 'class', value: "align-middle" }],
			object: [
				{
					type: 'input', attrs: [
						{ name: 'type', value: 'number' },
						{ name: 'min', value: 1 },
						{ name: 'value', value: 1 },
						{ name: 'size', value: 3 },
						{ name: 'class', value: 'quantity form-control' }
					]
				}
			]
		},
		{//10
			key: 'selected_quantity',
			label: lang['Selected'],
			attrs: [
				{ name: 'class', value: "selected_quantity text-right align-middle" }, { name: 'style', value: "text-align:right;" }
			]
		},
		{//11
			label: 'hidden',
			attrs: [{ name: 'style', value: "display:none;" }],
			object: [
				{
					type: 'input', attrs: [
						{ name: 'type', value: 'text' },
						{ name: 'name', value: 'selected_articles[]' }
					]
				}
			], value: 'selected_article_quantity'
		},
		{//12
			key: 'selected_sum',
			label: lang['Sum'],
			attrs: [
				{ name: 'class', value: "text-right align-middle selected_sum" }, { name: 'style', value: "text-align:right;" }
			]
		},
		{//13
			label: lang['Delete'],
			attrs: [{ name: 'class', value: "align-middle" }],
			object: [
				{
					type: 'button',
					attrs: [
						{ name: 'type', value: 'button' },
						{ name: 'disabled', value: true },
						{ name: 'class', value: 'btn btn-danger' },
						{ name: 'onClick', value: 'empty_from_bastet(this);' },
						{ name: 'innerHTML', value: 'Slett <i class="far fa-trash-alt"></i>' }
					]
				}
			]
		},
		{//14
			/**
			 * Hidden field for holding information on mandatory items
			 */
			attrs: [{ name: 'style', value: "display:none;" }],
			object: [
				{
					type: 'input', attrs: [
						{ name: 'type', value: 'hidden' },
						{ name: 'class', value: "mandatory" }
					]
				}
			],
			value: 'mandatory'
		},
		{//15
			/**
			 * Hidden field for holding information on parent_mapping_id
			 */
			attrs: [{ name: 'style', value: "display:none;" }],
			object: [
				{
					type: 'input', attrs: [
						{ name: 'type', value: 'hidden' },
						{ name: 'class', value: "parent_mapping_id" }
					]
				}
			],
			value: 'parent_mapping_id'
		}
	];
	if (typeof completed_reservation_id !== 'undefined')
	{
		colDefsRegulations.push(
			{attrs: [{name: 'style', value: 'display:none;'}], object: [
				{type: 'input', attrs: [{name: 'type', value: 'hidden'}, {name: 'class', value: 'order_line_id'}]}
			], value: 'line_id'},
			{attrs: [{name: 'style', value: 'display:none;'}], object: [
				{type: 'input', attrs: [{name: 'type', value: 'hidden'}, {name: 'name', value: 'order_snapshot'}]}
			], value: 'order_snapshot'}
		);
	}

	populateTableArticles(url, container, colDefsRegulations);

}

$(document).ready(function ()
{
	var resources = initialSelection;
	if (resources.length >= 0)
	{
		if (typeof (application_id) === 'undefined')
		{
			application_id = '';
		}
		if (typeof (reservation_type) === 'undefined')
		{
			reservation_type = '';
		}
		if (typeof (reservation_id) === 'undefined')
		{
			reservation_id = '';
		}
		if (typeof (alloc_template_id) === 'undefined')
		{
			alloc_template_id = '';
		}

		populateTableChkArticles([
		], resources, application_id, reservation_type, reservation_id, alloc_template_id);

	}

});

var post_handle_order_table = function ()
{

	var tr = $('#articles_container').find('tr')[1];

	if (!tr || (typeof completed_reservation_id !== 'undefined' && !tr.querySelector('.mandatory')))
	{
		if (typeof completed_reservation_id !== 'undefined')
		{
			document.getElementById('field_cost').readOnly = false;
			document.querySelector('#form input[type="submit"]').disabled = false;
		}
		return;
	}



	var xTable = tr.parentNode.parentNode;

	set_mandatory(xTable);
	set_sum(xTable);
	if (typeof completed_reservation_id !== 'undefined')
	{
		document.querySelector('#form input[type="submit"]').disabled = false;
	}
};

/**
 * Update resource item
 */
$("#articles_container").on("click", ".resource", function (event)
{
	event.preventDefault();

	/**
	 * Wait for the time-set to be removed before re-calculate
	 */
	setTimeout(function ()
	{
		alert('click');
		//			post_handle_order_table();
	}, 500);
});


function set_mandatory(xTable)
{
	var xTableBody = xTable.childNodes[1];
	var mandatory = xTableBody.getElementsByClassName('mandatory');
	var tr;
	var unit;
	var quantity;
	var selected_quantity;
	var DateHelper = new DateFormatter();
	var _format = date_format + ' H:i';
	var from;
	var to;
	var timespan;
	var sum_minutes = 0;
	var sum_hours = 0;
	var sum_days = 0;

	var datetime = $("#dates-container").find(".datetime");
	var one_day = 1000 * 60 * 60 * 24;
	var day;
	var days = [];

	for (var j = 0; j < datetime.length;)
	{
		if (!datetime[j + 1].value)
		{
			j++;
			j++;
			continue;
		}

		from = DateHelper.parseDate(datetime[j].value, _format);
		to = DateHelper.parseDate(datetime[j + 1].value, _format);
		timespan = Math.abs(to - from) / 36e5;

		sum_minutes = timespan * 60;
		sum_hours += Math.ceil(timespan);
		//		sum_days += Math.ceil(sum_hours / 24);

		day = new Date(from).toISOString().split('T')[0];
		if (!days.includes(day))
		{
			sum_days += Math.ceil((to - from) / one_day);
			days.push(day);
		}

		j++;
		j++;

	}

	//alternative for time (season)

	var hourtime = $("#dates-container").find(".hourtime");
	if (hourtime.length > 0)
	{
		var start_hour = parseInt(hourtime[0].value);
		var start_min = parseInt(hourtime[1].value);
		var end_hour = parseInt(hourtime[2].value);
		var end_min = parseInt(hourtime[3].value);

		sum_minutes = ((end_hour * 60) + end_min) - ((start_hour * 60) + start_min);
		timespan = sum_minutes / 60;

		sum_hours += Math.ceil(timespan);
		sum_days += Math.ceil(sum_hours / 24);

	}


	//Create and append select list
	var tax_code_select = document.createElement("select");
	tax_code_select.id = "tax_code_select";

	//Create and append the options
	for (var i = 0; i < tax_code_list.length; i++)
	{
		var option = document.createElement("option");
		option.value = tax_code_list[i].id;
		option.text = tax_code_list[i].descr;
		tax_code_select.appendChild(option);
	}

	var tax_code_element;
	var unit_price_element;

	for (var i = 0; i < mandatory.length; i++)
	{
		tr = mandatory[i].parentNode.parentNode;
		if (typeof completed_reservation_id !== 'undefined'
			&& (mandatory[i].value || !tr.getElementsByClassName('order_line_id')[0].value))
		{
			tr.classList.add('completed-article-parent');
			tr.childNodes[2].classList.add('completed-article-name');
		}
		if (typeof completed_reservation_id !== 'undefined' && !tr.getElementsByClassName('order_line_id')[0].value)
		{
			tr.childNodes[0].replaceChildren();
			tr.childNodes[9].replaceChildren();
			tr.childNodes[13].replaceChildren();
			continue;
		}
		tax_code_element = tr.childNodes[5];
		tax_code_element.id = 'tax_code_element_' + i;
		tax_code_element.classList.add("bg-light", "article-editable-cell");

		$('#tax_code_element_' + i).on("click", function (event)
		{
			var tax_code_cell = this;
			tax_code_select.value = tax_code_cell.textContent.trim();
			alertify.myAlert(tax_code_select, {
				onConfirm: function ()
				{
					var tax_code_value = $('#tax_code_select').val();
					$(tax_code_cell).html(tax_code_value);

					//Find corresponding percentage
					for (var i = 0; i < tax_code_list.length; i++)
					{
						if (tax_code_list[i].id == tax_code_value)
						{
							var new_percent = parseInt(tax_code_list[i].percent_);
							if (isNaN(new_percent))
							{
								new_percent = 0;
							}
						}
					}

					tax_code_cell.parentNode.childNodes[6].innerHTML = new_percent;
					var ex_tax_price = tax_code_cell.parentNode.childNodes[7];
					//tax
					tax_code_cell.parentNode.childNodes[8].innerHTML = new_percent * parseFloat(ex_tax_price.innerHTML) / 100;

					var selected_quantity = parseFloat(tax_code_cell.parentNode.childNodes[10].innerHTML);
					if (isNaN(selected_quantity))
					{
						selected_quantity = 0;
					}

					var selected_sum = tax_code_cell.parentNode.childNodes[12];
					selected_sum.innerHTML = parseFloat(ex_tax_price.innerHTML) * selected_quantity * (1 + (new_percent / 100));

					var _tr = tax_code_cell.parentNode;
					//					set_basket(_tr);
					set_sum(xTable);

					alertify.success('Ok');
				}
			});

		});

		unit_price_element = tr.childNodes[7];
		unit_price_element.id = 'unit_price_element_' + i;
		unit_price_element.classList.add("bg-light", "article-editable-cell");

		$('#unit_price_element_' + i).on("click", function (event)
		{
			var unit_price_cell = this;
			var tr = this.parentNode;
			var mapping_id = tr.childNodes[1].childNodes[0].value;
			var requestURL = phpGWLink('index.php', { menuaction: "booking.uiarticle_mapping.get_pricing", id: mapping_id, filter_active: true }, true);

			$.getJSON(requestURL, function (result)
			{
				if (result !== null && (result.length > 0 || typeof completed_reservation_id !== 'undefined'))
				{
					//Create and append select list
					var unit_price_select = document.createElement("select");
					unit_price_select.id = "unit_price_select";

					//Create and append the options
					for (var i = 0; i < result.length; i++)
					{
						var option = document.createElement("option");
						option.value = result[i].price;
						option.text = result[i].price;
						if (result[i].remark)
						{
							option.text += " (" + result[i].remark + ")";
						}
						unit_price_select.appendChild(option);
					}

					// Open price selector with an optional extra number field
					alertify.myAlert(unit_price_select, {
						numberField: {
							name: 'custom_amount',
							label: (typeof lang !== 'undefined' && lang['unit cost']) ? lang['unit cost'] : 'Unit Cost',
							value: $(unit_price_cell).html(),
							min: 0,
							step: 0.01
						},
						onConfirm: function ()
						{
							var unit_price_value = $('#unit_price_select').val();

							// Optional: read the custom number field value if provided
							var custom_amount = $("input[name='custom_amount']").val();

							if (custom_amount)
							{
								unit_price_value = parseFloat(custom_amount);
							}

							$(unit_price_cell).html(unit_price_value);

							var tax_percent = unit_price_cell.parentNode.childNodes[6].innerHTML;
							var ex_tax_price = unit_price_cell.parentNode.childNodes[7].innerHTML;
							var tax = unit_price_cell.parentNode.childNodes[8].innerHTML;
							tax = tax_percent * parseFloat(ex_tax_price) / 100;
							unit_price_cell.parentNode.childNodes[8].innerHTML = tax.toFixed(2);

							var selected_quantity = parseFloat(unit_price_cell.parentNode.childNodes[10].innerHTML);
							if (isNaN(selected_quantity))
							{
								selected_quantity = 0;
							}

							var selected_sum = unit_price_cell.parentNode.childNodes[12];
							selected_sum.innerHTML = parseFloat(ex_tax_price) * selected_quantity * (1 + (tax_percent / 100));

							var _tr = unit_price_cell.parentNode;
							//							set_basket(_tr);
							set_sum(xTable);

							alertify.success('Ok');
						}
					});

				}

			});

		});

		if (mandatory[i].value)
		{
			tr.classList.add("table-success");
			tr.childNodes[0].childNodes[0].setAttribute('style', 'display:none;');
			tr.childNodes[9].childNodes[0].setAttribute('style', 'display:none;');//quantity
			tr.childNodes[13].childNodes[0].setAttribute('style', 'display:none;');

			if (typeof completed_reservation_id !== 'undefined')
			{
				continue;
			}

			unit = tr.getElementsByClassName("unit")[0];

			if (unit.innerHTML === 'minute')
			{
				quantity = tr.getElementsByClassName("quantity")[0];
				selected_quantity = tr.getElementsByClassName("selected_quantity")[0];

				if (parseInt(selected_quantity.innerHTML) !== sum_minutes)
				{
					tr.classList.remove("table-success");
					tr.classList.add("table-danger");
					selected_quantity.innerHTML = sum_minutes;
					//					set_basket(tr);
				}
			}
			if (unit.innerHTML === 'hour')
			{
				quantity = tr.getElementsByClassName("quantity")[0];
				selected_quantity = tr.getElementsByClassName("selected_quantity")[0];

				if (parseInt(selected_quantity.innerHTML) !== sum_hours)
				{
					tr.classList.remove("table-success");
					tr.classList.add("table-danger");
					selected_quantity.innerHTML = sum_hours;
					//					set_basket(tr);
				}
			}
			if (unit.innerHTML === 'day')
			{
				quantity = tr.getElementsByClassName("quantity")[0];
				selected_quantity = tr.getElementsByClassName("selected_quantity")[0];

				if (parseInt(selected_quantity.innerHTML) !== sum_days)
				{
					tr.classList.remove("table-success");
					tr.classList.add("table-danger");
					selected_quantity.innerHTML = sum_days;
					//					set_basket(tr);
				}
			}
		}
	}
}


function set_basket(tr)
{
	var completed = typeof completed_reservation_id !== 'undefined';
	var lineId = completed ? tr.getElementsByClassName('order_line_id')[0].value : '';
	if (completed && !lineId)
	{
		return;
	}
	var selected_quantity = completed ? parseFloat(tr.childNodes[10].innerHTML) : parseInt(tr.childNodes[10].innerHTML);
	if (isNaN(selected_quantity))
	{
		selected_quantity = 0;
	}
	var id = tr.childNodes[1].childNodes[0].value;
	var price = parseFloat(tr.childNodes[7].innerText) + parseFloat(tr.childNodes[8].innerText);

	var parent_mapping_id = tr.getElementsByClassName('parent_mapping_id')[0].value;
	//	var selected_quantity = parseInt(quantity);

	/**
	 * the value selected_articles[]
	 * <mapping_id>_<quantity>_<tax_code>_<ex_tax_price>_<parent_mapping_id>
	 */

	var tax_code = tr.childNodes[5].innerHTML;
	if (isNaN(tax_code))
	{
		tax_code = 0;
	}
	var ex_tax_price = tr.childNodes[7].innerHTML;
	var target = tr.childNodes[11].childNodes[0];
	if (completed && !tr.dataset.originalValues)
	{
		tr.dataset.originalValues = [selected_quantity, tax_code, ex_tax_price].join('_');
		tr.dataset.originalSum = tr.childNodes[12].innerHTML;
	}
	if (selected_quantity === 0 && !completed)
	{
		target.value = null;
	}
	else
	{
		target.value = id + '_' + selected_quantity + '_' + tax_code + '_' + ex_tax_price + '_' + parent_mapping_id + (completed ? '_' + lineId : '');
	}

	var elem = tr.childNodes[10];

	elem.innerText = selected_quantity;

	var sum_cell = tr.childNodes[12];
	if (completed)
	{
		if (tr.dataset.originalValues === [selected_quantity, tax_code, ex_tax_price].join('_'))
		{
			sum_cell.innerText = tr.dataset.originalSum;
		}
		else
		{
			var raw = Math.round(selected_quantity * 100) * Math.round(parseFloat(ex_tax_price) * 100);
			var percent = parseFloat(tr.childNodes[6].innerHTML);
			sum_cell.innerText = ((Math.floor((raw + 50) / 100) + Math.floor((raw * percent + 5000) / 10000)) / 100).toFixed(2);
		}
	}
	else
	{
		sum_cell.innerText = (selected_quantity * parseFloat(price)).toFixed(2);
	}

	//	var xTable = tr.parentNode.parentNode;

	//	set_sum(xTable);
}

function add_to_bastet(element)
{
	var tr = element.parentNode.parentNode;
	if (tr.rowIndex == 1 && typeof completed_reservation_id === 'undefined')
	{
		return;
	}

	tr.classList.add("table-success");

	var id = element.parentNode.parentNode.childNodes[1].childNodes[0].value;
	var quantity = element.parentNode.parentNode.childNodes[9].childNodes[0].value;
	var price = parseFloat(element.parentNode.parentNode.childNodes[7].innerText) + parseFloat(element.parentNode.parentNode.childNodes[8].innerText);

	var parent_mapping_id = tr.getElementsByClassName('parent_mapping_id')[0].value;

	/**
	 * set selected items
	 */
	var temp = element.parentNode.parentNode.childNodes[11].childNodes[0].value;

	var selected_quantity = 0;

	if (temp)
	{
		selected_quantity = parseFloat(temp.split("_")[1]);
	}

	selected_quantity = selected_quantity + parseFloat(quantity);

	/**
	 * Reset quantity
	 */
	element.parentNode.parentNode.childNodes[9].childNodes[0].value = 1;
	/**
	 * Reset button to disabled
	 */
	//element.parentNode.parentNode.childNodes[0].childNodes[0].setAttribute('disabled', true);
	element.parentNode.parentNode.childNodes[13].childNodes[0].removeAttribute('disabled');

	/**
	 * the value selected_articles[]
	 * <mapping_id>_<quantity>_<tax_code>_<ex_tax_price>_<parent_mapping_id>
	 */
	var tax_code = element.parentNode.parentNode.childNodes[5].innerHTML;
	if (isNaN(tax_code))
	{
		tax_code = 0;
	}
	var ex_tax_price = element.parentNode.parentNode.childNodes[7].innerHTML;
	var target = element.parentNode.parentNode.childNodes[11].childNodes[0];
	target.value = id + '_' + selected_quantity + '_' + tax_code + '_' + ex_tax_price + '_' + parent_mapping_id;

	var elem = element.parentNode.parentNode.childNodes[10];

	// add text
	elem.innerText = selected_quantity;

	var sum_cell = element.parentNode.parentNode.childNodes[12];
	sum_cell.innerText = (selected_quantity * parseFloat(price)).toFixed(2);

	var xTable = element.parentNode.parentNode.parentNode.parentNode;

	set_sum(xTable);
}

function set_sum(xTable)
{
	var tableFooter = xTable.tFoot;
	if (tableFooter)
	{
		tableFooter.parentNode.removeChild(tableFooter);
	}

	var xTableBody = xTable.childNodes[1];

	var selected_sum = xTableBody.getElementsByClassName('selected_sum');

	var tr;

	var temp_total_sum = 0;
	for (var i = 0; i < selected_sum.length; i++)
	{
		tr = selected_sum[i].parentNode;
		set_basket(tr);

		if (selected_sum[i].innerHTML > 0)
		{
			tr.classList.add("table-success");
			var cell = $(selected_sum[i]).parents().children()[13];
			if (typeof completed_reservation_id === 'undefined' || !tr.getElementsByClassName('mandatory')[0].value)
			{
				$(cell).children()[0].removeAttribute('disabled');
			}

			temp_total_sum = parseFloat(temp_total_sum) + parseFloat(selected_sum[i].innerHTML);
			selected_sum[i].innerHTML = parseFloat(selected_sum[i].innerHTML).toFixed(2);
		}
	}

	var tableFooter = document.createElement('tfoot');
	tableFooter.id = 'tfoot';
	var tableFooterTr = document.createElement('tr');
	var tableFooterTrTd = document.createElement('td');

	tableFooterTrTd.setAttribute('colspan', 9);
	tableFooterTrTd.innerHTML = "Sum:";
	tableFooterTr.appendChild(tableFooterTrTd);
	var tableFooterTrTd2 = document.createElement('td');
	tableFooterTrTd2.setAttribute('id', 'sum_price_table');
	tableFooterTrTd2.classList.add("text-right");

	tableFooterTrTd2.innerHTML = temp_total_sum.toFixed(2);

	tableFooterTr.appendChild(tableFooterTrTd2);
	tableFooterTr.appendChild(document.createElement('td'));

	tableFooter.appendChild(tableFooterTr);
	xTable.appendChild(tableFooter);

	if (document.getElementById('hospitality_orders_container') && typeof update_event_cost === 'function'
		&& (typeof hospitality_application_only === 'undefined' || !hospitality_application_only))
	{
		update_event_cost();
	}
	else
	{
		$('#field_cost').val(temp_total_sum.toFixed(2));
	}
}

function empty_from_bastet(element)
{
	var tr = element.parentNode.parentNode;
	tr.classList.remove("table-success");

	/**
	 * Reset quantity
	 */
	element.parentNode.parentNode.childNodes[9].childNodes[0].value = 1;//quantity
	element.parentNode.parentNode.childNodes[10].innerText = '';
	element.parentNode.parentNode.childNodes[11].childNodes[0].value = '';
	element.parentNode.parentNode.childNodes[12].innerText = '';

	/**
	 * Reset button to disabled
	 */
	//	element.parentNode.parentNode.childNodes[0].childNodes[0].setAttribute('disabled', true);
	element.parentNode.parentNode.childNodes[13].childNodes[0].setAttribute('disabled', true);

	var xTableBody = element.parentNode.parentNode.parentNode;
	var selected_sum = xTableBody.getElementsByClassName('selected_sum');

	var temp_total_sum = 0;
	for (var i = 0; i < selected_sum.length; i++)
	{
		if (selected_sum[i].innerHTML)
		{
			temp_total_sum = parseFloat(temp_total_sum) + parseFloat(selected_sum[i].innerHTML);
		}
	}

	$(xTableBody.parentNode).find('#sum_price_table').html(temp_total_sum.toFixed(2));

	var xTable = element.parentNode.parentNode.parentNode.parentNode;

	set_sum(xTable);

}


function populateTableArticles(url, container, colDefs)
{
	var table_class = '';
	if (template_set === 'bootstrap')
	{
		table_class = 'table table-bordered table-hover table-sm table-responsive';
	}
	else
	{
		table_class = 'pure-table pure-table-bordered';
	}
	createTable(container, url, colDefs, '', table_class, null, post_handle_order_table);
}


/**
 * Dialogs factory
 *
 * @name      {string}   Dialog name.
 * @Factory   {Function} Dialog factory function.
 * @transient {Boolean}  Indicates whether to create a singleton or transient dialog.
 * @base      {String}   The name of an existing dialog to inherit from.
 *
 * alertify.dialog(name, Factory, transient, base)
 *
 */

if (!alertify.myAlert)
{
	//define a new dialog
	alertify.dialog('myAlert', function factory()
	{
		return {
			main: function (select_options, opts)
			{
				this.onConfirm = opts && opts.onConfirm;
				var wrap = document.createElement('div');
				var selectEl = null;

				// Append provided content (DOM element or HTML string)
				if (select_options instanceof HTMLElement)
				{
					wrap.appendChild(select_options);
					if (select_options.tagName && select_options.tagName.toLowerCase() === 'select')
					{
						selectEl = select_options;
					} else if (select_options.querySelector)
					{
						selectEl = select_options.querySelector('select');
					}
				}
				else if (typeof select_options === 'string')
				{
					var div = document.createElement('div');
					div.innerHTML = select_options;
					wrap.appendChild(div);
					selectEl = div.querySelector('select');
				}

				// Optional custom number field
				// if an option from the select_options is chosen, I want to clear the input field

				if (opts && opts.numberField)
				{
					var nf = opts.numberField || {};
					var fieldId = nf.id || ('custom_number_' + Date.now());

					var label = document.createElement('label');
					label.setAttribute('for', fieldId);
					label.textContent = nf.label || nf.name || 'Value';
					label.style.display = 'block';
					label.style.marginTop = '0.5rem';

					var input = document.createElement('input');
					input.type = 'number';
					if (nf.name) input.name = nf.name; // caller-chosen name
					input.id = fieldId;
					if (nf.value != null) input.value = nf.value;
					if (nf.min != null) input.min = nf.min;
					if (nf.max != null) input.max = nf.max;
					if (nf.step != null)
					{
						input.step = nf.step;
					} else
					{
						input.step = '0.01'; // default to two decimals
					}
					// Help mobile keyboards and browsers accept decimals
					input.inputMode = 'decimal';
					input.className = 'form-control';

					wrap.appendChild(label);
					wrap.appendChild(input);

					// When the user selects an option, set the custom input to the selected value
					if (selectEl)
					{
						selectEl.addEventListener('change', function ()
						{
							var v = selectEl.value;
							if (v !== undefined && v !== null && v !== '')
							{
								var num = parseFloat(v);
								input.value = isNaN(num) ? '' : num.toFixed(2);
							} else
							{
								input.value = '';
							}
						});
					}
				}

				this.setContent(wrap);
			},
			callback: function ()
			{
				if (typeof this.onConfirm === 'function')
				{
					this.onConfirm();
				}
			},
			setup: function ()
			{
				return {
					buttons: [

						/*button defintion*/
						{
							/* button label */
							text: 'OK',

							/*bind a keyboard key to the button: Enter */
							key: 13,

							/* indicate if closing the dialog should trigger this button action */
							invokeOnClose: false,

							/* custom button class name  */
							className: alertify.defaults.theme.ok,

							/* custom button attributes  */
							attrs: { attribute: 'value' },

							/* Defines the button scope, either primary (default) or auxiliary */
							scope: 'primary',

							/* The will conatin the button DOMElement once buttons are created */
							element: undefined
						}

					],
					focus: { element: 0 },
					options: {
						title: 'Endre mva eller pris', // Set your custom title here
						message: 'Endre mva eller pris',
						onclose: function ()
						{
							//							console.log($('#tax_code_select'));

							//							custom_tax_code = $('#tax_code_select').val();
						}
					}
				};
			},
			prepare: function ()
			{
				//		this.setContent(this.message);
			},
			hooks: {
				// triggered when the dialog is shown, this is seperate from user defined onshow
				onshow: function ()
				{
				},
				// triggered when the dialog is closed, this is seperate from user defined onclose
				onclose: function ()
				{
					//console.log($(this).find('select'));
				},
				// triggered when a dialog option gets updated.
				// IMPORTANT: This will not be triggered for dialog custom settings updates ( use settingUpdated instead).
				onupdate: function ()
				{
				}
			}
		};
	});
}

