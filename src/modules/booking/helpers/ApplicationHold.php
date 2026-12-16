<?php

namespace App\modules\booking\helpers;

/**
 * What a submitted application holds, and why: the one PHP definition.
 *
 * The citizen's timeslot submit (Node, src/WebSocket/node/src/modules/booking/booking.service.ts, processBooking)
 * refuses a slot when an application on the resource overlaps it, is active and is neither REJECTED nor CANCELLED.
 * That includes NEW, PENDING and ACCEPTED applications and every session's cart line (NEWPARTIAL1), and it is the
 * refusal the citizen reads as «allerede reservert». This class does not change that rule: it describes it, so the
 * citizen calendar (bookingfrontend FreeTimeService, legacy booking_bobooking) and the case officer's application
 * page (booking ApplicationService) show the same holds the submit enforces.
 *
 * Node has its own copy of the predicate (src/WebSocket/node/src/modules/booking/application-hold.ts).
 * tests/application-hold/run.mts holds both copies and the submit query to the same rows on one fixture set.
 */
final class ApplicationHold
{
	/**
	 * The predicate, over bb_application a JOIN bb_application_date ad, for the window [:hold_from, :hold_to).
	 * Bound at both ends: bb_application_date holds corrupt far-future rows, and a one-sided bound admits them.
	 * Touching edges do not overlap, as at submit.
	 */
	public const PREDICATE_SQL = "a.active = 1 AND a.status NOT IN ('REJECTED', 'CANCELLED') AND ad.from_ < :hold_to AND ad.to_ > :hold_from";

	/** A cart line: the slot is picked in a session's cart and not submitted yet. */
	public const STATUS_CART = 'NEWPARTIAL1';

	/** The statuses that release a slot; PREDICATE_SQL names the same two. */
	public const RELEASED_STATUSES = ['REJECTED', 'CANCELLED'];

	/**
	 * Why a slot is not free, as the citizen sees it. None of them names a person, an organisation or an application.
	 */
	public const HOLD_BOOKED = 'booked';                    // an event, allocation or booking
	public const HOLD_ACCEPTED = 'accepted';                // another's application that is accepted
	public const HOLD_APPLIED = 'applied';                  // another's application waiting to be processed
	public const HOLD_IN_PROGRESS = 'in_progress';          // another session's cart line or block
	public const HOLD_OWN_APPLICATION = 'own_application';  // the citizen's own submitted application
	public const HOLD_OWN_CART = 'own_cart';                // the citizen's own cart line

	/** Statuses still waiting for a case officer. */
	private const WAITING_STATUSES = ['NEW', 'PENDING'];

	/**
	 * Every application holding a slot on the resources within [$from, $to), one row per resource and date.
	 *
	 * @param object $db a PDO, or the Db wrapper around one
	 * @param int[] $resourceIds
	 * @param string $from 'Y-m-d H:i[:s]'
	 * @param string $to 'Y-m-d H:i[:s]'
	 * @return array<array{id:int, status:string, session_id:?string, customer_ssn:?string, contact_name:?string,
	 *     customer_organization_name:?string, customer_identifier_type:?string, from_:string, to_:string, resource_id:int}>
	 */
	public static function fetch($db, array $resourceIds, string $from, string $to): array
	{
		$resourceIds = array_values(array_unique(array_map('intval', $resourceIds)));
		if (!$resourceIds)
		{
			return [];
		}

		$params = [':hold_from' => $from, ':hold_to' => $to];
		$placeholders = [];
		foreach ($resourceIds as $i => $resourceId)
		{
			$placeholders[] = ':hold_r' . $i;
			$params[':hold_r' . $i] = $resourceId;
		}

		$sql = "SELECT a.id, a.status, a.session_id, a.customer_ssn, a.contact_name,
				a.customer_organization_name, a.customer_identifier_type,
				ad.from_, ad.to_, ar.resource_id
			FROM bb_application a
			JOIN bb_application_resource ar ON ar.application_id = a.id
			JOIN bb_application_date ad ON ad.application_id = a.id
			WHERE ar.resource_id IN (" . implode(',', $placeholders) . ")
			AND " . self::PREDICATE_SQL . "
			ORDER BY ad.from_, a.id, ar.resource_id";

		$stmt = $db->prepare($sql);
		$stmt->execute($params);
		$rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
		foreach ($rows as &$row)
		{
			$row['id'] = (int)$row['id'];
			$row['resource_id'] = (int)$row['resource_id'];
		}
		unset($row);
		return $rows;
	}

