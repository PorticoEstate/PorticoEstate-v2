/**
 * «Deaktiver søknad (frontend)» is stored twice: bb_building.deactivate_application and
 * bb_resource.deactivate_application. An application or a booking may be made for a resource only when
 * BOTH are 0; either one set refuses it. This is the same rule the client draws in deactivation-utils.ts
 * (isApplicationDeactivated) and the PHP side applies in ApplicationDeactivation.
 *
 * The rule does not depend on anything the caller sends: a resource is refused when ANY building that
 * holds it has the flag, whichever building the caller names.
 *
 * Use as a column in a SELECT that aliases bb_resource as `r`:
 *   SELECT r.*, ${APPLICATION_DEACTIVATED_SQL} AS application_deactivated FROM bb_resource r ...
 */
export const APPLICATION_DEACTIVATED_SQL = `(
  r.deactivate_application <> 0
  OR EXISTS (
    SELECT 1
    FROM bb_building_resource deact_br
    JOIN bb_building deact_b ON deact_b.id = deact_br.building_id
    WHERE deact_br.resource_id = r.id AND deact_b.deactivate_application <> 0
  )
)`;

/** The translation key (module bookingfrontend) of the refusal. */
export const APPLICATION_DEACTIVATED_KEY = 'application_deactivated';
