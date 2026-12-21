import {createContext, FC, PropsWithChildren, useCallback, useContext, useMemo, useRef, useState} from 'react';
import {FCallTempEvent} from "@/components/building-calendar/building-calendar.types";
import {usePartialApplications} from "@/service/hooks/api-hooks";
import {applicationTimeToLux} from "@/components/layout/header/shopping-cart/shopping-cart-content";
import {useBuildingResources} from "@/service/api/building";
import {ResourceUsesTimeSlots} from "@/components/building-calendar/util/calender-helpers";
import { calculateRecurringInstances, RecurringInfoUtils } from "@/utils/recurring-utils";
import { Season } from "@/service/types/Building";


interface CalendarContextType {
	tempEvents: Record<string, FCallTempEvent>;
	setEnabledResources: (value: (((prevState: Set<string>) => Set<string>) | Set<string>)) => void
	enabledResources: Set<string>
	/** The checkbox of the lane «Bane (Banedagboka)». Never part of enabledResources (util/external-match-lane.ts). */
	laneSelected: boolean;
	setLaneSelected: (value: (((prevState: boolean) => boolean) | boolean)) => void;
	setResourcesHidden: (value: boolean) => void
	resourcesHidden: boolean
	resourceHighlight: boolean;
	triggerResourceHighlight: () => void;
	currentBuilding?: number | string;
	currentOrganization?: number | string;
	calendarViewMode: ICalendarViewMode;
}


export type ICalendarViewMode = 'calendar' | 'timeslots' | 'none';

const CalendarContext = createContext<CalendarContextType | undefined>(undefined);


export const useTempEvents = () => {
	const ctx = useCalendarContext();
	return {tempEvents: ctx.tempEvents};
}


export const useCalenderViewMode = () => {
	const ctx = useCalendarContext();
	return ctx.calendarViewMode;
}

export const useResourcesHidden = () => {
	const ctx = useCalendarContext();
	return {resourcesHidden: ctx.resourcesHidden, setResourcesHidden: ctx.setResourcesHidden};
}

export const useResourceHighlight = () => {
	const ctx = useCalendarContext();
	return {resourceHighlight: ctx.resourceHighlight, triggerResourceHighlight: ctx.triggerResourceHighlight};
}
export const useCurrentBuilding = () => {
	const ctx = useCalendarContext();
	return ctx.currentBuilding;
}

export const useCurrentOrganization = () => {
	const ctx = useCalendarContext();
	return ctx.currentOrganization;
}

export const useIsOrganization = () => {
	const ctx = useCalendarContext();
	return !!ctx.currentOrganization && !ctx.currentBuilding;
}


export const useEnabledResources = () => {
	const {setEnabledResources, enabledResources} = useCalendarContext();
	return {setEnabledResources, enabledResources};
}

/** Whether the lane «Bane (Banedagboka)» is ticked. It decides over the lane's match tiles, and nothing else. */
export const useExternalMatchLane = () => {
	const {laneSelected, setLaneSelected} = useCalendarContext();
	return {laneSelected, setLaneSelected};
}
export const useCalendarContext = () => {
	const context = useContext(CalendarContext);
	if (context === undefined) {
		throw new Error('useCalendarContext must be used within a CalendarProvider');
	}
	return context;
};

interface CalendarContextProps extends Omit<CalendarContextType, 'tempEvents' | 'calendarViewMode' | 'resourceHighlight' | 'triggerResourceHighlight'> {
	seasons?: Season[];
}

const CalendarProvider: FC<PropsWithChildren<CalendarContextProps>> = (props) => {
	const {data: cartItems} = usePartialApplications();
	const {data: resources} = useBuildingResources(props.currentBuilding);
	const [resourceHighlight, setResourceHighlight] = useState(false);
	const highlightTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);

	const triggerResourceHighlight = useCallback(() => {
		if (highlightTimerRef.current) {
			clearTimeout(highlightTimerRef.current);
		}
		setResourceHighlight(true);
		highlightTimerRef.current = setTimeout(() => {
			setResourceHighlight(false);
			highlightTimerRef.current = null;
		}, 2000);
	}, []);


	const viewMode: ICalendarViewMode = useMemo(() => {
		if(props.currentOrganization) {
			return 'calendar'
		}
		if (!resources || !props.enabledResources) {
			// Default to calendar view for organization mode when resources aren't loaded
			return 'calendar';
		}

		if(props.enabledResources.size === 0) {
			return 'calendar';

		}
		// If any slotted resource is selected, we're in slot view
		const enabledResources = [...(props.enabledResources.values() || [])]
		const hasSlottedResourceEnable = enabledResources.some(id => ResourceUsesTimeSlots(resources.find(res => +res.id === +id)!));

		if (hasSlottedResourceEnable) {
			return 'timeslots';
		}

		// If nothing is selected
		return 'calendar';
	}, [props.enabledResources, resources]);


	const tempEvents: Record<string, FCallTempEvent> = useMemo(() => {
		if(props.currentOrganization !== undefined || !props.currentBuilding) {
			return {}
		}
		return (cartItems?.list || []).reduce<Record<string, FCallTempEvent>>((all, curr) => {
			if (!curr.resources?.some(res => res.building_id != null && +res.building_id === +props.currentBuilding!)) {
				return all;
			}

			const temp = all;
			
			// Check if this is a recurring application
			if (RecurringInfoUtils.isRecurring(curr)) {
				// Generate recurring instances
				const recurringInstances = calculateRecurringInstances(curr, props.seasons);
				
				recurringInstances.forEach((instance, index) => {
					const eventId = index === 0 ? curr.id : parseInt(`${curr.id}${index.toString().padStart(3, '0')}`);
					
					temp[eventId] = {
						allDay: false,
						editable: true,
						start: instance.start.toJSDate(),
						end: instance.end.toJSDate(),
						extendedProps: {
							resources: curr.resources.map(a => a.id),
							type: "temporary",
							applicationId: curr.id,
							building_id: curr.building_id,
							isPartialApplication: true,
							isRecurringInstance: true,
							_weekOffset: instance.weekOffset,
							source: curr // Store the original application for manipulation logic
						},
						id: `${eventId}`,
						title: curr.name
					}
				});
			} else {
				// Handle non-recurring applications (original logic)
				const dates = curr.dates;
				dates.forEach(date => {
					temp[date.id] = {
						allDay: false,
						editable: true,
						start: applicationTimeToLux(date.from_).toJSDate(),
						end: applicationTimeToLux(date.to_).toJSDate(),
						extendedProps: {
							resources: curr.resources.map(a => a.id),
							type: "temporary",
							applicationId: curr.id,
							building_id: curr.building_id,
							isPartialApplication: true,
							isRecurringInstance: false
						},
						id: `${date.id}`,
						title: curr.name
					}
				});
			}

			return temp;

		}, {})

	}, [cartItems?.list, props.currentBuilding, props.seasons])


	return (
		<CalendarContext.Provider value={{
			currentBuilding: props.currentBuilding,
			currentOrganization: props.currentOrganization,
			setResourcesHidden: props.setResourcesHidden,
			resourcesHidden: props.resourcesHidden,
			resourceHighlight,
			triggerResourceHighlight,
			tempEvents: tempEvents,
			enabledResources: props.enabledResources,
			setEnabledResources: props.setEnabledResources,
			laneSelected: props.laneSelected,
			setLaneSelected: props.setLaneSelected,
			calendarViewMode: viewMode
		}}>
			{props.children}
		</CalendarContext.Provider>
	);
}

export default CalendarProvider


