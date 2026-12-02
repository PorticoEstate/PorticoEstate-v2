/**
 * The layout rules (LAYOUT_RULES in utils.ts) name the slots a tile shows at each height, and they are the same for
 * every event type. An event type that has its own data for a slot fills that slot with its own component, so it
 * appears from the same height on, in the same place, and is truncated the same way as the component it replaces.
 *
 * A Banedagboka match (part of GH issue 1583) has no organizer: its source label («Kamp (Banedagboka)») takes the
 * organizer's line.
 *
 * Kept free of imports so the unit tests can load it directly.
 */
const SLOT_COMPONENTS_BY_EVENT_TYPE: ReadonlyMap<string, ReadonlyMap<string, string>> = new Map([
	['external_match', new Map([['organizer', 'matchLabel']])],
]);

export interface LayoutSlot {
	/** The name the layout rule uses; its componentProps are keyed by it. */
	slot: string;
	/** The registered component that renders the slot for this event type. */
	component: string;
}

/** The layout rule's components, in order, each with the component that renders it for the given event type. */
export function layoutSlotsForEvent(components: readonly string[], eventType: string | undefined): LayoutSlot[] {
	const substitutes = eventType === undefined ? undefined : SLOT_COMPONENTS_BY_EVENT_TYPE.get(eventType);
	return components.map(slot => ({slot, component: substitutes?.get(slot) ?? slot}));
}