	/**
	 * The end of the window a free-time lane reads holds for: the latest a timeslot it offers can reach. Timeslots
	 * start up to the requested end (stop on end date) or else up to each resource's own end, and one runs up to
	 * booking_day_default_lenght days past its start, so a hold starting after the requested end can still meet the
	 * last timeslot.
	 *
	 * @param array $resources the lane's resources, each with its end ('to', a DateTime) and booking_day_default_lenght
	 */
	public static function windowEnd(\DateTime $to, array $resources, bool $stopOnEndDate): \DateTime
	{
		$end = clone $to;
		$days = 0;
		foreach ($resources as $resource)
		{
			if (!$stopOnEndDate && ($resource['to'] ?? null) instanceof \DateTimeInterface && $resource['to'] > $end)
			{
				$end = \DateTime::createFromInterface($resource['to']);
			}
			$days = max($days, (int)($resource['booking_day_default_lenght'] ?? 0));
		}
		return $end->modify('+' . ($days + 1) . ' days');
	}

	/** Whether an application in this state holds its times: PREDICATE_SQL without the time window. */
	public static function isHolding(string $status, $active): bool
	{
		return (int)$active === 1 && !in_array($status, self::RELEASED_STATUSES, true);
	}

	/**
	 * The hold class of one application row for the citizen asking.
	 *
	 * The citizen's own cart line in this session is HOLD_OWN_CART: the calendar already shows it as theirs, with its
	 * delete button, from its own query. Any other cart line is someone else's order in progress, also one the same
	 * person left in another browser. A submitted application is the citizen's own when it carries their national id
	 * number or this session.
	 */
	public static function classify(array $row, ?string $sessionId, ?string $ssn): string
	{
		$status = (string)$row['status'];
		$sameSession = $sessionId !== null && $sessionId !== '' && ($row['session_id'] ?? null) === $sessionId;

		if ($status === self::STATUS_CART)
		{
			return $sameSession ? self::HOLD_OWN_CART : self::HOLD_IN_PROGRESS;
		}
		if ($sameSession || ($ssn !== null && $ssn !== '' && ($row['customer_ssn'] ?? null) === $ssn))
		{
			return self::HOLD_OWN_APPLICATION;
		}
		return in_array($status, self::WAITING_STATUSES, true) ? self::HOLD_APPLIED : self::HOLD_ACCEPTED;
	}

	/**
	 * The calendar lanes' overlap status for a hold class: 1 is taken, 2 is held but not final.
	 * Kept to the values the lanes already use (an event 1, a block or a cart line 2).
	 */
	public static function overlapStatus(string $hold): int
	{
		return in_array($hold, [self::HOLD_BOOKED, self::HOLD_ACCEPTED], true) ? 1 : 2;
	}

	/**
	 * Why a free-time lane's calendar entry holds its time. Application holds (calendarEntries) carry it; the rest are
	 * derived as the lanes always have: a block or the citizen's own cart line is held (2), an event, allocation or
	 * booking is taken (1).
	 */
	public static function entryHold(array $event): string
	{
		if (!empty($event['hold']))
		{
			return $event['hold'];
		}
		if (($event['type'] ?? null) === 'block')
		{
			return self::HOLD_IN_PROGRESS;
		}
		if (($event['status'] ?? null) === self::STATUS_CART)
		{
			return self::HOLD_OWN_CART;
		}
		return self::HOLD_BOOKED;
	}

	/**
	 * Calendar entries for the free-time lanes: one per application and date, carrying no id, status or name.
	 * The citizen's own cart lines in this session are left out: the lanes add those from their own query.
	 *
	 * @return array<array{id:null, from_:string, to_:string, type:string, status:null, hold:string, resources:int[]}>
	 */
	public static function calendarEntries(array $rows, ?string $sessionId, ?string $ssn): array
	{
		$entries = [];
		foreach ($rows as $row)
		{
			$hold = self::classify($row, $sessionId, $ssn);
			if ($hold === self::HOLD_OWN_CART)
			{
				continue;
			}
			$key = $row['id'] . '|' . $row['from_'] . '|' . $row['to_'];
			if (!isset($entries[$key]))
			{
				$entries[$key] = [
					'id' => null,
					'from_' => $row['from_'],
					'to_' => $row['to_'],
					'type' => 'application',
					'status' => null,
					'hold' => $hold,
					'resources' => [],
				];
			}
			if (!in_array($row['resource_id'], $entries[$key]['resources'], true))
			{
				$entries[$key]['resources'][] = $row['resource_id'];
			}
		}
		return array_values($entries);
	}

	/**
	 * Whether a row needs to know who is asking: only a submitted application can be the citizen's own.
	 * Lets a lane skip resolving the logged-in user when no submitted application holds anything in its window.
	 */
	public static function needsIdentity(array $rows): bool
	{
		foreach ($rows as $row)
		{
			if ($row['status'] !== self::STATUS_CART)
			{
				return true;
			}
		}
		return false;
	}
}
