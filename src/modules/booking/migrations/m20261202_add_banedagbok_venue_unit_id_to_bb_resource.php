<?php

use App\modules\phpgwapi\services\Migration\Migration;

return new class extends Migration
{
	public string $description = 'Add banedagbok_venue_unit_id to bb_resource (part of GH issue 1583). It links a resource to a venue unit in Banedagboka (the match diary of handball.no, the number after venueUnitId= in its link), so the citizen calendar can show the matches played there. PHP only stores and exposes the id: the Next.js client fetches the matches. NULL means not linked, which is every pre-existing row. The named CHECK keeps the column to positive ids, as a second guard behind the form validation. No index: the value is read per resource, never searched. The migration must run BEFORE the code that lists the field in booking_soresource, or every bb_resource read and write through it fails.';

	private const TABLE = 'bb_resource';
	private const COLUMN = 'banedagbok_venue_unit_id';
	private const CHECK = 'bb_resource_banedagbok_venue_unit_id_check';

	public function up(): void
	{
		$this->assertTableExists(self::TABLE);

		$this->ensureColumn(self::TABLE, self::COLUMN, [
			'type' => 'int',
			'precision' => 4,
			'nullable' => true,
		]);

		if (!$this->constraintExists(self::TABLE, self::CHECK))
		{
			$this->sql("ALTER TABLE " . self::TABLE . " ADD CONSTRAINT " . self::CHECK . " CHECK (" . self::COLUMN . " > 0)");
		}
	}
};
