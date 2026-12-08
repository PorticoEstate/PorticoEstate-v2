$(function ()
{
	$('#bulk-from, #bulk-to').select2({ width: '16em' }).on('select2:open', function ()
	{
		var resultsId = 'select2-' + this.id + '-results';
		$('.select2-search__field').filter(function ()
		{
			return $(this).attr('aria-controls') === resultsId;
		}).each(function () { this.focus(); });
	});

	var from = $('#bulk-from');
	var initialFrom = from.val();
	from.on('change', function ()
	{
		if (this.value !== initialFrom)
		{
			this.form.requestSubmit();
		}
	});
	from.closest('form').find('button[type="submit"]').hide();

	$('#bulk-to').on('invalid', function (event)
	{
		event.preventDefault();
		$('#bulk-to-error').text(this.validationMessage).prop('hidden', false);
		$(this).select2('open');
	}).on('change', function ()
	{
		$('#bulk-to-error').prop('hidden', true);
	});

	var checkboxes = $('.bulk-application');
	$('#bulk-select-all').on('click', function () { checkboxes.prop('checked', true); });
	$('#bulk-select-none').on('click', function () { checkboxes.prop('checked', false); });
	$('#bulk-assign-form').on('submit', function ()
	{
		var ids = checkboxes.filter(':checked').map(function () { return Number(this.value); }).get();
		$('#bulk-application-ids').val(JSON.stringify(ids));
	});
});
