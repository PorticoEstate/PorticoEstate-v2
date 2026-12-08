<?php

namespace App\modules\bookingfrontend\models;

use App\traits\SerializableTrait;

/**
 * @OA\Schema(
 *     schema="BookingfrontendConfig",
 *     type="object",
 *     title="BookingfrontendConfig",
 *     description="Bookingfrontend Configuration model"
 * )
 * @Exclude
 */
class BookingfrontendConfig
{
    use SerializableTrait;


    /**
     * @OA\Property(type="string")
     */
    public $anonymous_passwd;

    /**
     * @OA\Property(type="string")
     */
    public $anonymous_user;

    /**
     * @OA\Property(type="string")
     */
    public $authentication_method;

    /**
     * @OA\Property(type="string")
	 * @Expose
	 * @ParseBool
     */
    public $develope_mode;

    /**
     * @OA\Property(type="string")
     */
    public $footer_info;

    /**
     * @OA\Property(type="string")
     */
    public $footer_privacy_link;

    /**
     * @OA\Property(type="string")
     */
    public $site_title;

    /**
     * @OA\Property(type="string")
     */
    public $soap_password;

    /**
     * @OA\Property(type="string")
     */
    public $test_ssn;

    /**
     * @OA\Property(type="string")
     */
    public $usecookies;

    /**
     * @OA\Property(type="string")
	 * @Expose
     */
    public $url_uustatus;

    /**
     * @OA\Property(type="string")
	 * @Expose
     */
    public $url_system_feedback;

    /**
     * @OA\Property(type="array", @OA\Items(type="integer"))
	 * @Expose
     */
    public $highlighted_buildings = [];

    /**
     * @OA\Property(type="boolean")
	 * @Expose
	 * @ParseBool
     */
    public $close_calendar_without_season = false;

    /**
     * When true, the Next client does not show the price category (#1477): not
     * the shared "who are you applying as" choice, the per-resource switch or the
     * category's name. The applicant then chooses a price per resource, as before
     * categories. Visibility only: prices, stored data and the server are unchanged.
     * Unset means shown.
     *
     * @OA\Property(type="boolean")
	 * @Expose
	 * @ParseBool
     */
    public $hide_price_category = false;

    /**
     * When true, users who explicitly selected the old template stay on it.
     * When false (default), the new client is forced for paths that have a
     * new-client alternative (see phpgwapi StartPoint redirect map).
     *
     * @OA\Property(type="boolean")
	 * @Expose
	 * @ParseBool
     */
    public $allow_old_template = false;

    /**
     * Languages that stand in for each other when one has no text: Bokmål and
     * Nynorsk. The same pairs as the multi-language text component
     * (booking/html/base/components/multi_language_text, _fallbackPairs), whose
     * tabs show a language covered by its pair as yellow, not red.
     */
    public const LANGUAGE_PAIRS = ['nn' => 'no', 'no' => 'nn'];

    /**
     * The text of the «Tips mens du venter» box on a pending application in the
     * Next client, per language, as an admin wrote it in the multi-language text
     * component: language code => text, the shape of the hospitality article
     * description. A language without text of its own gets its pair's
     * (LANGUAGE_PAIRS), so the client takes the reader's language or nothing.
     * Null when no language has text: the property is then left out and the
     * client shows its standard text.
     *
     * @OA\Property(type="object", nullable=true, description="Multi-language text: {no: '...', nn: '...', en: '...'}")
     * @Expose
     */
    public $processing_time_info = null;

    public function __construct(?array $data)
    {
        if (is_array($data))
        {
            foreach ($data as $key => $value)
            {
                if (property_exists($this, $key))
                {
                    $this->$key = $value;
                }
            }
        }

        if (is_string($this->highlighted_buildings))
        {
            $this->highlighted_buildings = array_values(array_filter(
                array_map('intval', explode(',', $this->highlighted_buildings))
            ));
        }

        $this->processing_time_info = self::withLanguagePairs(self::localizedText($this->processing_time_info));
    }

    /**
     * A per-language text stored from the multi-language text component on the
     * admin config page (an array, language code => text), cleaned for display:
     * the languages whose text is not blank, trimmed. Null when none is left or
     * when the value is not such an array.
     *
     * @param mixed $value
     * @return array<string, string>|null
     */
    public static function localizedText($value): ?array
    {
        if (!is_array($value))
        {
            return null;
        }

        $texts = [];
        foreach ($value as $language => $text)
        {
            if (is_string($language) && preg_match('/^[a-z]{2,3}$/', $language) && is_string($text) && trim($text) !== '')
            {
                $texts[$language] = trim($text);
            }
        }

        return $texts ?: null;
    }

    /**
     * The texts with each language that has none filled from its pair
     * (LANGUAGE_PAIRS), when the pair has text.
     *
     * @param array<string, string>|null $texts as from localizedText()
     * @return array<string, string>|null
     */
    public static function withLanguagePairs(?array $texts): ?array
    {
        if (!$texts)
        {
            return null;
        }

        foreach (self::LANGUAGE_PAIRS as $language => $pair)
        {
            if (!isset($texts[$language]) && isset($texts[$pair]))
            {
                $texts[$language] = $texts[$pair];
            }
        }

        return $texts;
    }

    /**
     * The enabled languages a per-language text leaves without text: empty
     * themselves, and their pair (LANGUAGE_PAIRS) empty too. These are the red
     * tabs of the multi-language text component. Empty when every enabled
     * language is covered, or when the text is empty in every language, which
     * means «use the standard text».
     *
     * @param mixed $value the posted or stored value, language code => text
     * @param string[] $enabled the enabled language codes
     * @return string[]
     */
    public static function missingLanguages($value, array $enabled): array
    {
        $texts = self::withLanguagePairs(self::localizedText($value));
        if (!$texts)
        {
            return [];
        }

        return array_values(array_filter($enabled, function ($language) use ($texts)
        {
            return !isset($texts[$language]);
        }));
    }
}