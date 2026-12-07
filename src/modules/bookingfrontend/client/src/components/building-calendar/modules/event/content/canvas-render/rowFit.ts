/**
 * The rows of a vertical layout fitted into the tile, so that none is drawn past the canvas bottom (part of GH issue
 * 1583).
 *
 * Each text row (time, title, organizer, matchLabel) takes 24px when it has room, and only the last row, the
 * resources, is given less: the layout rules (LAYOUT_RULES in utils.ts) start a tier lower than its rows need.
 * `short` starts at 31px and needs 38, `medium` starts at 51 and needs 62, `standard` starts at 81 and needs 86 once
 * its organizer row is drawn, and `large` starts at 107 and needs 120 to list two resources or more. Below that the
 * resource circles, or the list's «+N» line, are drawn past the bottom edge and cut off.
 *
 * A Banedagboka match fits its rows instead: when they do not fit, the text rows share the height the last row
 * leaves, so every row is drawn whole and in the same order. A tile with room is drawn as before, and every other
 * event type keeps the layout's row heights.
 *
 * Kept free of imports so the unit tests can load it directly.
 */

/** The event types whose rows are fitted into the tile. */
export const ROW_FIT_EVENT_TYPES: ReadonlySet<string> = new Set(['external_match']);

/** The height a text row takes when it has room: the text renderers' default height. */
export const TEXT_ROW_HEIGHT = 24;

/** The height of one line of the resource list (renderers/resourceListRenderer.ts). */
export const RESOURCE_LIST_ROW_HEIGHT = 24;

/** The components that draw an event's resources. Every layout has them in its last row. */
export const RESOURCE_COMPONENTS: readonly string[] = ['resourceCircles', 'resourceList'];

/**
 * The height the resources' row needs to be drawn whole: a circle's diameter, as the circles are centred in their
 * row; or two lines of the resource list, as with room for one line only the list still draws a «+N» line under the
 * first resource. A single resource needs one line. Without resources nothing is drawn, so nothing is needed.
 */
export function resourceRowNeed(component: string, resourceCount: number, circleDiameter: number): number {
	if (resourceCount <= 0) {
		return 0;
	}
	if (component === 'resourceCircles') {
		return circleDiameter;
	}
	if (component === 'resourceList') {
		return Math.min(resourceCount, 2) * RESOURCE_LIST_ROW_HEIGHT;
	}
	return 0;
}

export interface RowFitInput {
	/** The event type; only ROW_FIT_EVENT_TYPES are fitted. */
	eventType: string | undefined;
	/** The components the layout draws, one row each from the top: the text rows, then the resources. */
	components: readonly string[];
	/** Whether the layout draws its components on one line (horizontalRendering); such a layout is not fitted. */
	horizontal: boolean;
	/** The canvas height. */
	height: number;
	/** How many resources the event has. */
	resourceCount: number;
	/** The resource circles' diameter (resourceCircleMetrics.ts). */
	circleDiameter: number;
}

/**
 * The height each row is capped at (its maxHeight), one entry per component, or undefined when the rows are not
 * changed: for every event type but those in ROW_FIT_EVENT_TYPES, for a horizontal layout, for a layout whose last
 * row is not the resources, and whenever the rows already fit.
 *
 * Otherwise every text row gets the same share of what the resources' row leaves, and the resources' row gets the
 * rest, at least what it needs.
 */
export function fittedRowHeights(input: RowFitInput): (number | undefined)[] | undefined {
	const {eventType, components, horizontal, height, resourceCount, circleDiameter} = input;
	if (eventType === undefined || !ROW_FIT_EVENT_TYPES.has(eventType) || horizontal) {
		return undefined;
	}
	const textRows = components.length - 1;
	const last = components[textRows];
	if (textRows < 1 || !RESOURCE_COMPONENTS.includes(last)
		|| components.slice(0, textRows).some(component => RESOURCE_COMPONENTS.includes(component))) {
		return undefined;
	}
	const need = resourceRowNeed(last, resourceCount, circleDiameter);
	if (textRows * TEXT_ROW_HEIGHT + need <= height) {
		return undefined;
	}
	// At least 1px: a renderer treats a maxHeight of 0 as no cap at all.
	const rowHeight = Math.max(1, Math.floor((height - need) / textRows));
	return components.map((_, index) => index < textRows ? rowHeight : undefined);
}
