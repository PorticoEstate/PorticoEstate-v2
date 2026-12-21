/**
 * What a click in the calendar's resource filter does to the selection. The resources are a set of ids; the lane «Bane
 * (Banedagboka)» is a boolean beside it, and its toggle neither reads nor returns the set (part of GH issue 1583).
 */

/** One resource's checkbox, or its radio button for a resource with timeslots. */
export const toggleResource = (
	prevEnabled: Set<string>,
	resourceId: string,
	isSlotted: boolean,
	slottedResourceIds: string[]
): Set<string> => {
	if (isSlotted) {
		// If selecting a slotted resource, clear everything and only select this one
		return new Set([resourceId]);
	} else {
		// If selecting a normal resource:
		const newEnabled = new Set(prevEnabled);

		// First check if there's any slotted resource selected
		const hasSlottedResource = slottedResourceIds.some(id => prevEnabled.has(id));

		// If there was a slotted resource selected, clear everything first
		if (hasSlottedResource) {
			newEnabled.clear();
		}

		// Then toggle the normal resource
		if (newEnabled.has(resourceId)) {
			newEnabled.delete(resourceId);
		} else {
			newEnabled.add(resourceId);
		}

		return newEnabled;
	}
};

/** «Velg alle» over the resources without timeslots. */
export const toggleAllResources = (prevEnabled: Set<string>, resourceIds: string[]): Set<string> => {
	// Check if all normal resources are currently selected
	const allSelected = resourceIds.every(id => prevEnabled.has(id));

	if (allSelected) {
		// If all are selected, clear only the normal resources
		const newEnabled = new Set(prevEnabled);
		resourceIds.forEach(id => newEnabled.delete(id));
		return newEnabled;
	} else {
		// If not all selected, clear everything (including any slotted resource)
		// and select all normal resources
		return new Set(resourceIds);
	}
};

/** The lane's checkbox. */
export const toggleLane = (prevSelected: boolean): boolean => !prevSelected;
