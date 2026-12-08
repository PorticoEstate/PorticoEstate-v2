<?php
	/**
	 * Bookingfrontend - configuration hook
	 *
	 * @author Sigurd Nes <sigurdne@online.no>
	 * @copyright Copyright (C) 2010 Free Software Foundation, Inc. http://www.fsf.org/
	 * @license http://www.gnu.org/licenses/gpl.html GNU General Public License
	 * @package phpgroupware
	 * @subpackage Bookingfrontend
	 * @category hooks
	 * @version $Id: hook_config.inc.php 4237 2009-11-27 23:17:21Z sigurd $
	 */
	/*
	  This program is free software: you can redistribute it and/or modify
	  it under the terms of the GNU General Public License as published by
	  the Free Software Foundation, either version 2 of the License, or
	  (at your option) any later version.

	  This program is distributed in the hope that it will be useful,
	  but WITHOUT ANY WARRANTY; without even the implied warranty of
	  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
	  GNU General Public License for more details.

	  You should have received a copy of the GNU General Public License
	  along with this program.  If not, see <http://www.gnu.org/licenses/>.
	 */

	/**
	 * Get HTML selectbox with supported remote authentication
	 *
	 * @param $config
	 * @return string HTML select box
	 */
	function authentication( $config )
	{
		$selected = $config['authentication_method'];

		$dirname = PHPGW_SERVER_ROOT . "/bookingfrontend/inc/custom/{$GLOBALS['phpgw_info']['user']['domain']}";
		$dirname = PHPGW_SERVER_ROOT . "/bookingfrontend/inc/custom/default";

		$find = array('/_/', '/\.php$/');
		$replace = array(' ', '');

		$file_list = array();
		$dir = new DirectoryIterator($dirname);
		if (is_object($dir))
		{
			foreach ($dir as $file)
			{

				if ($file->isDot() || !$file->isFile() || !$file->isReadable())
				{
					continue;
				}

				$file_list[] = array
					(
					'id' => (string)$file,
					'name' => preg_replace($find, $replace, $file),
					'selected' => $file == $selected ? 'selected' : ''
				);
			}
		}

		$lang_select = lang('select method');
		$out = <<<HTML
				<option value="">{$lang_select}</option>";
HTML;

		foreach ($file_list as $file)
		{
			$out .= <<<HTML
				<option value="{$file['id']}"{$file['selected']}>{$file['name']}</option>";
HTML;
		}
		return $out;
	}

	function get_name_from_external( $config )
	{
		$selected = $config['get_name_from_external'];

		$dirname = PHPGW_SERVER_ROOT . "/bookingfrontend/inc/custom/{$GLOBALS['phpgw_info']['user']['domain']}";
		$dirname = PHPGW_SERVER_ROOT . "/bookingfrontend/inc/custom/default";

		$find = array('/_/', '/\.php$/');
		$replace = array(' ', '');

		$file_list = array();
		$dir = new DirectoryIterator($dirname);
		if (is_object($dir))
		{
			foreach ($dir as $file)
			{

				if ($file->isDot() || !$file->isFile() || !$file->isReadable())
				{
					continue;
				}

				$file_list[] = array
					(
					'id' => (string)$file,
					'name' => preg_replace($find, $replace, $file),
					'selected' => $file == $selected ? 'selected' : ''
				);
			}
		}

		$lang_select = lang('select method');
		$out = <<<HTML
				<option value="">{$lang_select}</option>";
HTML;

		foreach ($file_list as $file)
		{
			$out .= <<<HTML
				<option value="{$file['id']}"{$file['selected']}>{$file['name']}</option>";
HTML;
		}
		return $out;

	}

	/**
	 * The editor for processing_time_info, the text of the «Tips mens du venter» box on a
	 * pending application in the Next client. It is the multi-language text component the
	 * hospitality article description uses (booking/html/base/components/multi_language_text),
	 * so the text is kept per language, language code => text.
	 *
	 * Its textareas post as newsettings[processing_time_info][<language>], which the config
	 * stores as an array. With every language blank the setting is posted empty instead, so it
	 * is removed and the client shows its standard text. Should the component not load, nothing
	 * is posted for the setting and the stored text is kept.
	 *
	 * A save is refused while some language has text and another has none, not even from its
	 * pair (a red tab; the component's isComplete()). The browser stops the submit here, and
	 * the server refuses the setting too (helpers\ConfigValidator, the same rule).
	 *
	 * Stored values go in data attributes, JSON-encoded and HTML-escaped, with "{" written as
	 * an entity: the config template removes anything that looks like {name} from the page.
	 *
	 * @param array|null $config the stored bookingfrontend config
	 * @return string HTML
	 */
	function bookingfrontend_processing_time_info( $config )
	{
		$component = 'booking/html/base/components/multi_language_text/multi_language_text';
		phpgwapi_css::getInstance()->add_external_file("{$component}.css");
		phpgwapi_js::getInstance()->add_external_file("{$component}.js");

		$escape = function ( $text )
		{
			return str_replace('{', '&#123;', htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
		};
		$attribute = function ( $value ) use ( $escape )
		{
			return $escape(json_encode($value, JSON_UNESCAPED_UNICODE));
		};

		$texts = \App\modules\bookingfrontend\models\BookingfrontendConfig::localizedText($config['processing_time_info'] ?? null);
		$value = $attribute($texts ?: new stdClass());
		$placeholder = $attribute(lang('bookingfrontend.processing_time_info'));
		$fallback_hint = $attribute(lang('booking.uses_fallback'));
		$incomplete = $escape(lang('bookingfrontend.tips_while_waiting_text_incomplete'));

		return <<<HTML
			<input type="hidden" id="processing-time-info-clear" name="newsettings[processing_time_info]" value="" disabled="disabled"/>
			<div id="processing-time-info-mlt" data-value="{$value}" data-placeholder="{$placeholder}" data-fallback-hint="{$fallback_hint}"></div>
			<div id="processing-time-info-error" class="ds-validation-message" data-color="danger" data-size="sm" role="alert" hidden>{$incomplete}</div>
			<script>
				(function () {
					var container = document.getElementById('processing-time-info-mlt');
					var clear = document.getElementById('processing-time-info-clear');
					var message = document.getElementById('processing-time-info-error');
					var field = null;

					function filled(values) {
						return Object.keys(values).some(function (code) { return values[code].trim() !== ''; });
					}

					function refused() {
						return filled(field.getValue()) && !field.isComplete();
					}

					function post(values) {
						var any = filled(values);
						var inputs = container.querySelectorAll('[data-mlt-input]');
						for (var i = 0; i < inputs.length; i++) {
							if (any) {
								inputs[i].name = 'newsettings[processing_time_info][' + inputs[i].dataset.mltInput + ']';
							} else {
								inputs[i].removeAttribute('name');
							}
						}
						clear.disabled = any;
						if (field && !refused()) {
							message.hidden = true;
						}
					}

					MultiLanguageText.fetchLanguages().then(function (languages) {
						field = new MultiLanguageText(container, {
							languages: languages,
							inputType: 'textarea',
							placeholder: JSON.parse(container.dataset.placeholder),
							fallbackHintPrefix: JSON.parse(container.dataset.fallbackHint),
							value: JSON.parse(container.dataset.value),
							onChange: post
						});
						post(field.getValue());
					});

					container.closest('form').addEventListener('submit', function (event) {
						if (!field || (event.submitter && event.submitter.name === 'cancel')) {
							return;
						}
						if (refused()) {
							event.preventDefault();
							message.hidden = false;
						}
					});
				})();
			</script>
HTML;
	}