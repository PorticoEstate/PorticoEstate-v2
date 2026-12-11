const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../src/modules/helpdesk/js/base/tts.add.js'), 'utf8');

function fixture(preference, content)
{
	const textarea = { name: 'details', value: '' };
	const form = { textarea };
	let submitted;
	const validators = {};
	const editor = {
		getContent: () => content,
		save: () => { textarea.value = content; }
	};
	const $ = value =>
	{
		if (value === '#form' || value === form || (value && value[0] === form))
		{
			return { 0: form, attr: () => '/save', serialize: () => '' };
		}
		return { on() {}, text() { return this; }, insertAfter() { return this; } };
	};
	$.formUtils = { addValidator: validator => { validators[validator.name] = validator.validatorFunction; } };
	$.ajax = options => { submitted = options.data; };
	class FormData
	{
		constructor(target) { this.values = { [target.textarea.name]: target.textarea.value }; }
		get(name) { return this.values[name]; }
	}
	const context = {
		$, document: { getElementById: id => id === 'new_note' ? textarea : null },
		window: { FormData }, FormData, html_editor: preference,
		tinymce: { get: id => id === 'new_note' ? editor : null },
		JqueryPortico: { autocompleteHelper() {} }, phpGWLink: () => ''
	};
	vm.runInNewContext(source, context);
	return { context, validators, textarea, submitted: () => submitted };
}

for (const preference of ['tinymce', 'ckeditor'])
{
	test(`${preference} submits current editor HTML under the actual textarea name`, () =>
	{
		const f = fixture(preference, '<p>Updated</p>');
		f.context.ajax_submit_form('save');
		assert.equal(f.submitted().get('details'), '<p>Updated</p>');
	});

	test(`${preference} validates and synchronizes the editor content`, () =>
	{
		const f = fixture(preference, '<p>Details</p>');
		assert.equal(f.validators.new_note(), true);
		assert.equal(f.textarea.value, '<p>Details</p>');
		const empty = fixture(preference, '');
		assert.equal(empty.validators.new_note(), false);
	});
}
