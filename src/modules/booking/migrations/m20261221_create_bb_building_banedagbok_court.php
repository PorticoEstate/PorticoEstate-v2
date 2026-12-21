<?php

use App\modules\phpgwapi\services\Migration\Migration;

return new class extends Migration
{
	public string $description = 'Create bb_building_banedagbok_court (part of GH issue 1583): which of the building\'s resources show the matches played on a court of the building\'s Banedagboka venue. One row per court and resource, so one court can go to several resources and several courts to one. A court with no row is not linked. Each row stores the venue it was made for (venue_unit_id), and a link applies only while it equals bb_building.banedagbok_venue_unit_id: after any change of the building\'s venue, by the building form, the property import or SQL, the old rows stop applying without a trigger, and the admin sees them as links to an earlier venue until they are removed. The court is named as Banedagboka names it (e.g. «Eidsvåghallen - Mini 1»); the name is a property of the place, which the operator ruled may be stored (2026-12-21). Rows go with their building or resource (ON DELETE CASCADE). The index on resource_id serves the cascade from bb_resource. The migration must run BEFORE the code that reads the table (bookingfrontend BuildingController::show), or every building page of the citizen frontend fails.';

	private const TABLE = 'bb_building_banedagbok_court';

	public function up(): void
	{
		$this->assertTableExists('bb_building');
		$this->assertTableExists('bb_resource');

		$this->createTable(self::TABLE, [
			'fd' => [
				'building_id' => ['type' => 'int', 'precision' => 4, 'nullable' => false],
				'venue_unit_id' => ['type' => 'int', 'precision' => 4, 'nullable' => false],
				'court_name' => ['type' => 'varchar', 'precision' => 200, 'nullable' => false],
				'resource_id' => ['type' => 'int', 'precision' => 4, 'nullable' => false],
			],
			'pk' => ['building_id', 'venue_unit_id', 'court_name', 'resource_id'],
			'fk' => [],
			'ix' => [],
			'uc' => [],
		]);

		// createTable() has no ON DELETE option, so the foreign keys and the CHECKs are added here.
		$constraints = [
			'bb_building_banedagbok_court_building_id_fkey' => 'FOREIGN KEY (building_id) REFERENCES bb_building (id) ON DELETE CASCADE',
			'bb_building_banedagbok_court_resource_id_fkey' => 'FOREIGN KEY (resource_id) REFERENCES bb_resource (id) ON DELETE CASCADE',
			'bb_building_banedagbok_court_venue_unit_id_check' => 'CHECK (venue_unit_id > 0)',
			'bb_building_banedagbok_court_court_name_check' => "CHECK (btrim(court_name) <> '')",
		];
		foreach ($constraints as $name => $definition)
		{
			if (!$this->constraintExists(self::TABLE, $name))
			{
				$this->sql("ALTER TABLE " . self::TABLE . " ADD CONSTRAINT {$name} {$definition}");
			}
		}

		$this->addIndex(self::TABLE, 'bb_building_banedagbok_court_resource_id_idx', 'resource_id');
	}
};
