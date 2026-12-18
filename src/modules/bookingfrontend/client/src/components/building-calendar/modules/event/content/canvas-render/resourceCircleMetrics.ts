/**
 * The geometry of the resource circles (renderers/resourceCirclesRenderer.ts), shared with the title when it sits
 * before them on one line. Kept free of imports so the unit tests can load it directly.
 */
export const CIRCLE_RADIUS = 7;

/** The space the circles leave free at their right. */
export const CIRCLES_RIGHT_MARGIN = 5;

/** Circles are 2px apart in less than 100px of usable width, 3px in less than 150px, and 4px otherwise. */
export function circleSpacing(usableWidth: number): number {
	if (usableWidth < 100) {
		return 2;
	}
	if (usableWidth < 150) {
		return 3;
	}
	return 4;
}

/**
 * The narrowest width in which the circles renderer draws the circles of `count` resources, every one of them and
 * without a «+N» counter: the circles, the spacing that width gives them, and the right margin. The renderer draws
 * nothing unless the usable width is MORE than one circle, so a single circle needs one pixel more than its diameter.
 */
export function resourceCirclesWidth(count: number): number {
	const circles = Math.max(0, Math.floor(count));
	if (circles === 0) {
		return 0;
	}
	const diameter = CIRCLE_RADIUS * 2;
	// The spacing depends on the usable width, which depends on the spacing: take the narrowest consistent one.
	for (const spacing of [2, 3, 4]) {
		const usable = circles * diameter + (circles - 1) * spacing;
		if (circleSpacing(usable) === spacing) {
			return Math.max(usable, diameter + 1) + CIRCLES_RIGHT_MARGIN;
		}
	}
	return circles * diameter + (circles - 1) * 4 + CIRCLES_RIGHT_MARGIN;
}
