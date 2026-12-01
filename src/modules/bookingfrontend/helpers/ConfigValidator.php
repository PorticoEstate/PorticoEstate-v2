<?php

namespace App\modules\bookingfrontend\helpers;

use App\modules\bookingfrontend\models\BookingfrontendConfig;
use App\modules\phpgwapi\services\Translation;

/**
 * Refuses bookingfrontend settings when the site configuration is saved in admin.
 * admin uiconfig calls validate() before it stores the posted settings; a refused
 * setting keeps its stored value and its message is shown on the page.
 */
class ConfigValidator
{
	/**
	 * processing_time_info («Tips mens du venter») is refused when it has text in some
	 * language but leaves an enabled language without any (BookingfrontendConfig::
	 * missingLanguages). The enabled languages are the installed ones, the languages the
	 * editor shows a tab for (GET /api/languages reads the same list).
	 *
	 * @param array $newsettings the posted settings
	 * @return array<string, string> refused setting => lang key of its message
	 */
	public static function validate(array $newsettings): array
	{
		$enabled = array_keys(Translation::getInstance()->get_installed_langs());

		$refused = [];
		if (BookingfrontendConfig::missingLanguages($newsettings['processing_time_info'] ?? null, $enabled))
		{
			$refused['processing_time_info'] = 'bookingfrontend.tips_while_waiting_text_incomplete';
		}
		return $refused;
	}
}
