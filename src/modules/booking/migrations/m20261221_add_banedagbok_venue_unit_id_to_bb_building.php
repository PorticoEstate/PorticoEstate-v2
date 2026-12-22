<?php

use App\modules\phpgwapi\services\Migration\Migration;

return new class extends Migration
{
	public string $description = 'Add banedagbok_venue_unit_id to bb_building (part of GH issue 1583). It links a building to a venue unit in Banedagboka (the number after venueUnitId= in its link), so the citizen calendar can show the matches played there for the building\'s resources that have no venue of their own; bb_resource.banedagbok_venue_unit_id still wins for a resource that has one. PHP only stores and exposes the id: the Next.js client fetches the matches. NULL means not linked, which is every pre-existing row. The named CHECK keeps the column to positive ids, as a second guard behind the building form and the property import, which both refuse anything but a positive whole number without leading zeros. No index: the value is read per building, never searched. The migration must run BEFORE the code that lists the field in booking_sobuilding, or every bb_building read and write through it fails.';

	private const TABLE = 'bb_building';
	private const COLUMN = 'banedagbok_venue_unit_id';
	private const CHECK = 'bb_building_banedagbok_venue_unit_id_check';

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
