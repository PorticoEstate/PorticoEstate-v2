/**
 * What a submitted application holds, and why: the Node copy of the one definition.
 *
 * processBooking (booking.service.ts) refuses a citizen's timeslot when an application on the resource overlaps it,
 * is active and is neither REJECTED nor CANCELLED: NEW, PENDING and ACCEPTED applications and every session's cart
 * line (NEWPARTIAL1). This module does not change that rule; it describes it, so the citizen calendar
 * (freetime.service.ts) shows the holds the submit enforces, and the submit's refusal can say what holds the slot.
 *
 * The PHP copy is App\modules\booking\helpers\ApplicationHold (src/modules/booking/helpers/ApplicationHold.php).
 * tests/application-hold/run.mts holds both copies and processBooking's own query to the same rows on one fixture
 * set, and the three calendar lanes to the same answer.
 */

/**
 * The predicate, over bb_application a JOIN bb_application_date ad, for the window [from, to).
 * Bound at both ends: bb_application_date holds corrupt far-future rows, and a one-sided bound admits them.
 * Touching edges do not overlap, as at submit.
 *
 *   SELECT ... FROM bb_application a JOIN bb_application_date ad ON ... WHERE ${applicationHoldSql('$2', '$3')}
 */
export function applicationHoldSql(fromParam: string, toParam: string): string {
  return `a.active = 1 AND a.status NOT IN ('REJECTED', 'CANCELLED') AND ad.from_ < ${toParam} AND ad.to_ > ${fromParam}`;
}

/** A cart line: the slot is picked in a session's cart and not submitted yet. */
export const STATUS_CART = 'NEWPARTIAL1';

/** Why a slot is not free, as the citizen sees it. None of them names a person, an organisation or an application. */
export type Hold =
  | 'booked' // an event, allocation or booking
  | 'accepted' // another's application that is accepted
  | 'applied' // another's application waiting to be processed
  | 'in_progress' // another session's cart line or block
  | 'own_application' // the citizen's own submitted application
  | 'own_cart'; // the citizen's own cart line

/** One application row holding a slot (holdingApplicationsSql). */
export interface HoldRow {
  id: number;
  status: string;
  session_id: string | null;
  customer_ssn: string | null;
  from_: string | Date;
  to_: string | Date;
  resource_id: number;
}

/** A calendar entry for a hold: no id, status or name reaches the citizen. */
export interface HoldEntry {
  id: null;
  from_: string | Date;
  to_: string | Date;
  type: 'application';
  status: null;
  hold: Hold;
  resources: number[];
}

const WAITING_STATUSES = ['NEW', 'PENDING'];

/**
 * Every application holding a slot on the resources within [from, to), one row per resource and date.
 * Parameters: [from, to, ...resourceIds].
 */
export function holdingApplicationsQuery(resourceIds: number[], from: string, to: string): { sql: string; params: any[] } {
  const placeholders = resourceIds.map((_, i) => `$${i + 3}`).join(',');
  return {
    sql: `SELECT a.id, a.status, a.session_id, a.customer_ssn, ad.from_, ad.to_, ar.resource_id
FROM bb_application a
JOIN bb_application_resource ar ON ar.application_id = a.id
JOIN bb_application_date ad ON ad.application_id = a.id
WHERE ar.resource_id IN (${placeholders})
AND ${applicationHoldSql('$1', '$2')}
ORDER BY ad.from_, a.id, ar.resource_id`,
    params: [from, to, ...resourceIds],
  };
}

/**
 * The end of the window the free-time lane reads holds for: the latest a timeslot it offers can reach. Timeslots
 * start up to the requested end (stop on end date) or else up to each resource's own end, and one runs up to
 * booking_day_default_lenght days past its start, so a hold starting after the requested end can still meet the
 * last timeslot. The PHP copy is ApplicationHold::windowEnd.
 */
export function holdWindowEnd(
  to: Date,
  resources: Array<{ to?: Date; booking_day_default_lenght?: number | string | null }>,
  stopOnEndDate: boolean,
): Date {
  let end = new Date(to);
  let days = 0;
  for (const resource of resources) {
    if (!stopOnEndDate && resource.to instanceof Date && resource.to > end) end = new Date(resource.to);
    days = Math.max(days, Number(resource.booking_day_default_lenght ?? 0) || 0);
  }
  end.setDate(end.getDate() + days + 1);
  return end;
}

/**
 * The hold class of one application row for the citizen asking.
 *
 * The citizen's own cart line in this session is 'own_cart': the calendar already shows it as theirs, with its
 * delete button, from its own query. Any other cart line is someone else's order in progress, also one the same
 * person left in another browser. A submitted application is the citizen's own when it carries their national id
 * number or this session.
 */
export function classifyHold(row: Pick<HoldRow, 'status' | 'session_id' | 'customer_ssn'>, sessionId: string | null, ssn: string | null): Hold {
  const sameSession = !!sessionId && row.session_id === sessionId;
  if (row.status === STATUS_CART) {
    return sameSession ? 'own_cart' : 'in_progress';
  }
  if (sameSession || (!!ssn && row.customer_ssn === ssn)) {
    return 'own_application';
  }
  return WAITING_STATUSES.includes(row.status) ? 'applied' : 'accepted';
}

/**
 * The calendar lanes' overlap status for a hold class: 1 is taken, 2 is held but not final.
 * Kept to the values the lanes already use (an event 1, a block or a cart line 2).
 */
export function holdOverlapStatus(hold: Hold): 1 | 2 {
  return hold === 'booked' || hold === 'accepted' ? 1 : 2;
}

/**
 * Calendar entries for the free-time lane: one per application and date.
 * The citizen's own cart lines in this session are left out: the lane adds those from its own query.
 */
export function holdCalendarEntries(rows: HoldRow[], sessionId: string | null, ssn: string | null): HoldEntry[] {
  const entries = new Map<string, HoldEntry>();
  for (const row of rows) {
    const hold = classifyHold(row, sessionId, ssn);
    if (hold === 'own_cart') continue;
    const key = `${row.id}|${String(row.from_)}|${String(row.to_)}`;
    let entry = entries.get(key);
    if (!entry) {
      entry = { id: null, from_: row.from_, to_: row.to_, type: 'application', status: null, hold, resources: [] };
      entries.set(key, entry);
    }
    const resourceId = Number(row.resource_id);
    if (!entry.resources.includes(resourceId)) entry.resources.push(resourceId);
  }
  return Array.from(entries.values());
}

/** The translation key (module bookingfrontend) of the submit refusal, by what holds the slot. */
export function alreadyBookedKey(hold: Hold): string {
  switch (hold) {
    case 'own_application':
    case 'own_cart':
      return 'resource_already_booked_own';
    case 'applied':
      return 'resource_already_booked_applied';
    case 'in_progress':
      return 'resource_already_booked_in_progress';
    default:
      return 'resource_already_booked_taken';
  }
}
