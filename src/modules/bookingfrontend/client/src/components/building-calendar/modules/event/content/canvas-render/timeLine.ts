/**
 * The time a calendar tile shows: the event's range («15:00 - 15:30»), or its start time («15:00») when the range
 * does not fit.
 *
 * The range gives way to the start time on a narrow tile, as it always has, and whenever the range, as measured, is
 * wider than the width the time may draw in. In the `minimal` layout the time shares its line with the resource
 * circles and may draw in 35px however wide the tile is, so a wide tile, as in the day view, shows «15:00» rather
 * than a cut-off «15:…». Only a start time that does not fit either is cut off (drawTruncatedText in utils.ts).
 * A range that fits is drawn as before.
 *
 * Kept free of imports so the unit tests can load it directly.
 */

/** Between the start and the end time in the time text (formatEventTime). */
export const TIME_RANGE_SEPARATOR = ' - ';

/** A tile narrower than this shows the start time. */
export const NARROW_TIME_LINE_WIDTH = 100;

/** On a horizontal line, which the time shares with the resource circles, a tile narrower than this shows the start time. */
export const NARROW_HORIZONTAL_TIME_LINE_WIDTH = 120;

/** The width the time may draw in on a horizontal line when its layout gives it no maxWidth. */
export const HORIZONTAL_TIME_MAX_WIDTH = 35;

export interface TimeLine {
	/** The text to draw: the range, or its start time. */
	text: string;
	/** The width the text may draw in; a text wider than this is cut off with an ellipsis. */
	maxWidth: number;
}

/**
 * The time line of a tile: what to draw and the width it may draw in.
 *
 * @param timeText the range, «HH:MM - HH:MM»
 * @param availableWidth the width left on the line
 * @param horizontal whether the layout draws its components on one line (horizontalRendering)
 * @param maxWidth the time slot's maxWidth from the layout, if any
 * @param measure the width a text takes when drawn (the canvas context's measureText)
 */
export function timeLine(
	timeText: string,
	availableWidth: number,
	horizontal: boolean,
	maxWidth: number | undefined,
	measure: (text: string) => number
): TimeLine {
	let lineWidth = availableWidth;
	if (maxWidth) {
		lineWidth = Math.min(lineWidth, maxWidth);
	} else if (horizontal) {
		lineWidth = Math.min(lineWidth, HORIZONTAL_TIME_MAX_WIDTH);
	}
	const narrow = availableWidth < NARROW_TIME_LINE_WIDTH || (horizontal && availableWidth < NARROW_HORIZONTAL_TIME_LINE_WIDTH);
	const text = narrow || measure(timeText) > lineWidth ? timeText.split(TIME_RANGE_SEPARATOR)[0] : timeText;
	return {text, maxWidth: lineWidth};
}
