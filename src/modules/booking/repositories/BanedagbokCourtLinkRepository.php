<?php

namespace App\modules\booking\repositories;

use App\Database\Db;
use PDO;

/**
 * The links from the courts of a building's Banedagboka venue to the building's resources
 * (bb_building_banedagbok_court, part of GH issue 1583).
 *
 * Each row stores the venue it was made for. A row is EFFECTIVE, that is it decides where a match is shown, only when
 *   - its venue_unit_id equals the building's current bb_building.banedagbok_venue_unit_id: after any change of the
 *     building's venue (the building form, the property import or SQL) the old rows stop applying by construction,
 *     with no trigger and no clean-up, and their courts count as not linked until the admin links them again;
 *   - its resource is still in the building (bb_building_resource);
 *   - its resource has no venue of its own (bb_resource.banedagbok_venue_unit_id IS NULL): a resource's own venue wins,
 *     so a link to such a resource is inert.
 * A row that is not effective is kept, so the admin can see it. One made for another venue is deleted only when the
 * admin marks it on the building form (deleteStale()).
 */
class BanedagbokCourtLinkRepository
{
	/** bb_building_banedagbok_court.court_name is varchar(200). */
	public const COURT_NAME_MAX = 200;

	private Db $db;

	public function __construct(?Db $db = null)
	{
		$this->db = $db ?? Db::getInstance();
	}

	/**
	 * A court name as it is stored: entities decoded, whitespace collapsed and trimmed; '' when nothing is left.
	 * The legacy form's string sanitising (Sanitizer::clean_value 'string') encodes «(», «)» and «;» TWICE, «(» as
	 * «&amp;#40;», so one decode would store «&#40;»: the name is decoded until it no longer changes (at most three
	 * times, which undoes the sanitiser and leaves a name that is itself entity text after that unchanged). The
	 * sanitiser also writes «--» as two minus signs (Db::stripslashes undoes the same). A resource's own court name
	 * (booking_soresource::preValidate) follows the same rule.
	 */
	public static function normaliseCourtName(string $name): string
	{
		for ($i = 0; $i < 3; $i++)
		{
			$decoded = html_entity_decode(str_replace('&#8722;&#8722;', '--', $name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
			if ($decoded === $name)
			{
				break;
			}
			$name = $decoded;
		}
		return trim(preg_replace('/\s+/u', ' ', $name) ?? '');
	}

	/**
	 * The key two spellings of one court share: the stored spelling in lower case, and in Unicode NFC when intl is
	 * loaded. The Next client compares courts the same way (courtKey in external-matches-handler.ts).
	 */
	public static function courtKey(string $normalisedName): string
	{
		if (class_exists('Normalizer'))
		{
			$normalised = \Normalizer::normalize($normalisedName, \Normalizer::FORM_C);
			if (is_string($normalised))
			{
				$normalisedName = $normalised;
			}
		}
		return mb_strtolower($normalisedName, 'UTF-8');
	}

	/**
	 * The building's effective links, grouped by court: what the citizen calendar uses. Not filtered by active or
	 * hidden_in_frontend: a court linked only to a hidden or inactive resource is shown nowhere, which the Next client
	 * can tell from a court that is not linked at all (shown in the lane) only if it gets those links too.
	 *
	 * @return array<int, array{court: string, resource_ids: int[]}> sorted by court, then resource id
	 */
	public function effectiveLinks(int $buildingId): array
	{
		$stmt = $this->db->prepare(
			'SELECT l.court_name, l.resource_id
			   FROM bb_building_banedagbok_court l
			   JOIN bb_building b ON b.id = l.building_id AND b.banedagbok_venue_unit_id = l.venue_unit_id
			   JOIN bb_building_resource br ON br.building_id = l.building_id AND br.resource_id = l.resource_id
			   JOIN bb_resource r ON r.id = l.resource_id
			  WHERE l.building_id = :building_id
			    AND r.banedagbok_venue_unit_id IS NULL
			  ORDER BY l.court_name, l.resource_id'
		);
		$stmt->execute([':building_id' => $buildingId]);

		$courts = [];
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row)
		{
			$court = (string)$row['court_name'];
			if (!isset($courts[$court]))
			{
				$courts[$court] = ['court' => $court, 'resource_ids' => []];
			}
			$courts[$court]['resource_ids'][] = (int)$row['resource_id'];
		}
		return array_values($courts);
	}

	/**
	 * Every saved row of the building, effective or not, for the admin's court table. Each row says why it does not
	 * apply, if it does not:
	 *   stale            made for another venue than the building's current one, or the building has no venue now;
	 *   resource_in_building / resource_own_venue   as the effective rule above;
	 *   effective        none of the above.
	 *
	 * @return array<int, array{venue_unit_id: int, court_name: string, resource_id: int, resource_name: string,
	 *     stale: bool, resource_in_building: bool, resource_own_venue: bool, effective: bool}>
	 */
	public function allLinks(int $buildingId): array
	{
		$stmt = $this->db->prepare(
			'SELECT l.venue_unit_id, l.court_name, l.resource_id, r.name AS resource_name,
			        (b.banedagbok_venue_unit_id IS DISTINCT FROM l.venue_unit_id) AS stale,
			        (br.resource_id IS NOT NULL) AS resource_in_building,
			        (r.banedagbok_venue_unit_id IS NOT NULL) AS resource_own_venue
			   FROM bb_building_banedagbok_court l
			   JOIN bb_building b ON b.id = l.building_id
			   JOIN bb_resource r ON r.id = l.resource_id
			   LEFT JOIN bb_building_resource br ON br.building_id = l.building_id AND br.resource_id = l.resource_id
			  WHERE l.building_id = :building_id
			  ORDER BY l.venue_unit_id, l.court_name, l.resource_id'
		);
		$stmt->execute([':building_id' => $buildingId]);

		$links = [];
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row)
		{
			$stale = self::bool($row['stale']);
			$inBuilding = self::bool($row['resource_in_building']);
			$ownVenue = self::bool($row['resource_own_venue']);
			$links[] = [
				'venue_unit_id' => (int)$row['venue_unit_id'],
				'court_name' => (string)$row['court_name'],
				'resource_id' => (int)$row['resource_id'],
				'resource_name' => (string)$this->db->unmarshal($row['resource_name'], 'string'),
				'stale' => $stale,
				'resource_in_building' => $inBuilding,
				'resource_own_venue' => $ownVenue,
				'effective' => !$stale && $inBuilding && !$ownVenue,
			];
		}
		return $links;
	}

