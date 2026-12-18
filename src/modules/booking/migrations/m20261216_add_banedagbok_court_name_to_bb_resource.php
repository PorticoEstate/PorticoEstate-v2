<?php

use App\modules\phpgwapi\services\Migration\Migration;

return new class extends Migration
{
	public string $description = 'Add banedagbok_court_name to bb_resource (part of GH issue 1583). It narrows a resource linked to a Banedagboka venue (banedagbok_venue_unit_id) to the matches played on one court of that venue, named exactly as Banedagboka names it (e.g. «Eidsvåghallen - Mini 1»). PHP only stores and exposes the name: the Next.js client compares it with each match\'s court. NULL means every court of the venue, which is every pre-existing row and today\'s behaviour. The named CHECK keeps a set value from being blank, as a second guard behind the form, which stores an empty field as NULL. No index: the value is read per resource, never searched. The migration must run BEFORE the code that lists the field in booking_soresource, or every bb_resource read and write through it fails.';

	private const TABLE = 'bb_resource';
	private const COLUMN = 'banedagbok_court_name';
	private const CHECK = 'bb_resource_banedagbok_court_name_check';

	public function up(): void
	{
		$this->assertTableExists(self::TABLE);

		$this->ensureColumn(self::TABLE, self::COLUMN, [
			'type' => 'varchar',
			'precision' => 200,
			'nullable' => true,
		]);

		if (!$this->constraintExists(self::TABLE, self::CHECK))
		{
			$this->sql("ALTER TABLE " . self::TABLE . " ADD CONSTRAINT " . self::CHECK . " CHECK (btrim(" . self::COLUMN . ") <> '')");
		}
	}
};
