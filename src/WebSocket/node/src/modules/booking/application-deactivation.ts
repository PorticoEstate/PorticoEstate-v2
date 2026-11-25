/**
 * «Deaktiver søknad (frontend)» is stored twice: bb_building.deactivate_application and
 * bb_resource.deactivate_application. An application or a booking may be made for a resource only when it is set
 * neither on the resource nor on the building the booking is made under. This is the same rule the client draws in
 * deactivation-utils.ts (isApplicationDeactivated, with the building being viewed) and the PHP side applies in
 * ApplicationDeactivation.
 *
 * A resource may be held by several buildings (bb_building_resource), so the rule is about the building the booking
 * is made under, not about every building that holds the resource: a room listed under an open building and a
 * closed one is bookable under the open one. Three arms refuse, each alone:
 *   1. the resource's own flag is set;
 *   2. the building the booking is made under has the flag;
 *   3. that building does not hold the resource (a request that names an unrelated open building cannot get past
 *      arm 2 that way).
 *
 * Every entry of the booking queue carries a building id (the WebSocket create_simple_application, the Redis route
 * behind REST POST /applications/simple, and the deprecated createSimpleBooking), so there is no «no building»
 * form here, as there is in PHP.
 *
 * Use as a column in a SELECT that aliases bb_resource as `r`, with the building id as a bound parameter:
 *   SELECT r.*, ${applicationDeactivatedSql('$2')} AS application_deactivated FROM bb_resource r ... [resourceId, buildingId]
 */
export function applicationDeactivatedSql(buildingParam: string): string {
  return `(
  r.deactivate_application <> 0
  OR EXISTS (
    SELECT 1
    FROM bb_building named_b
    WHERE named_b.id = ${buildingParam} AND named_b.deactivate_application <> 0
  )
  OR NOT EXISTS (
    SELECT 1
    FROM bb_building_resource named_br
    WHERE named_br.building_id = ${buildingParam} AND named_br.resource_id = r.id
  )
)`;
}

/** The translation key (module bookingfrontend) of the refusal. */
export const APPLICATION_DEACTIVATED_KEY = 'application_deactivated';