	/**
	 * The building's resources, inactive and hidden ones too, for the admin's court table. One with a venue of its own
	 * (own_venue) cannot be linked to a court of the building's venue.
	 *
	 * @return array<int, array{id: int, name: string, active: bool, own_venue: bool}> sorted by name
	 */
	public function buildingResources(int $buildingId): array
	{
		$stmt = $this->db->prepare(
			'SELECT r.id, r.name, (r.active = 1) AS active, (r.banedagbok_venue_unit_id IS NOT NULL) AS own_venue
			   FROM bb_resource r
			   JOIN bb_building_resource br ON br.resource_id = r.id
			  WHERE br.building_id = :building_id
			  ORDER BY r.name, r.id'
		);
		$stmt->execute([':building_id' => $buildingId]);

		return array_map(fn(array $row): array => [
			'id' => (int)$row['id'],
			'name' => (string)$this->db->unmarshal($row['name'], 'string'),
			'active' => self::bool($row['active']),
			'own_venue' => self::bool($row['own_venue']),
		], $stmt->fetchAll(PDO::FETCH_ASSOC));
	}

	/**
	 * Turns the posted courts into the rows to store, or null when the set must be refused as a whole. Refused: a court
	 * that is not text, empty after normalising or longer than COURT_NAME_MAX characters; a resource id that is not a
	 * positive whole number; a resource that is not in the building or has a venue of its own.
	 * A court posted with no resources is not linked and gives no row. Courts that differ only by case or spacing are
	 * one court, stored with the first spelling posted; a resource given twice for one court is one row.
	 *
	 * @param array<int|string, mixed> $courts each ['court' => string, 'resource_ids' => array]
	 * @return array<int, array{court: string, resource_id: int}>|null
	 */
	public function prepareLinks(int $buildingId, array $courts): ?array
	{
		$spellings = [];
		$rows = [];
		$resourceIds = [];
		foreach ($courts as $entry)
		{
			if (!is_array($entry) || !isset($entry['court']) || !is_string($entry['court']))
			{
				return null;
			}
			$court = self::normaliseCourtName($entry['court']);
			if ($court === '' || mb_strlen($court, 'UTF-8') > self::COURT_NAME_MAX)
			{
				return null;
			}
			$ids = $entry['resource_ids'] ?? [];
			if (!is_array($ids))
			{
				return null;
			}
			$key = self::courtKey($court);
			$spellings[$key] ??= $court;
			foreach ($ids as $id)
			{
				$id = is_int($id) ? (string)$id : $id;
				if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,9}$/', $id) || (int)$id > 2147483647)
				{
					return null;
				}
				$rows[$key . "\0" . $id] = ['court' => $spellings[$key], 'resource_id' => (int)$id];
				$resourceIds[(int)$id] = true;
			}
		}

