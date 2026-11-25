<?php

namespace App\modules\bookingfrontend\helpers;

/**
 * «Deaktiver søknad (frontend)» is stored twice: bb_building.deactivate_application and
 * bb_resource.deactivate_application. An application or a booking may be made for a resource only when it is set
 * neither on the resource nor on the building the application is booked under; either one set refuses it
 * (ref #1567). It is the rule the client draws in deactivation-utils.ts (isApplicationDeactivated, with the building
 * being viewed) and the websocket server applies in booking/application-deactivation.ts: one predicate, here
 * written once for PHP.
 *
 * A resource may be held by several buildings (bb_building_resource), so the rule is about the building the
 * application is booked under, not about every building that holds the resource: a room listed under an open
 * building and a closed one is bookable under the open one. Three arms refuse, each alone:
 *   1. the resource's own flag is set;
 *   2. the building the application is booked under has the flag;
 *   3. that building does not hold the resource (a request that names an unrelated open building cannot get past
 *      arm 2 that way).
 *
 * Where no building is named (a payload without a building_id, 0, or a value that is no id), no building can be
 * judged, so ANY building that holds the resource having the flag refuses it, besides arm 1. That is never more
 * lenient than naming a building, so leaving the building out gains nothing.
 *
 * The application process is not touched: this refuses a create, it changes no status.
 */
final class ApplicationDeactivation
{
	/** @var \PDO|\App\Database\Db */
	private $db;

	/** @param \PDO|\App\Database\Db $db */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * The predicate as SQL, for a SELECT that aliases bb_resource as $resource:
	 *   SELECT r.*, <predicate> AS application_deactivated FROM bb_resource r ...
	 *
	 * With a building (the one the application is booked under) the three arms of the class comment; without one,
	 * the resource's flag or ANY holding building's flag. $buildingId is an int, so it is written as the literal it is.
	 */
	public static function deactivatedSql(string $resource = 'r', ?int $buildingId = null): string
	{
		if ($buildingId === null)
		{
			return "({$resource}.deactivate_application <> 0
				OR EXISTS (
					SELECT 1
					FROM bb_building_resource deact_br
					JOIN bb_building deact_b ON deact_b.id = deact_br.building_id
					WHERE deact_br.resource_id = {$resource}.id AND deact_b.deactivate_application <> 0
				))";
		}

		return "({$resource}.deactivate_application <> 0
			OR EXISTS (
				SELECT 1 FROM bb_building named_b
				WHERE named_b.id = {$buildingId} AND named_b.deactivate_application <> 0
			)
			OR NOT EXISTS (
				SELECT 1 FROM bb_building_resource named_br
				WHERE named_br.building_id = {$buildingId} AND named_br.resource_id = {$resource}.id
			))";
	}

	/**
	 * The building an application is booked under, as a caller sends it: a positive number, else none. A bool counts
	 * as the id it is stored as, as in resourceIds(): the repository binds the raw value and PDO stores `true` as '1',
	 * so a payload with `"building_id": true` is stored under building 1 and is therefore judged under building 1
	 * (`false` names no building: the write that follows cannot store it). ApplicationRepository::
	 * resolveBuildingName() reads through this method, so the building judged, the id stored and the name stored are
	 * one reading.
	 *
	 * @param mixed $buildingId
	 */
	public static function buildingId($buildingId): ?int
	{
		if (is_bool($buildingId))
		{
			$buildingId = (int)$buildingId;
		}

		return is_numeric($buildingId) && (int)$buildingId > 0 ? (int)$buildingId : null;
	}

	/**
	 * Resource ids as a caller sends them: numeric values become ints, anything else is left out (the write that
	 * follows refuses it by itself, an id that is no integer cannot be stored).
	 *
	 * @param mixed $resources
	 * @return int[]
	 */
	public static function resourceIds($resources): array
	{
		if (!is_array($resources))
		{
			return [];
		}

		$ids = [];
		foreach ($resources as $resource)
		{
			if (is_array($resource) && isset($resource['id']))
			{
				$resource = $resource['id'];
			}
			// A bool counts: PDO stores `true` as '1', which is the resource with id 1
			if (is_int($resource) || is_bool($resource) || is_float($resource) || (is_string($resource) && is_numeric($resource)))
			{
				$ids[(int)$resource] = (int)$resource;
			}
		}

		return array_values($ids);
	}

	/**
	 * The resources among $resources an application may not be made for, booked under $buildingId.
	 *
	 * @param mixed $resources ids, or rows with an `id`
	 * @param mixed $buildingId the building the application is booked under, as a caller sends it; none: any building
	 * @return array<int, array{id: int, name: string}> in id order; empty when none is refused
	 */
	public function deactivated($resources, $buildingId = null): array
	{
		$ids = self::resourceIds($resources);
		if (empty($ids))
		{
			return [];
		}

		$placeholders = implode(',', array_fill(0, count($ids), '?'));
		$stmt = $this->db->prepare(
			"SELECT r.id, r.name FROM bb_resource r
			WHERE r.id IN ({$placeholders}) AND " . self::deactivatedSql('r', self::buildingId($buildingId)) . "
			ORDER BY r.id"
		);
		$stmt->execute($ids);

		return array_map(
			static fn(array $row): array => ['id' => (int)$row['id'], 'name' => (string)$row['name']],
			$stmt->fetchAll(\PDO::FETCH_ASSOC)
		);
	}

	/**
	 * @param mixed $resources ids, or rows with an `id`
	 * @param mixed $buildingId the building the application is booked under; none: any building
	 * @throws ApplicationDeactivatedException When any of them is refused
	 */
	public function assertAllowed($resources, $buildingId = null): void
	{
		$refused = $this->deactivated($resources, $buildingId);
		if (!empty($refused))
		{
			throw new ApplicationDeactivatedException(array_column($refused, 'id'), array_column($refused, 'name'));
		}
	}

	/**
	 * The resources refused across applications (a cart), each judged under the building ITS application is booked
	 * under.
	 *
	 * @param array<int, array> $applications rows with `building_id` and `resources` (ids, or rows with an `id`)
	 * @return array<int, array{id: int, name: string}> in id order, each resource once
	 */
	public function deactivatedIn(array $applications): array
	{
		$refused = [];
		foreach ($applications as $application)
		{
			foreach ($this->deactivated($application['resources'] ?? [], $application['building_id'] ?? null) as $row)
			{
				$refused[$row['id']] = $row;
			}
		}
		ksort($refused);

		return array_values($refused);
	}

	/**
	 * @param array<int, array> $applications as for deactivatedIn()
	 * @throws ApplicationDeactivatedException When a resource of any of them is refused
	 */
	public function assertAllowedIn(array $applications): void
	{
		$refused = $this->deactivatedIn($applications);
		if (!empty($refused))
		{
			throw new ApplicationDeactivatedException(array_column($refused, 'id'), array_column($refused, 'name'));
		}
	}
}
