<?php

namespace App\modules\booking\helpers;

/**
 * The rule for a Banedagbok venue unit id (handball.no's venueUnitId, part of GH issue 1583), shared by every writer
 * of one: the resource form (booking_soresource), the building form (booking_sobuilding) and property's generic
 * table import of bb_building (import_conversion).
 *
 * A valid id is a positive integer that fits a PostgreSQL int4, or its decimal text: digits only, no sign, no leading
 * zero, at most 2147483647. «033848», «+33848», « 33848» (untrimmed), «3.5», «0» and «2147483648» are refused. It is
 * the PHP twin of the Next client's parsePositiveInt4. The CHECK (> 0) on each column is the second guard; it cannot
 * see a leading zero, because PostgreSQL casts «033848» to 33848 before the CHECK runs.
 */
final class BanedagbokVenueUnitId
{
	/**
	 * True for a positive integer, or its decimal text without sign or leading zero,
	 * that fits a PostgreSQL int4.
	 */
	public static function isValid($value): bool
	{
		if (is_int($value))
		{
			return $value > 0 && $value <= 2147483647;
		}
		if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/', $value))
		{
			return false;
		}
		return (int)$value <= 2147483647;
	}
}
