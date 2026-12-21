import {BANEDAGBOKA_LANE_RESOURCE_ID} from "@/components/building-calendar/util/external-match-lane";

/**
 * The lane's colour: Digdir's --ds-color-neutral-border-strong, as the dashed edge of a match tile. Written out because
 * a canvas cannot read a CSS variable. It is not one of the palette's colours (Colours.ts), so no resource has it.
 */
export const LANE_COLOUR = '#5d5d5d';

/**
 * The colour of a resource's circle, in the DOM and on a canvas: its place in the palette by id. The only lookup in the
 * palette, so an id outside it, as the lane's, is decided here and nowhere else.
 */
export const resourceColour = (resourceId: number, colours: string[] | undefined): string => {
	if (resourceId === BANEDAGBOKA_LANE_RESOURCE_ID) {
		return LANE_COLOUR;
	}
	return colours ? colours[resourceId % colours.length] : 'gray';
};