		if ($this->unlinkableResourceIds($buildingId, array_keys($resourceIds)) !== [])
		{
			return null;
		}
		return array_values($rows);
	}

	/**
	 * The ids among $resourceIds that cannot be linked in the building: not in it (bb_building_resource), or with a
	 * venue of their own.
	 *
	 * @param int[] $resourceIds
	 * @return int[]
	 */
	public function unlinkableResourceIds(int $buildingId, array $resourceIds): array
	{
		$resourceIds = array_values(array_unique(array_map('intval', $resourceIds)));
		if ($resourceIds === [])
		{
			return [];
		}
		$placeholders = implode(',', array_fill(0, count($resourceIds), '?'));
		$stmt = $this->db->prepare(
			"SELECT r.id
			   FROM bb_resource r
			   JOIN bb_building_resource br ON br.resource_id = r.id AND br.building_id = ?
			  WHERE r.id IN ({$placeholders})
			    AND r.banedagbok_venue_unit_id IS NULL"
		);
		$stmt->execute(array_merge([$buildingId], $resourceIds));
		$linkable = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
		return array_values(array_diff($resourceIds, $linkable));
	}

	/**
	 * What identifies a link in its building, as the building form posts it to have the link deleted. A key that has
	 * been through the form's sanitising is the same again after normaliseCourtName().
	 *
	 * @param array{venue_unit_id: int, court_name: string, resource_id: int} $link as allLinks() returns it
	 */
	public static function linkKey(array $link): string
	{
		return $link['venue_unit_id'] . '|' . $link['resource_id'] . '|' . self::normaliseCourtName($link['court_name']);
	}

	/**
	 * Deletes the links marked on the building form. Only links to an earlier venue can be deleted: a link is refused
	 * when it was made for the venue the building has now or for the one being saved, which it applies to after the
	 * save, and when the building has no such link (any more). Whether its resource could be linked today does not
	 * matter. The building's row is locked, so its venue cannot be changed by anybody else until the save is done.
	 *
	 * Runs in the save's transaction, before the building is written. False when any link is refused: the caller rolls
	 * the whole save back.
	 *
	 * @param int|null $venueBeingSaved the venue the building gets by this save, null for none
	 * @param array<int|string, mixed> $keys the posted linkKey()s
	 */
	public function deleteStale(int $buildingId, ?int $venueBeingSaved, array $keys): bool
	{
		if (!$this->db->get_transaction())
		{
			throw new \LogicException('deleteStale() runs in the transaction of the save: a refusal must undo it');
		}
		$lock = $this->db->prepare('SELECT id FROM bb_building WHERE id = :building_id FOR UPDATE');
		$lock->execute([':building_id' => $buildingId]);

		$links = [];
		foreach ($this->allLinks($buildingId) as $link)
		{
			$links[self::linkKey($link)] = $link;
		}
		$delete = $this->db->prepare(
			'DELETE FROM bb_building_banedagbok_court
			  WHERE building_id = :building_id AND venue_unit_id = :venue_unit_id AND court_name = :court_name AND resource_id = :resource_id'
		);
		foreach ($keys as $key)
		{
			$link = is_string($key) ? $links[self::normaliseCourtName($key)] ?? null : null;
			if ($link === null || !$link['stale'] || $link['venue_unit_id'] === $venueBeingSaved)
			{
				return false;
			}
			$delete->execute([
				':building_id' => $buildingId,
				':venue_unit_id' => $link['venue_unit_id'],
				':court_name' => $link['court_name'],
				':resource_id' => $link['resource_id'],
			]);
			if ($delete->rowCount() !== 1)
			{
				return false;
			}
		}
		return true;
	}

	/**
	 * Replaces the building's links for one venue with $rows (as prepareLinks() returns them). The rows the building
	 * has for other venues are kept: they do not apply, and the admin deletes them (deleteStale()). Runs in one
	 * transaction, or in the caller's when one is open.
	 *
	 * @param array<int, array{court: string, resource_id: int}> $rows
	 */
	public function replaceForVenue(int $buildingId, int $venueUnitId, array $rows): void
	{
		$ownTransaction = !$this->db->get_transaction();
		if ($ownTransaction)
		{
			$this->db->transaction_begin();
		}
		try
		{
			$delete = $this->db->prepare(
				'DELETE FROM bb_building_banedagbok_court WHERE building_id = :building_id AND venue_unit_id = :venue_unit_id'
			);
			$delete->execute([':building_id' => $buildingId, ':venue_unit_id' => $venueUnitId]);

			$insert = $this->db->prepare(
				'INSERT INTO bb_building_banedagbok_court (building_id, venue_unit_id, court_name, resource_id)
				 VALUES (:building_id, :venue_unit_id, :court_name, :resource_id)'
			);
			foreach ($rows as $row)
			{
				$insert->execute([
					':building_id' => $buildingId,
					':venue_unit_id' => $venueUnitId,
					':court_name' => $row['court'],
					':resource_id' => $row['resource_id'],
				]);
			}

			if ($ownTransaction)
			{
				$this->db->transaction_commit();
			}
		}
		catch (\Throwable $e)
		{
			if ($ownTransaction)
			{
				$this->db->transaction_abort();
			}
			throw $e;
		}
	}

	/** PDO pgsql gives booleans as bool; other drivers as 't'/'f' or 1/0. */
	private static function bool($value): bool
	{
		return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
	}
}
