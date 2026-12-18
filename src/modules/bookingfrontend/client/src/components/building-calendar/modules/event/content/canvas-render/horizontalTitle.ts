/**
 * The title on a horizontal line, followed by the resource circles. No booking layout does this; a Banedagboka
 * match's teams do on the shortest tiles (part of GH issue 1583, operator ruling 2026-12-02: teams first).
 *
 * The teams may use the whole line: they are never truncated to make room for the circles. The circles get the rest
 * of the line only when all of them fit there; otherwise the title takes the whole line and they are left out.
 *
 * Kept free of imports so the unit tests can load it directly.
 */

/** The gap after a text on a horizontal line, as the time component leaves. */
export const HORIZONTAL_TEXT_GAP = 5;

/** The width the title may draw in: the whole line it is given. */
export function horizontalTitleMaxWidth(availableWidth: number): number {
	return Math.max(0, availableWidth);
}

/**
 * How far the title advances after drawing `drawnWidth` of text: past the text and the gap when the circles
 * (`circlesWidth`, see resourceCirclesWidth) fit in what is left of the line, and to the end of the line otherwise.
 */
export function horizontalTitleAdvance(availableWidth: number, drawnWidth: number, circlesWidth: number): number {
	const line = horizontalTitleMaxWidth(availableWidth);
	const afterText = Math.min(line, drawnWidth + HORIZONTAL_TEXT_GAP);
	return line - afterText >= circlesWidth ? afterText : line;
}
