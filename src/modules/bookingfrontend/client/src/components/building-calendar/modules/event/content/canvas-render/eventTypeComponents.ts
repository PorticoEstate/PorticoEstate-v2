/**
 * The layout rules (LAYOUT_RULES in utils.ts) name the slots a tile shows at each height, and they are the same for
 * every event type. An event type can fill a slot with a component of its own, in every layout or in the named
 * layouts only; the component then takes the slot's place and gets the componentProps the layout gives the slot.
 *
 * A Banedagboka match (part of GH issue 1583):
 * - has no organizer, so its source label («Kamp (Banedagboka)») takes the organizer's line;
 * - shows who plays instead of the time on the shortest tiles, the `minimal` and `short` layouts (operator ruling,
 *   2026-12-02): the tile's place on the grid gives the time, and the tooltip names it.
 *
 * Kept free of imports so the unit tests can load it directly.
 */
export interface SlotRule {
	/** The slot, as the layout rule names it. */
	slot: string;
	/** The registered component that fills the slot instead. */
	component: string;
	/** The layouts (rule names) the substitute applies in; every layout when absent. */
	layouts?: readonly string[];
}

export const SLOT_RULES_BY_EVENT_TYPE: ReadonlyMap<string, readonly SlotRule[]> = new Map([
	['external_match', [
		{slot: 'organizer', component: 'matchLabel'},
		// In `minimal` the time's slot props cap it at 35px (maxWidth); the title has no maxWidth, so the teams take
		// the line and the resource circles follow only when they fit after them (horizontalTitle.ts).
		{slot: 'time', component: 'title', layouts: ['minimal', 'short']},
	]],
]);

export interface LayoutSlot {
	/** The name the layout rule uses; its componentProps are keyed by it. */
	slot: string;
	/** The registered component that renders the slot for this event type. */
	component: string;
}

/** The layout rule's components, in order, each with the component that renders it for the given event type. */
export function layoutSlotsForEvent(components: readonly string[], eventType: string | undefined, layoutName: string | undefined): LayoutSlot[] {
	const rules = eventType === undefined ? undefined : SLOT_RULES_BY_EVENT_TYPE.get(eventType);
	return components.map(slot => {
		const rule = rules?.find(candidate => candidate.slot === slot
			&& (candidate.layouts === undefined || (layoutName !== undefined && candidate.layouts.includes(layoutName))));
		return {slot, component: rule?.component ?? slot};
	});
}
