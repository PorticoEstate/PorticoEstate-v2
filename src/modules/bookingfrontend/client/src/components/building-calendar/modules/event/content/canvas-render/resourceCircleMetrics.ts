/**
 * The geometry of the resource circles (renderers/resourceCirclesRenderer.ts), shared with the components that lay
 * themselves out before the circles. Kept free of imports so the unit tests can load it directly.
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

/** A component before the circles in a horizontal layout leaves room for at most this many; more show «+N». */
export const MAX_RESERVED_CIRCLES = 3;

/**
 * The width a component placed before the resource circles in a horizontal layout leaves free, so the circles of
 * `count` resources (at most MAX_RESERVED_CIRCLES) fit without a counter: the narrow spacing applies, as the
 * reserved width stays under 100px.
 */
export function horizontalCirclesReserve(count: number): number {
	const circles = Math.min(Math.max(0, Math.floor(count)), MAX_RESERVED_CIRCLES);
	if (circles === 0) {
		return 0;
	}
	// The narrow spacing: 3 circles take 46px, well under the 100px where it would widen.
	const usable = circles * CIRCLE_RADIUS * 2 + (circles - 1) * circleSpacing(0);
	return usable + CIRCLES_RIGHT_MARGIN;
}
