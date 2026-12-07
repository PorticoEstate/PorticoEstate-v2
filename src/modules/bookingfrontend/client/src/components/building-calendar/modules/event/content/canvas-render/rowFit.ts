/**
 * The rows of a vertical layout fitted into the tile, so that none is drawn past the canvas bottom.
 *
 * Each text row (time, title, organizer, matchLabel) takes 24px when it has room, and only the last row, the
 * resources, is given less: the layout rules (LAYOUT_RULES in utils.ts) start a tier lower than its rows need.
 * `short` starts at 31px and needs 38, `medium` starts at 51 and needs 62, `standard` starts at 81 and needs 86 once
 * its organizer row is drawn, and `large` starts at 107 and needs 120 to list two resources or more under an
 * organizer row. Below that the resource circles, or the list's «+N» line, are drawn past the bottom edge and cut off.
 *
 * So when the rows do not fit, the text rows share the height the last row leaves, and every row is drawn whole and
 * in the same order. This holds for every event type. A row whose component has nothing to draw (the organizer of an
 * event without one) takes no height, and a tile whose rows fit is drawn exactly as before.
 *
 * Kept free of imports so the unit tests can load it directly.
 */

/** The height a text row takes when it has room: the text renderers' default height. */
export const TEXT_ROW_HEIGHT = 24;

/** The height of one line of the resource list (renderers/resourceListRenderer.ts). */
export const RESOURCE_LIST_ROW_HEIGHT = 24;

/** The components that draw an event's resources. Every layout has them in its last row. */
export const RESOURCE_COMPONENTS: readonly string[] = ['resourceCircles', 'resourceList'];

/**
 * The height the resources' row needs to be drawn whole: a circle's diameter, as the circles are centred in their
 * row; or two lines of the resource list, as with room for one line only the list still draws a «+N» line under the
 * first resource (a list line counts whole). A single resource needs one line. Without resources nothing is drawn,
 * so nothing is needed.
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
	/** The components the layout draws, one row each from the top: the text rows, then the resources. */
	components: readonly string[];
	/**
	 * Whether each component has anything to draw (its renderer's hasContent). One that has nothing, such as the
	 * organizer of an event without one, takes no row: its renderer then advances by nothing.
	 */
	drawn: readonly boolean[];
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
 * changed: for a horizontal layout, for a layout whose last row is not the resources, and whenever the rows already
 * fit.
 *
 * Otherwise every text row that is drawn gets the same share of what the resources' row leaves, and the resources'
 * row gets the rest, at least what it needs.
 */
export function fittedRowHeights(input: RowFitInput): (number | undefined)[] | undefined {
	const {components, drawn, horizontal, height, resourceCount, circleDiameter} = input;
	if (horizontal) {
		return undefined;
	}
	const last = components.length - 1;
	if (last < 1 || !RESOURCE_COMPONENTS.includes(components[last])
		|| components.slice(0, last).some(component => RESOURCE_COMPONENTS.includes(component))) {
		return undefined;
	}
	const isTextRow = (index: number) => index < last && drawn[index] !== false;
	const textRows = components.filter((_, index) => isTextRow(index)).length;
	const need = resourceRowNeed(components[last], resourceCount, circleDiameter);
	if (textRows === 0 || textRows * TEXT_ROW_HEIGHT + need <= height) {
		return undefined;
	}
	// At least 1px: a renderer treats a maxHeight of 0 as no cap at all.
	const rowHeight = Math.max(1, Math.floor((height - need) / textRows));
	return components.map((_, index) => isTextRow(index) ? rowHeight : undefined);
}
