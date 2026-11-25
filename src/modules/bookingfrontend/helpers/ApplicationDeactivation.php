<?php

namespace App\modules\bookingfrontend\helpers;

/**
 * «Deaktiver søknad (frontend)» is stored twice: bb_building.deactivate_application and
 * bb_resource.deactivate_application. An application or a booking may be made for a resource only when BOTH are 0;
 * either one set refuses it (ref #1567). It is the rule the client draws in deactivation-utils.ts
 * (isApplicationDeactivated) and the websocket server applies in booking/application-deactivation.ts: one
 * predicate, here written once for PHP.
 *
 * The rule does not depend on anything the caller sends: a resource is refused when ANY building that holds it has
 * the flag, whichever building the caller names. A resource no building holds is judged by its own flag.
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
	 */
	public static function deactivatedSql(string $resource = 'r'): string
	{
		return "({$resource}.deactivate_application <> 0
			OR EXISTS (
				SELECT 1
				FROM bb_building_resource deact_br
				JOIN bb_building deact_b ON deact_b.id = deact_br.building_id
				WHERE deact_br.resource_id = {$resource}.id AND deact_b.deactivate_application <> 0
			))";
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
	 * The resources among $resources an application may not be made for.
	 *
	 * @param mixed $resources ids, or rows with an `id`
	 * @return array<int, array{id: int, name: string}> in id order; empty when none is refused
	 */
	public function deactivated($resources): array
	{
		$ids = self::resourceIds($resources);
		if (empty($ids))
		{
			return [];
		}

		$placeholders = implode(',', array_fill(0, count($ids), '?'));
		$stmt = $this->db->prepare(
			"SELECT r.id, r.name FROM bb_resource r
			WHERE r.id IN ({$placeholders}) AND " . self::deactivatedSql('r') . "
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
	 * @throws ApplicationDeactivatedException When any of them is refused
	 */
	public function assertAllowed($resources): void
	{
		$refused = $this->deactivated($resources);
		if (!empty($refused))
		{
			throw new ApplicationDeactivatedException(array_column($refused, 'id'), array_column($refused, 'name'));
		}
	}
}
