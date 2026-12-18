<?php

namespace App\modules\booking\repositories;

use App\Database\Db;
use App\modules\booking\helpers\ApplicationHold;
use App\modules\booking\models\ApplicationComment;
use App\modules\booking\models\Date;
use App\modules\booking\models\Document;
use App\modules\booking\models\Order;
use PDO;

/**
 * Read-oriented repository for the admin application show page.
 *
 * Each data concern has its own fetch method so the controller
 * can compose exactly the payload it needs.
 */
class ApplicationRepository
{
	private Db $db;

	public function __construct()
	{
		$this->db = Db::getInstance();
	}

	// ── Core ────────────────────────────────────────────────────────────

	public function getById(int $id): ?array
	{
		$stmt = $this->db->prepare("SELECT * FROM bb_application WHERE id = :id");
		$stmt->execute([':id' => $id]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		return $row ?: null;
	}

	/**
	 * Fetch multiple applications by ID in a single query.
	 *
	 * @param int[] $ids
	 * @return array<int, array> Keyed by application ID.
	 */
	public function getByIds(array $ids): array
	{
		if (empty($ids)) {
			return [];
		}
		$placeholders = implode(',', array_map('intval', $ids));
		$stmt = $this->db->prepare(
			"SELECT * FROM bb_application WHERE id IN ({$placeholders})"
		);
		$stmt->execute();
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		$map = [];
		foreach ($rows as $row) {
			$map[(int) $row['id']] = $row;
		}
		return $map;
	}

	// ── Dates ───────────────────────────────────────────────────────────

	public function fetchDates(int $applicationId): array
	{
		$stmt = $this->db->prepare(
			"SELECT id, application_id, from_, to_
			 FROM bb_application_date
			 WHERE application_id = :id
			 ORDER BY from_"
		);
		$stmt->execute([':id' => $applicationId]);
		return $stmt->fetchAll(PDO::FETCH_ASSOC);
	}

	// ── Resources ───────────────────────────────────────────────────────

	/**
	 * Returns resource IDs linked to an application.
	 */
	public function fetchResourceIds(int $applicationId): array
	{
		$stmt = $this->db->prepare(
			"SELECT resource_id FROM bb_application_resource WHERE application_id = :id"
		);
		$stmt->execute([':id' => $applicationId]);
		return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'resource_id');
	}

	/**
	 * IDs of every resource linked to a building.
	 *
	 * @return int[]
	 */
	public function fetchBuildingResourceIds(int $buildingId): array
	{
		$stmt = $this->db->prepare(
			"SELECT resource_id FROM bb_building_resource WHERE building_id = :id"
		);
		$stmt->execute([':id' => $buildingId]);
		return array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'resource_id'));
	}

	// ── Allocation recurrence groups ────────────────────────────────────

	/**
	 * Every distinct recurrence group the application's allocations already carry,
	 * oldest first. Deactivated members are included on purpose: a member that was
	 * switched off still belongs to the series, and leaving it out would let a
	 * re-run mint a second id for a series that already has one.
	 *
	 * @return int[]
	 */
	public function findAllocationGroupIdsForApplication(int $applicationId): array
	{
		$stmt = $this->db->prepare(
			"SELECT DISTINCT allocation_group_id FROM bb_allocation"
			. " WHERE application_id = :id AND allocation_group_id IS NOT NULL"
			. " ORDER BY allocation_group_id"
		);
		$stmt->execute([':id' => $applicationId]);
		return array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'allocation_group_id'));
	}

	/**
	 * Mint a recurrence group id. The sequence is the same one the legacy
	 * minters use, so ids stay unique across every path that groups.
	 */
	public function nextAllocationGroupId(): int
	{
		$stmt = $this->db->prepare("SELECT nextval('seq_bb_allocation_group') AS allocation_group_id");
		$stmt->execute();
		return (int) $stmt->fetchColumn();
	}

	/**
	 * Stamp a whole run's allocations with their group in ONE statement.
	 *
	 * The model this service writes through declares no allocation_group_id, so
	 * the group has to be written after the rows exist. Doing it as a single
	 * statement rather than one per row means a failure leaves the entire run
	 * ungrouped - visible and re-runnable - instead of grouping half a series,
	 * which is the failure the group id exists to prevent.
	 *
	 * @param int[] $allocationIds
	 * @return int rows stamped
	 */
	public function setAllocationGroupForIds(array $allocationIds, int $groupId): int
	{
		$ids = array_values(array_filter(array_map('intval', $allocationIds)));
		if (!$ids || $groupId <= 0) {
			return 0;
		}
		$placeholders = implode(',', $ids);
		$stmt = $this->db->prepare(
			"UPDATE bb_allocation SET allocation_group_id = :g WHERE id IN ({$placeholders})"
		);
		$stmt->execute([':g' => $groupId]);
		return $stmt->rowCount();
	}

	/**
	 * Resource (and building) names are stored HTML-entity-encoded in the DB, and
	 * some are double-encoded (e.g. "&amp;#40;" for "("). Decode repeatedly until
	 * stable so the display value is clean before it reaches the re-encoding view
	 * layer. (The proper fix is to clean the stored data, but this keeps the UI
	 * correct regardless.)
	 */
	private function decodeEntities(?string $value): string
	{
		$value = (string) $value;
		for ($i = 0; $i < 3 && strpos($value, '&') !== false; $i++) {
			$decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			if ($decoded === $value) {
				break;
			}
			$value = $decoded;
		}
		return $value;
	}

	/**
	 * Returns full resource rows (id, name, building_id, etc.) for an application.
	 */
	public function fetchResources(int $applicationId): array
	{
		$stmt = $this->db->prepare(
			"SELECT r.id, r.name, r.active, r.simple_booking,
			        r.direct_booking, r.activity_id, br.building_id
			 FROM bb_resource r
			 JOIN bb_application_resource ar ON r.id = ar.resource_id
			 LEFT JOIN bb_building_resource br ON r.id = br.resource_id
			 WHERE ar.application_id = :id"
		);
		$stmt->execute([':id' => $applicationId]);
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		foreach ($rows as &$row) {
			$row['name'] = $this->decodeEntities($row['name']);
		}
		return $rows;
	}

	/**
	 * Map of resource_id => name for a list of IDs.
	 */
	public function getResourceNames(array $resourceIds): array
	{
		if (empty($resourceIds)) {
			return [];
		}
		$placeholders = implode(',', array_map('intval', $resourceIds));
		$stmt = $this->db->prepare(
			"SELECT id, name FROM bb_resource WHERE id IN ({$placeholders})"
		);
		$stmt->execute();
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		$map = [];
		foreach ($rows as $r) {
			$map[(int) $r['id']] = $this->decodeEntities($r['name']);
		}
		return $map;
	}

	// ── Agegroups ───────────────────────────────────────────────────────

	/**
	 * Application's agegroup entries (with reference names joined in).
	 */
	public function fetchAgegroups(int $applicationId): array
	{
		$stmt = $this->db->prepare(
			"SELECT ag.id, ag.name, ag.sort, aag.male, aag.female
			 FROM bb_application_agegroup aag
			 JOIN bb_agegroup ag ON aag.agegroup_id = ag.id
			 WHERE aag.application_id = :id
			 ORDER BY ag.sort"
		);
		$stmt->execute([':id' => $applicationId]);
		return $stmt->fetchAll(PDO::FETCH_ASSOC);
	}

	// ── Audience ────────────────────────────────────────────────────────

	/**
	 * IDs of target audiences selected for this application.
	 */
	public function fetchTargetAudienceIds(int $applicationId): array
	{
		$stmt = $this->db->prepare(
			"SELECT ta.id
			 FROM bb_application_targetaudience ata
			 JOIN bb_targetaudience ta ON ata.targetaudience_id = ta.id
			 WHERE ata.application_id = :id
			 ORDER BY ta.sort"
		);
		$stmt->execute([':id' => $applicationId]);
		return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'id');
	}

	/**
	 * All audience entries (reference list for name lookup).
	 * Optionally filtered by top-level activity.
	 */
	public function fetchAllAudiences(int $activityId = 0): array
	{
		$sql = "SELECT id, name, activity_id FROM bb_targetaudience WHERE active = 1";
		$params = [];
		if ($activityId > 0) {
			$sql .= " AND activity_id = :activity_id";
			$params[':activity_id'] = $activityId;
		}
		$sql .= " ORDER BY sort";
		$stmt = $this->db->prepare($sql);
		$stmt->execute($params);
		return $stmt->fetchAll(PDO::FETCH_ASSOC);
	}

	// ── Comments ────────────────────────────────────────────────────────

	public function fetchComments(int $applicationId): array
	{
		$stmt = $this->db->prepare(
			"SELECT id, application_id, time, author, comment, type, element_type, element_id
			 FROM bb_application_comment
			 WHERE application_id = :id
			 ORDER BY time DESC"
		);
		$stmt->execute([':id' => $applicationId]);
		return (new ApplicationCommentElementRepository())->attachElements($stmt->fetchAll(PDO::FETCH_ASSOC));
	}

	// ── Internal notes (admin only) ─────────────────────────────────────

	public function fetchInternalNotes(int $applicationId): array
	{
		// Legacy store: phpgw_history_log status 'C', same call shape as the
		// legacy page (class.uiapplication.inc.php:4671). return_array()'s
		// 'datetime' comes back through from_timestamp() as a unix-seconds
		// int, not a timestamp string — reformat it, or the frontend's
		// `new Date(note.created)` reads it as milliseconds and renders 1970.
		try {
			$rows = \CreateObject('phpgwapi.historylog', 'booking', '.application')
				->return_array([], ['C'], 'history_timestamp', 'ASC', $applicationId);
		} catch (\Throwable $e) {
			// Swallowed to preserve pre-existing behavior of this method — see
			// task 25229 handoff: a read path that silently returns [] on
			// failure is its own defect and hides the next one the same way.
			return [];
		}

		$notes = [];
		foreach ($rows as $row) {
			$notes[] = [
				'id'          => (int) $row['id'],
				// Same raw store, same two legacy raw-HTML sinks as the read at
				// class.uiapplication.inc.php:4671 (bootstrap/application.xsl:1433
				// disable-output-escaping="yes", digdir/application.twig:937 |raw);
				// purify here too so this REST-served value is safe regardless of
				// which surface ends up rendering it.
				'content'     => \Sanitizer::decode_then_purify($row['new_value']),
				'created'     => date(Db::datetime_format(), (int) $row['datetime']),
				'author_name' => $row['owner'],
			];
		}
		return $notes;
	}

	// ── Associations ────────────────────────────────────────────────────

	public function countAssociations(int $applicationId): int
	{
		try {
			$stmt = $this->db->prepare(
				"SELECT COUNT(*) FROM bb_application_association WHERE application_id = :id"
			);
			$stmt->execute([':id' => $applicationId]);
			return (int) $stmt->fetchColumn();
		} catch (\Throwable $e) {
			return 0;
		}
	}

	// ── Hospitality orders ──────────────────────────────────────────────

	/**
	 * Count hospitality orders still awaiting a decision across the given
	 * applications. Only 'pending' is unprocessed — 'confirmed' and
	 * 'cancelled' are both settled decisions and do not count.
	 *
	 * Throws on a database failure rather than reporting zero. This count
	 * gates Accept, and zero is the value that UNLOCKS it: swallowing the
	 * error here would turn any database fault into a silent permit. Callers
	 * decide what an uncomputable count means for them — see
	 * ApplicationService::acceptApplication (blocks) and
	 * ApplicationController::show (blocks, but keeps the page renderable).
	 *
	 * @throws \PDOException on a database failure.
	 */
	public function countPendingHospitalityOrders(array $applicationIds): int
	{
		if (empty($applicationIds)) {
			return 0;
		}

		$params = [];
		$placeholders = [];
		foreach (array_values($applicationIds) as $i => $appId) {
			$placeholders[] = ':app' . $i;
			$params[':app' . $i] = (int) $appId;
		}

		$stmt = $this->db->prepare(
			"SELECT COUNT(*) FROM bb_hospitality_order
			 WHERE status = 'pending'
			   AND application_id IN (" . implode(',', $placeholders) . ")"
		);
		$stmt->execute($params);
		return (int) $stmt->fetchColumn();
	}

	/**
	 * Fetch linked allocations/bookings/events for this application.
	 */
	public function fetchAssociations(int $applicationId): array
	{
		try {
			$stmt = $this->db->prepare(
				"SELECT id, type, application_id, from_, to_, active, cost
				 FROM bb_application_association
				 WHERE application_id = :id
				 ORDER BY from_ NULLS LAST"
			);
			$stmt->execute([':id' => $applicationId]);
			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (\Throwable $e) {
			return [];
		}
	}

	// ── Combined / related applications ─────────────────────────────────

	/**
	 * Get the group of related applications (parent + children sharing the same parent_id).
	 *
	 * @return array ['application_ids' => int[], 'parent_id' => ?int, 'total_count' => int]
	 */
	public function getRelatedApplications(int $applicationId): array
	{
		$app = $this->getById($applicationId);
		if (!$app) {
			return ['application_ids' => [$applicationId], 'parent_id' => null, 'total_count' => 1];
		}

		$parentId = !empty($app['parent_id']) ? (int) $app['parent_id'] : null;
		if (!$parentId) {
			return ['application_ids' => [$applicationId], 'parent_id' => null, 'total_count' => 1];
		}

		// All applications in this group share the same parent_id
		$stmt = $this->db->prepare(
			"SELECT id FROM bb_application WHERE parent_id = :parent_id ORDER BY id"
		);
		$stmt->execute([':parent_id' => $parentId]);
		$ids = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'id');

		// Ensure the parent itself is included
		if (!in_array($parentId, $ids)) {
			array_unshift($ids, $parentId);
		}

		return [
			'application_ids' => array_map('intval', $ids),
			'parent_id'       => $parentId,
			'total_count'     => count($ids),
		];
	}

	// ── Collision detection ─────────────────────────────────────────────

	/**
	 * Check whether a timeslot has a collision (allocation, event or block).
	 */
	public function hasCollision(array $resourceIds, string $from, string $to): bool
	{
		if (empty($resourceIds)) {
			return false;
		}
		$rids = implode(',', array_map('intval', $resourceIds));

		$sql = "SELECT 1 FROM (
			SELECT id FROM bb_allocation a
			JOIN bb_allocation_resource ar ON a.id = ar.allocation_id
			WHERE ar.resource_id IN ({$rids}) AND a.active = 1
			  AND a.from_ < :to1 AND a.to_ > :from1
			UNION ALL
			SELECT id FROM bb_event e
			JOIN bb_event_resource er ON e.id = er.event_id
			WHERE er.resource_id IN ({$rids}) AND e.active = 1
			  AND e.from_ < :to2 AND e.to_ > :from2
			UNION ALL
			SELECT id FROM bb_booking b
			JOIN bb_booking_resource br ON b.id = br.booking_id
			WHERE br.resource_id IN ({$rids}) AND b.active = 1
			  AND b.from_ < :to3 AND b.to_ > :from3
		) sub LIMIT 1";

		$stmt = $this->db->prepare($sql);
		$stmt->execute([
			':from1' => $from, ':to1' => $to,
			':from2' => $from, ':to2' => $to,
			':from3' => $from, ':to3' => $to,
		]);
		return (bool) $stmt->fetch();
	}

	// ── Collision details ───────────────────────────────────────────────

	/**
	 * Return detail rows for every conflicting item in a time range.
	 * Similar to hasCollision() but returns type/name/times instead of bool.
	 *
	 * @return array<array{id:int, type:string, name:string, from_:string, to_:string, application_id:?int}>
	 */
	public function getCollisionDetails(array $resourceIds, string $from, string $to): array
	{
		if (empty($resourceIds)) {
			return [];
		}
		$rids = implode(',', array_map('intval', $resourceIds));

		$sql = "
			SELECT a.id, 'allocation' AS type,
			       COALESCE(o.name, '') AS name, a.from_, a.to_, a.application_id
			FROM bb_allocation a
			JOIN bb_allocation_resource ar ON a.id = ar.allocation_id
			LEFT JOIN bb_organization o ON a.organization_id = o.id
			WHERE ar.resource_id IN ({$rids}) AND a.active = 1
			  AND a.from_ < :to1 AND a.to_ > :from1
			UNION ALL
			SELECT e.id, 'event' AS type,
			       COALESCE(e.name, '') AS name, e.from_, e.to_, e.application_id
			FROM bb_event e
			JOIN bb_event_resource er ON e.id = er.event_id
			WHERE er.resource_id IN ({$rids}) AND e.active = 1
			  AND e.from_ < :to2 AND e.to_ > :from2
			UNION ALL
			SELECT b.id, 'booking' AS type,
			       COALESCE(g.name, '') AS name, b.from_, b.to_, b.application_id
			FROM bb_booking b
			JOIN bb_booking_resource br ON b.id = br.booking_id
			LEFT JOIN bb_group g ON b.group_id = g.id
			WHERE br.resource_id IN ({$rids}) AND b.active = 1
			  AND b.from_ < :to3 AND b.to_ > :from3
		";

		$stmt = $this->db->prepare($sql);
		$stmt->execute([
			':from1' => $from, ':to1' => $to,
			':from2' => $from, ':to2' => $to,
			':from3' => $from, ':to3' => $to,
		]);
		return $stmt->fetchAll(PDO::FETCH_ASSOC);
	}

	// ── Applications holding a time ─────────────────────────────────────

	/**
	 * Every application holding a time on the resources (ApplicationHold::PREDICATE_SQL, the rule the citizen's
	 * timeslot submit refuses on), one row per resource and date, the applicant's names decoded.
	 *
	 * @return array<array{id:int, status:string, session_id:?string, customer_ssn:?string, contact_name:string,
	 *     customer_organization_name:string, customer_identifier_type:?string, from_:string, to_:string, resource_id:int}>
	 */
	public function fetchApplicationHolds(array $resourceIds, string $from, string $to): array
	{
		$rows = ApplicationHold::fetch($this->db, $resourceIds, $from, $to);
		foreach ($rows as &$row) {
			$row['contact_name'] = $this->decodeEntities($row['contact_name']);
			$row['customer_organization_name'] = $this->decodeEntities($row['customer_organization_name']);
		}
		unset($row);
		return $rows;
	}

	// ── Recurrence groups of an application's allocations ──────────────

	/**
	 * The recurrence group of each of the application's allocations, active or
	 * not, keyed by allocation id; null for an allocation in no group.
	 *
	 * @return array<int, ?int>
	 */
	public function fetchAllocationGroupMap(int $applicationId): array
	{
		$stmt = $this->db->prepare(
			"SELECT id, allocation_group_id FROM bb_allocation WHERE application_id = :id"
		);
		$stmt->execute([':id' => $applicationId]);

		$map = [];
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$map[(int) $row['id']] = $row['allocation_group_id'] !== null ? (int) $row['allocation_group_id'] : null;
		}
		return $map;
	}

	// ── Building name lookup ───────────────────────────────────────────

	public function fetchBuildingName(int $buildingId): string
	{
		$stmt = $this->db->prepare("SELECT name FROM bb_building WHERE id = :id");
		$stmt->execute([':id' => $buildingId]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		return $row ? $this->decodeEntities($row['name']) : '';
	}

	// ── Organization ────────────────────────────────────────────────────

	public function fetchOrganizationByNumber(string $orgNumber): ?array
	{
		try {
			$stmt = $this->db->prepare(
				"SELECT id, name, organization_number, homepage, email, phone,
				        street, zip_code, city, active, show_in_portal, in_tax_register
				 FROM bb_organization
				 WHERE organization_number = :num
				 LIMIT 1"
			);
			$stmt->execute([':num' => $orgNumber]);
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			if ($row) {
				$row['name'] = $this->decodeEntities($row['name']);
			}
			return $row ?: null;
		} catch (\Throwable $e) {
			return null;
		}
	}

	/**
	 * Active organizations whose name or organization number contains $query,
	 * for the create modal's organization search. Returns only the columns the
	 * picker shows: the legacy search (uiorganization.index) also sends contacts
	 * and customer_ssn per row.
	 *
	 * @return array{total: int, results: array<int, array{id: int, name: string, organization_number: string}>}
	 */
	public function searchOrganizations(string $query, int $limit): array
	{
		$pattern = '%' . addcslashes($query, '\\%_') . '%';
		$where = "WHERE active = 1 AND (name ILIKE :name OR organization_number ILIKE :number)";
		$params = [':name' => $pattern, ':number' => $pattern];

		$count = $this->db->prepare("SELECT count(*) FROM bb_organization {$where}");
		$count->execute($params);
		$total = (int) $count->fetchColumn();

		$stmt = $this->db->prepare(
			"SELECT id, name, organization_number
			 FROM bb_organization
			 {$where}
			 ORDER BY name ASC, id ASC
			 LIMIT " . max(1, $limit)
		);
		$stmt->execute($params);

		$results = array_map(function (array $row): array {
			return [
				'id' => (int) $row['id'],
				'name' => $this->decodeEntities($row['name']),
				'organization_number' => (string) ($row['organization_number'] ?? ''),
			];
		}, $stmt->fetchAll(PDO::FETCH_ASSOC));

		return ['total' => $total, 'results' => $results];
	}

	/**
	 * IDs of the organization's active groups (the groups a booking can be made for).
	 *
	 * @return int[]
	 */
	public function fetchActiveGroupIds(int $organizationId): array
	{
		$stmt = $this->db->prepare(
			"SELECT id FROM bb_group WHERE organization_id = :org_id AND active = 1 ORDER BY id"
		);
		$stmt->execute([':org_id' => $organizationId]);
		return array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'id'));
	}

	// ── Activity ────────────────────────────────────────────────────────

	public function fetchActivityName(int $activityId): ?string
	{
		$stmt = $this->db->prepare("SELECT name FROM bb_activity WHERE id = :id");
		$stmt->execute([':id' => $activityId]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		return $row ? $this->decodeEntities($row['name']) : null;
	}

	// ── Case officer ────────────────────────────────────────────────────

	public function fetchAccountName(int $accountId): ?string
	{
		$stmt = $this->db->prepare(
			"SELECT account_lastname || ', ' || account_firstname AS fullname
			 FROM phpgw_accounts WHERE account_id = :id"
		);
		$stmt->execute([':id' => $accountId]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		return $row ? $row['fullname'] : null;
	}

	public function fetchBulkAssignmentTargets(): array
	{
		$stmt = $this->db->prepare(
			"SELECT DISTINCT a.account_id AS id, a.account_lastname || ', ' || a.account_firstname AS name
			 FROM phpgw_accounts a
			 JOIN bb_permission p ON p.subject_id = a.account_id
			 WHERE p.object_type = 'building' AND a.account_status = 'A' AND a.account_type = 'u'
			 ORDER BY name"
		);
		$stmt->execute();
		return $stmt->fetchAll(PDO::FETCH_ASSOC);
	}

	public function fetchApplicationsForCaseOfficer(int $accountId): array
	{
		$stmt = $this->db->prepare(
			"SELECT id, name, building_name, status, parent_id FROM bb_application
			 WHERE case_officer_id = :id ORDER BY id DESC"
		);
		$stmt->execute([':id' => $accountId]);
		return $stmt->fetchAll(PDO::FETCH_ASSOC);
	}

	public function bulkReassignCaseOfficer(array $ids, int $from, int $to, string $author, string $comment): void
	{
		$this->db->transaction_begin();
		try
		{
			$stmt = $this->db->prepare(
				"UPDATE bb_application SET case_officer_id = :to WHERE id = :id AND case_officer_id = :from"
			);
			foreach ($ids as $id)
			{
				$stmt->execute([':to' => $to, ':id' => $id, ':from' => $from]);
				if ($stmt->rowCount() !== 1)
				{
					throw new \RuntimeException('Application assignment changed');
				}
				$this->addComment($id, $author, $comment, 'ownership');
			}
			if (!$this->db->transaction_commit())
			{
				throw new \RuntimeException('Could not commit application assignments');
			}
		}
		catch (\Throwable $e)
		{
			$this->db->transaction_abort();
			throw $e;
		}
	}

	// ── User list (for case officer assignment dropdown) ─────────────────

	public function fetchUserList(): array
	{
		try {
			// Get users who have ACL access to the booking module.
			// phpgw_acl uses location_id (FK to phpgw_locations), not direct app/location strings.
			$stmt = $this->db->prepare(
				"SELECT DISTINCT a.account_id AS id,
				        a.account_lastname || ', ' || a.account_firstname AS name
				 FROM phpgw_accounts a
				 JOIN phpgw_acl acl ON a.account_id = acl.acl_account
				 JOIN phpgw_locations loc ON acl.location_id = loc.location_id
				 WHERE loc.app_id = (SELECT app_id FROM phpgw_applications WHERE app_name = 'booking')
				   AND loc.name = 'run'
				   AND a.account_status = 'A'
				 ORDER BY name"
			);
			$stmt->execute();
			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (\Throwable $e) {
			return [];
		}
	}

	// ── Documents ───────────────────────────────────────────────────────

	public function fetchDocuments(int $applicationId): array
	{
		$stmt = $this->db->prepare(
			"SELECT id, name, owner_id, category
			 FROM bb_document_application
			 WHERE owner_id = :id"
		);
		$stmt->execute([':id' => $applicationId]);
		return $stmt->fetchAll(PDO::FETCH_ASSOC);
	}

	// ── Orders / purchase orders ────────────────────────────────────────

	public function fetchOrders(int $applicationId): array
	{
		$stmt = $this->db->prepare(
			"SELECT po.id AS order_id, pol.id AS line_id,
			        pol.article_mapping_id, pol.quantity, pol.amount, pol.tax,
			        pol.article_price_id, pol.price_label,
			        am.unit,
			        CASE WHEN r.name IS NULL THEN s.name ELSE r.name END AS article_name
			 FROM bb_purchase_order po
			 JOIN bb_purchase_order_line pol ON po.id = pol.order_id
			 JOIN bb_article_mapping am ON pol.article_mapping_id = am.id
			 LEFT JOIN bb_service s ON (am.article_id = s.id AND am.article_cat_id = 2)
			 LEFT JOIN bb_resource r ON (am.article_id = r.id AND am.article_cat_id = 1)
			 WHERE po.cancelled IS NULL AND po.application_id = :id
			 ORDER BY pol.id"
		);
		$stmt->execute([':id' => $applicationId]);
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

		// Group into orders with line items
		$orders = [];
		foreach ($rows as $row) {
			$oid = (int) $row['order_id'];
			if (!isset($orders[$oid])) {
				$orders[$oid] = ['order_id' => $oid, 'sum' => 0, 'lines' => []];
			}
			$amount = (float) ($row['amount'] ?? 0);
			$tax = (float) ($row['tax'] ?? 0);
			$orders[$oid]['lines'][] = [
				'line_id'            => (int) $row['line_id'],
				'article_mapping_id' => (int) $row['article_mapping_id'],
				'name'               => $this->decodeEntities($row['article_name']),
				'unit'               => $row['unit'],
				'quantity'           => (int) ($row['quantity'] ?? 0),
				'amount'             => $amount,
				'tax'                => $tax,
				// The citizen's price choice, when they had one
				'article_price_id'   => $row['article_price_id'] !== null ? (int) $row['article_price_id'] : null,
				'price_label'        => $row['price_label'] !== null ? $this->decodeEntities($row['price_label']) : null,
			];
			$orders[$oid]['sum'] += $amount + $tax;
		}
		return array_values($orders);
	}

	/**
	 * The purchase order already placed on an allocation, if there is one.
	 *
	 * Both columns are part of the predicate on purpose. `reservation_id` is
	 * namespaced by type, so matching it alone would also hit EVENT orders that
	 * happen to share the number. And `application_id` is the wrong column
	 * entirely: placing an order does not clear it (sopurchase_order::
	 * identify_purchase_order only sets reservation_type/reservation_id), so an
	 * application-keyed lookup still returns the order after it has been moved
	 * onto some other allocation.
	 */
	public function findPurchaseOrderIdForAllocation(int $allocationId): ?int
	{
		$stmt = $this->db->prepare(
			"SELECT id FROM bb_purchase_order
			 WHERE reservation_type = 'allocation' AND reservation_id = :id
			 ORDER BY id LIMIT 1"
		);
		$stmt->execute([':id' => $allocationId]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		return $row ? (int) $row['id'] : null;
	}

	// ── Season ─────────────────────────────────────────────────────────

	public function fetchSeasonInfo(int $buildingId, string $dateInRange): ?array
	{
		$appDate = date('Y-m-d', strtotime($dateInRange));
		$stmt = $this->db->prepare(
			"SELECT id, name, from_, to_
			 FROM bb_season
			 WHERE active = 1
			   AND building_id = :building_id
			   AND from_ <= :d
			   AND to_ >= :d
			 LIMIT 1"
		);
		$stmt->execute([':building_id' => $buildingId, ':d' => $appDate]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		return $row ?: null;
	}

	/**
	 * Every season of the building that covers $date (Y-m-d), for the create
	 * modal's season select. Unlike fetchSeasonInfo() this does not pick one: a
	 * building with overlapping seasons lists them all and the officer chooses.
	 * Same filters as the legacy season list (active, not archived).
	 */
	public function fetchSeasonsCovering(int $buildingId, string $date): array
	{
		$stmt = $this->db->prepare(
			"SELECT id, name, from_, to_
			 FROM bb_season
			 WHERE active = 1
			   AND status <> 'ARCHIVED'
			   AND building_id = :building_id
			   AND from_ <= :from_date
			   AND to_ >= :to_date
			 ORDER BY from_ DESC, id ASC"
		);
		$stmt->execute([':building_id' => $buildingId, ':from_date' => $date, ':to_date' => $date]);

		return array_map(function (array $row): array {
			return [
				'id' => (int) $row['id'],
				'name' => $this->decodeEntities($row['name']),
				'from_' => $row['from_'],
				'to_' => $row['to_'],
			];
		}, $stmt->fetchAll(PDO::FETCH_ASSOC));
	}

	// ── Assign / Unassign ──────────────────────────────────────────────

	public function assignCaseOfficer(int $applicationId, int $accountId): void
	{
		$stmt = $this->db->prepare(
			"UPDATE bb_application SET case_officer_id = :uid WHERE id = :id"
		);
		$stmt->execute([':uid' => $accountId, ':id' => $applicationId]);
	}

	public function unassignCaseOfficer(int $applicationId): void
	{
		$stmt = $this->db->prepare(
			"UPDATE bb_application SET case_officer_id = NULL WHERE id = :id"
		);
		$stmt->execute([':id' => $applicationId]);
	}

	public function updateStatus(int $applicationId, string $status): void
	{
		$stmt = $this->db->prepare(
			"UPDATE bb_application SET status = :status WHERE id = :id"
		);
		$stmt->execute([':status' => $status, ':id' => $applicationId]);
	}

	/**
	 * $elementType/$elementId name the element the comment is about (both or neither, the
	 * table's CHECK); the caller checks it belongs to the application.
	 */
	public function addComment(int $applicationId, string $author, string $comment, string $type = 'comment', ?string $elementType = null, ?int $elementId = null): int
	{
		$stmt = $this->db->prepare(
			"INSERT INTO bb_application_comment (application_id, time, author, comment, type, element_type, element_id)
			 VALUES (:id, :time, :author, :comment, :type, :element_type, :element_id)"
		);
		$stmt->execute([
			':id'           => $applicationId,
			':time'         => gmdate('Y-m-d H:i:s'),
			':author'       => $author,
			':comment'      => $comment,
			':type'         => $type,
			':element_type' => $elementType,
			':element_id'   => $elementId,
		]);

		return (int) $this->db->lastInsertId();
	}

	// ── Internal notes (write) ──────────────────────────────────────────

	public function addInternalNote(int $applicationId, int $authorId, string $content): void
	{
		// $authorId is unused: historylog->add() attributes history_owner to
		// the current session account (Settings 'user'.account_id) — the same
		// source ApplicationController::$currentAccountId reads from, so this
		// always matches in practice. Same call shape as the legacy write
		// (class.uiapplication.inc.php:5448-5451).
		\CreateObject('phpgwapi.historylog', 'booking', '.application')->add('C', $applicationId, $content);
	}

	// ── Associations (write) ────────────────────────────────────────────

	public function activateAssociations(int $applicationId): void
	{
		// bb_application_association is a UNION view — update underlying tables directly
		$tables = ['bb_allocation', 'bb_booking', 'bb_event'];
		foreach ($tables as $table) {
			$stmt = $this->db->prepare(
				"UPDATE {$table} SET active = 1 WHERE application_id = :id"
			);
			$stmt->execute([':id' => $applicationId]);
		}
	}

	/**
	 * Deactivate a single association (allocation/booking/event) by type and ID,
	 * provided it belongs to one of $applicationIds.
	 *
	 * @param int[] $applicationIds
	 */
	public function deactivateAssociation(string $type, int $associationId, array $applicationIds): bool
	{
		return $this->setAssociationActive($type, $associationId, $applicationIds, 0);
	}

	/**
	 * Reactivate a single association (allocation/booking/event) by type and ID,
	 * provided it belongs to one of $applicationIds.
	 *
	 * @param int[] $applicationIds
	 */
	public function reactivateAssociation(string $type, int $associationId, array $applicationIds): bool
	{
		return $this->setAssociationActive($type, $associationId, $applicationIds, 1);
	}

	/**
	 * Set the active flag on a single association. Returns false for an unknown
	 * type, or when no row with that ID belongs to one of $applicationIds.
	 *
	 * @param int[] $applicationIds
	 */
	private function setAssociationActive(string $type, int $associationId, array $applicationIds, int $active): bool
	{
		$tableMap = [
			'allocation' => 'bb_allocation',
			'booking'    => 'bb_booking',
			'event'      => 'bb_event',
		];
		$table = $tableMap[$type] ?? null;
		if (!$table || !$applicationIds) {
			return false;
		}
		$appIds = implode(',', array_map('intval', $applicationIds));
		$stmt = $this->db->prepare(
			"UPDATE {$table} SET active = :active WHERE id = :id AND application_id IN ({$appIds})"
		);
		$stmt->execute([':active' => $active, ':id' => $associationId]);
		return $stmt->rowCount() > 0;
	}

	public function deactivateAssociations(int $applicationId): void
	{
		$tables = ['bb_allocation', 'bb_booking', 'bb_event'];
		foreach ($tables as $table) {
			$stmt = $this->db->prepare(
				"UPDATE {$table} SET active = 0 WHERE application_id = :id"
			);
			$stmt->execute([':id' => $applicationId]);
		}
	}

	// ── Dashboard ───────────────────────────────────────────────────────

	public function updateDisplayInDashboard(int $applicationId, int $value): void
	{
		$stmt = $this->db->prepare(
			"UPDATE bb_application SET display_in_dashboard = :val WHERE id = :id"
		);
		$stmt->execute([':val' => $value, ':id' => $applicationId]);
	}

	// ── Config ──────────────────────────────────────────────────────────

	public function fetchBookingConfig(): array
	{
		$stmt = $this->db->prepare(
			"SELECT config_name, config_value
			 FROM phpgw_config
			 WHERE config_app = 'booking'"
		);
		$stmt->execute();
		$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
		$config = [];
		foreach ($rows as $r) {
			$config[$r['config_name']] = $r['config_value'];
		}
		return $config;
	}

	/**
	 * Check if external archive is configured for booking.
	 * Mirrors legacy: soconfig with common_archive method check.
	 */
	public function fetchExternalArchiveMethod(): string
	{
		try {
			$stmt = $this->db->prepare(
				"SELECT v.value
				 FROM phpgw_config2_value v
				 JOIN phpgw_config2_attrib a ON v.attrib_id = a.id AND v.section_id = a.section_id
				 JOIN phpgw_config2_section s ON v.section_id = s.id
				 WHERE s.location_id = (
				     SELECT location_id FROM phpgw_locations
				     WHERE app_id = (SELECT app_id FROM phpgw_applications WHERE app_name = 'booking')
				     AND name = 'run'
				 )
				 AND s.name = 'common_archive'
				 AND a.name = 'method'
				 LIMIT 1"
			);
			$stmt->execute();
			$row = $stmt->fetch(PDO::FETCH_ASSOC);
			return $row ? (string) $row['value'] : '';
		} catch (\Throwable $e) {
			return '';
		}
	}

	/**
	 * Fetch regulation/HMS/price list documents for a building (and optionally resources).
	 * Matches legacy: booking.uidocument_view.regulations
	 */
	public function fetchRegulationDocuments(int $buildingId, array $resourceIds = []): array
	{
		try {
			$ownerConditions = ["(type = 'building' AND owner_id = :building_id)"];
			$params = [':building_id' => $buildingId];

			foreach ($resourceIds as $i => $rid) {
				$key = ':res_' . $i;
				$ownerConditions[] = "(type = 'resource' AND owner_id = $key)";
				$params[$key] = (int) $rid;
			}

			$ownerWhere = implode(' OR ', $ownerConditions);

			$stmt = $this->db->prepare(
				"SELECT id, name, description, category, type, owner_id
				 FROM bb_document_view
				 WHERE category IN ('regulation', 'HMS_document', 'price_list')
				   AND ($ownerWhere)
				 ORDER BY name"
			);
			$stmt->execute($params);
			$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

			foreach ($rows as &$row) {
				// Use description as display name if available (matches legacy)
				$row['display_name'] = (!empty($row['description']) && trim($row['description']) !== '')
					? $row['description']
					: $row['name'];
				$row['download_url'] = '/?menuaction=booking.uidocument_view.download&id='
					. urlencode($row['type'] . '::' . $row['id']);
			}

			return $rows;
		} catch (\Throwable $e) {
			return [];
		}
	}
}
