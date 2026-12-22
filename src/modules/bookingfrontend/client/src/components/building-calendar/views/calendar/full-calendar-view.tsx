import React, {Dispatch, FC, useCallback, useEffect, useMemo, useRef, useState} from 'react';
import { IResource } from '@/service/types/resource.types';
import interactionPlugin, {EventResizeDoneArg} from "@fullcalendar/interaction";
import dayGridPlugin from "@fullcalendar/daygrid";
import timeGridPlugin from "@fullcalendar/timegrid";
import listPlugin from "@fullcalendar/list";
import {DateTime} from "luxon";
import {
	FCallBackgroundEvent,
	FCallBaseEvent,
	FCallEvent,
	FCallExternalMatchEvent,
	FCallTempEvent, FCEventClickArg,
	FCEventContentArg,
	HighlightEntity
} from "@/components/building-calendar/building-calendar.types";
import styles from "@/components/building-calendar/building-calender.module.scss";
import FullCalendar from "@fullcalendar/react";
import EventContentTemp from "@/components/building-calendar/modules/event/content/event-content-temp";
import EventContentList from "@/components/building-calendar/modules/event/content/event-content-list";
import EventContentAllDay from "@/components/building-calendar/modules/event/content/event-content-all-day";
import EventContent from "@/components/building-calendar/modules/event/content";
import {DateSelectArg, DateSpanApi, DatesSetArg, EventDropArg, EventInput} from "@fullcalendar/core";
import {EventImpl} from "@fullcalendar/core/internal";
import {IUpdatePartialApplication} from "@/service/types/api/application.types";
import {FCallEventConverter} from "@/components/building-calendar/util/event-converter";
import {useIsMobile} from "@/service/hooks/is-mobile";
import {useBookingUser, usePartialApplications, useServerSettings, useUpdatePartialApplication} from "@/service/hooks/api-hooks";
import {
	useCurrentBuilding,
	useEnabledResources,
	useExternalMatchLane,
	useIsOrganization,
	useTempEvents
} from "@/components/building-calendar/calendar-context";
import {IEvent} from "@/service/pecalendar.types";
import {useTrans} from "@/app/i18n/ClientTranslationProvider";
import {Season} from "@/service/types/Building";
import {useBuilding, useBuildingResources} from "@/service/api/building";
import { useToast } from "@/components/toast/toast-context";
import {isApplicationDeactivated} from "@/service/utils/deactivation-utils";
import {closingAxisLabel, SLOT_LABEL_FORMAT} from "@/components/building-calendar/util/closing-axis-label";
import {findSelectionOverlap} from "@/components/building-calendar/util/selection-overlap";
import {FCallExternalMatchConverter, isExternalMatchEvent, isExternalMatchVisible} from "@/components/building-calendar/util/external-match-converter";
import {hoursDrawnForLane, widenForLane} from "@/components/building-calendar/util/external-match-lane";
import EventContentExternalMatch from "@/components/building-calendar/modules/event/content/event-content-external-match";
import type {IExternalMatch} from "@/service/external-matches/external-match.types";

interface FullCalendarViewProps {
	calendarRef: React.MutableRefObject<FullCalendar | null>,
	viewMode: string,
	setViewMode: (viewMode: string) => void,
	selectEvent: (event: FCallEvent | FCallTempEvent, storedTempEvents: FCallTempEvent[], targetEl?: HTMLElement) => void,
	events?: IEvent[],
	/** Read-only Banedagboka matches (GH issue 1583): drawn, but never part of `events` or any overlap check. */
	externalMatches?: IExternalMatch[],
	setCurrentDate: (value: (((prevState: DateTime) => DateTime) | DateTime)) => void,
	currentDate: DateTime,
	seasons?: Season[],
	onDateChange: Dispatch<DatesSetArg>,
	currentTempEvent?: Partial<FCallTempEvent>,
	handleDateSelect?: (selectInfo?: Partial<DateSelectArg>) => void,
	highlightEvent?: HighlightEntity
}

/** One and the same array, so that a calendar without such hours is not given new events. */
const NO_CLOSED_HOURS: FCallBackgroundEvent[] = [];

const FullCalendarView: FC<FullCalendarViewProps> = (props) => {
	const {
		calendarRef,
		viewMode,
		setViewMode,
		selectEvent,
		events,
		externalMatches,
		setCurrentDate,
		currentDate,
		seasons: rawSeasons,
		currentTempEvent,
		handleDateSelect,
		highlightEvent
	} = props;
	// A season may legitimately have no resources, and the API then omits the
	// `resources` key altogether rather than sending an empty array. Normalise
	// once here so every `season.resources` read below is on an array. Absence
	// of `seasons` itself is preserved, since several branches test for it.
	// Still load-bearing: useBuildingSeasons now normalises too, but `rawSeasons` is a prop from the SSR fetchBuildingSeasons in building-calendar/index.tsx, which never touches that hook.
	const seasons = useMemo(
		() => rawSeasons?.map(season => Array.isArray(season.resources) ? season : {...season, resources: []}),
		[rawSeasons]
	);
	const isMobile = useIsMobile();
	const [calendarEvents, setCalendarEvents] = useState<(FCallBaseEvent)[]>([]);
	const [slotMinTime, setSlotMinTime] = useState('00:00:00');
	const [slotMaxTime, setSlotMaxTime] = useState('24:00:00');
	const [viewStart, setViewStart] = useState<DateTime | null>(null);
	const [viewEnd, setViewEnd] = useState<DateTime | null>(null);
	const {data: partials} = usePartialApplications();
	const updateMutation = useUpdatePartialApplication();
	const {tempEvents: storedTempEvents} = useTempEvents();
	const {enabledResources} = useEnabledResources();
	const {laneSelected} = useExternalMatchLane();
	const buildingId = useCurrentBuilding()
	const {data: building} = useBuilding(buildingId);
	const {data: resources} = useBuildingResources(buildingId)
	const t = useTrans();
	const {data: user} = useBookingUser();
	const { addToast } = useToast();
	const isOrg = useIsOrganization();
	const {data: serverSettings} = useServerSettings();
	// Admin-configurable: buildings without any seasons are open by default
	const closeWhenNoSeasons = serverSettings?.bookingfrontend_config?.close_calendar_without_season ?? false;

	useEffect(() => {
		if (calendarRef.current) {
			const calendarApi = calendarRef.current.getApi();
			const viewDate = DateTime.fromJSDate(calendarApi.getDate());

			// Only update if the dates don't match
			if (!currentDate.hasSame(viewDate, 'day')) {
				calendarApi.gotoDate(currentDate.toJSDate());
			}
		}
	}, [currentDate, calendarRef]);

	const generateBusinessHours = useCallback(() => {
		// For business hours, we'll use a simplified approach that doesn't mix seasons
		// The detailed season handling will be done in renderBackgroundEvents
		if (!viewStart || !viewEnd || !seasons) return [];

		// Find the primary season that covers most of the view period
		const viewMiddle = viewStart.plus({milliseconds: viewEnd.diff(viewStart).milliseconds / 2});
		const primarySeason = seasons.find(season => {
			if (!season.active) return false;
			const seasonStart = DateTime.fromISO(season.from_);
			const seasonEnd = DateTime.fromISO(season.to_);

			// Check if season has any resources that match enabled resources (from V2)
			// When no resources are enabled, show all seasons
			const hasMatchingResources = enabledResources.size === 0
				? true
				: season.resources.some(seasonResource =>
					enabledResources.has(seasonResource.id.toString())
				);

			return viewMiddle >= seasonStart && viewMiddle <= seasonEnd && hasMatchingResources;
		});

		if (!primarySeason) return [];

		// Use the primary season's boundaries for business hours
		return primarySeason.boundaries.map(boundary => ({
			daysOfWeek: [boundary.wday === 7 ? 0 : boundary.wday], // Convert Sunday from 7 to 0
			startTime: boundary.from_,
			endTime: boundary.to_
		}));
	}, [seasons, viewStart, viewEnd, enabledResources]);

	// Determine whether a given date falls within any active season (matching the
	// enabled resources). Used to close times that no season covers. When the
	// building has no seasons at all, every date is considered closed.
	const isDateCoveredBySeason = useCallback((date: DateTime): boolean => {
		// No seasons defined at all: closed or open depending on admin config
		if (!seasons || seasons.length === 0) return !closeWhenNoSeasons;

		return seasons.some(season => {
			if (!season.active) return false;
			const seasonStart = DateTime.fromISO(season.from_);
			const seasonEnd = DateTime.fromISO(season.to_);

			// When no resources are enabled, consider all seasons
			const hasMatchingResources = enabledResources.size === 0
				? true
				: season.resources.some(seasonResource =>
					enabledResources.has(seasonResource.id.toString())
				);

			return date >= seasonStart.startOf('day') && date <= seasonEnd.endOf('day') && hasMatchingResources;
		});
	}, [seasons, enabledResources, closeWhenNoSeasons]);

	// Memoize the results to prevent FullCalendar from receiving new object references on every render
	const businessHours = useMemo(() => generateBusinessHours(), [generateBusinessHours]);

	const visibleExternalMatches = useMemo(
		() => (externalMatches ?? []).filter(match => isExternalMatchVisible(match, enabledResources, laneSelected)),
		[externalMatches, enabledResources, laneSelected]
	);
	const visibleResourceMatches = useMemo(() => visibleExternalMatches.filter(match => !match.lane), [visibleExternalMatches]);

	const eventConstraint = useMemo(() => ({
		businessHours: businessHours,
		startTime: slotMinTime,
		// Use the calculated slotMaxTime which respects boundaries
		// but also extends to midnight when appropriate
		endTime: slotMaxTime
	}), [businessHours, slotMinTime, slotMaxTime]);

	// The grid is drawn far enough to show the matches in the lane on the days shown. Only drawn: eventConstraint keeps
	// the hours above.
	const drawnSlots = useMemo(() => {
		const slots = {min: slotMinTime, max: slotMaxTime};
		return viewStart && viewEnd ? widenForLane(slots, visibleExternalMatches, viewStart.toMillis(), viewEnd.toMillis()) : slots;
	}, [slotMinTime, slotMaxTime, visibleExternalMatches, viewStart, viewEnd]);


	const calculateAbsoluteMinMaxTimes = useCallback(() => {
		let minTime = '24:00:00';
		let maxTime = '00:00:00';

		// Helper function to extract time portion from datetime string
		const extractTime = (dateTimeStr: string): string => {
			const dt = DateTime.fromISO(dateTimeStr);
			return dt.toFormat('HH:mm:ss');
		};

		// Check all season boundaries
// Check season boundaries that are relevant to the current calendar view
		seasons?.forEach(season => {
			if (!season.active) return;

			const seasonStart = DateTime.fromISO(season.from_);
			const seasonEnd = DateTime.fromISO(season.to_);

			// If we have view dates, only consider seasons that overlap with the view (from V1)
			if (viewStart && viewEnd) {
				const seasonOverlapsView = seasonStart <= viewEnd && seasonEnd >= viewStart;
				if (!seasonOverlapsView) return;
			}

			// Check if season has any resources that match enabled resources (from V2)
			// When no resources are enabled, show all seasons
			const hasMatchingResources = enabledResources.size === 0
				? true
				: season.resources.some(seasonResource =>
					enabledResources.has(seasonResource.id.toString())
				);

			if (!hasMatchingResources) return;

			season.boundaries.forEach(boundary => {
				if (boundary.from_ < minTime) minTime = boundary.from_;
				if (boundary.to_ > maxTime) maxTime = boundary.to_;
			});
		});
		// Check events
		(events || []).forEach(event => {
			const eventStartTime = extractTime(event.from_);
			const eventEndTime = extractTime(event.to_);

			if (eventStartTime < minTime) minTime = eventStartTime;
			if (eventEndTime > maxTime) maxTime = eventEndTime;
		});
		// A late match widens the grid so it stays visible; one that ends after midnight keeps the day open to 24:00
		visibleResourceMatches.forEach(match => {
			const start = DateTime.fromISO(match.from_);
			const end = DateTime.fromISO(match.to_);
			const startTime = start.toFormat('HH:mm:ss');
			const endTime = start.hasSame(end, 'day') ? end.toFormat('HH:mm:ss') : '24:00:00';

			if (startTime < minTime) minTime = startTime;
			if (endTime > maxTime) maxTime = endTime;
		});

		// If seasons is not set and isOrg is true, set default times for organizations
		if (!seasons && isOrg) {
			if (minTime === '24:00:00') minTime = '08:00:00';
			if (maxTime === '00:00:00') maxTime = '23:00:00';
		}

		// Set default values if no valid times found
		const finalMinTime = minTime === "24:00:00" ? '00:00:00' : minTime;
		// Round down to the nearest full hour
		const minHour = Math.floor(parseInt(finalMinTime.split(':')[0]));
		setSlotMinTime(`${minHour.toString().padStart(2, '0')}:00:00`);

		// For max time, check if the calculated time is very late (23:45 or later)
		// If so, extend it to the end of day (24:00). Otherwise respect the boundary.
		// This means we'll respect season boundaries for display but allow booking until
		// midnight for seasons that end very late or when no boundaries exist.
		setSlotMaxTime(
			maxTime === "00:00:00" || // No boundaries found
			maxTime >= "23:45:00"     // Season closes very late
				? '24:00:00'          // Allow until midnight
				: maxTime             // Otherwise respect the boundary
		);
	}, [seasons, events, visibleResourceMatches, isOrg, viewStart, viewEnd, enabledResources]);

	useEffect(() => {
		calculateAbsoluteMinMaxTimes();
	}, [calculateAbsoluteMinMaxTimes]);


	const handleDateClick = useCallback((arg: { date: Date; dateStr: string; allDay: boolean; }) => {
		if (viewMode === 'dayGridMonth') {
			const clickedDate = DateTime.fromJSDate(arg.date);
			setCurrentDate(clickedDate);
			setViewMode('timeGridWeek');
			calendarRef.current?.getApi().gotoDate(clickedDate.toJSDate());
		}
	}, [calendarRef, setCurrentDate, setViewMode, viewMode]);


	const renderBackgroundEvents = useCallback(() => {
		const backgroundEvents: FCallBackgroundEvent[] = [];
		const today = DateTime.now();

		// Use actual calendar view dates if available, fallback to current date based calculation
		const startDate = viewStart || currentDate.startOf('week');
		const endDate = viewEnd || startDate.plus({weeks: 4});

		// Add past dates background
		if (startDate.toMillis() < today.toMillis()) {
			backgroundEvents.push({
				start: startDate.toJSDate(),
				end: today.toJSDate(),
				display: 'background',
				classNames: styles.closedHours,
				extendedProps: {
					type: 'background',
					source: 'past'
				}
			});
		}

		// Mark every date not covered by an active season as fully closed.
		// This runs regardless of season transitions so single-season buildings
		// (and buildings with no seasons) also close uncovered dates.
		for (let date = startDate; date < endDate; date = date.plus({days: 1})) {
			if (!isDateCoveredBySeason(date)) {
				backgroundEvents.push({
					start: date.startOf('day').toJSDate(),
					end: date.plus({days: 1}).startOf('day').toJSDate(),
					display: 'background',
					classNames: styles.closedHours,
					extendedProps: {
						closed: true,
						type: 'background',
						source: 'noSeason'
					}
				});
			}
		}

		// Check if we have season transitions during the view period
		const hasSeasonTransition = seasons && seasons.length > 1 && viewStart && viewEnd && seasons.some(season1 =>
			seasons.some(season2 =>
				season1.id !== season2.id &&
				season1.active && season2.active &&
				DateTime.fromISO(season1.to_) >= viewStart &&
				DateTime.fromISO(season2.from_) <= viewEnd
			)
		);

		// Only add custom background events during season transitions
		if (hasSeasonTransition) {
			for (let date = startDate; date < endDate; date = date.plus({days: 1})) {
				const dayOfWeek = date.weekday;

				// Find the season that applies to this specific day
				const applicableSeasons = seasons?.filter(season => {
					if (!season.active) return false;
					const seasonStart = DateTime.fromISO(season.from_);
					const seasonEnd = DateTime.fromISO(season.to_);

					// Check if season has any resources that match enabled resources (from V2)
					// When no resources are enabled, show all seasons
					const hasMatchingResources = enabledResources.size === 0
						? true
						: season.resources.some(seasonResource =>
							enabledResources.has(seasonResource.id.toString())
						);

					// Check if this day falls within the season's date range
					return date >= seasonStart.startOf('day') && date <= seasonEnd.endOf('day') && hasMatchingResources;
				}) || [];

				// Check if any applicable season covers this date but has no boundary for this weekday
				const isDateInSeasonWithNoBoundary = applicableSeasons?.some(season => {
					const seasonStart = DateTime.fromISO(season.from_);
					const seasonEnd = DateTime.fromISO(season.to_);
					const hasMatchingResources = enabledResources.size === 0
						? true
						: season.resources.some(seasonResource =>
							enabledResources.has(seasonResource.id.toString())
						);

					// Date is within season range and has matching resources
					const dateInRange = date >= seasonStart && date <= seasonEnd && hasMatchingResources;
					// But season has no boundary defined for this weekday
					const noBoundaryForDay = !season.boundaries.some(b => b.wday === dayOfWeek);

					return dateInRange && noBoundaryForDay;
				});

				if (isDateInSeasonWithNoBoundary) {
					// Add full-day closed background for days missing from season boundaries
					backgroundEvents.push({
						start: date.startOf('day').toJSDate(),
						end: date.plus({days: 1}).startOf('day').toJSDate(),
						display: 'background',
						classNames: styles.closedHours,
						extendedProps: {
							closed: true,
							type: 'background',
							source: 'seasonMissingDay'
						}
					});
					continue;
				}

				// If multiple seasons apply to the same day, prioritize the one that starts most recently
				const daysSeason = applicableSeasons.sort((a, b) => {
					const aStart = DateTime.fromISO(a.from_);
					const bStart = DateTime.fromISO(b.from_);
					return bStart.toMillis() - aStart.toMillis(); // Most recent first
				})[0];

				if (!daysSeason) continue;

				const dayBoundaries = daysSeason.boundaries.filter(b => b.wday === dayOfWeek);
				if (dayBoundaries.length === 0) continue;

				// Check if this day's season boundaries differ from the primary season used for businessHours
				const viewMiddle = viewStart.plus({milliseconds: viewEnd.diff(viewStart).milliseconds / 2});
				const primarySeason = seasons.find(season => {
					if (!season.active) return false;
					const seasonStart = DateTime.fromISO(season.from_);
					const seasonEnd = DateTime.fromISO(season.to_);

					// Check resources (from V2)
					// When no resources are enabled, show all seasons
					const hasMatchingResources = enabledResources.size === 0
						? true
						: season.resources.some(seasonResource =>
							enabledResources.has(seasonResource.id.toString())
						);

					return viewMiddle >= seasonStart && viewMiddle <= seasonEnd && hasMatchingResources;
				});

				// Only add background events if this day uses a different season than the primary one
				if (daysSeason.id !== primarySeason?.id) {
					const sortedBoundaries = dayBoundaries.sort((a, b) => a.from_.localeCompare(b.from_));

					// Add background for time before first opening
					const firstBoundaryFrom = sortedBoundaries[0].from_;
					if (firstBoundaryFrom !== "00:00:00") {
						backgroundEvents.push({
							start: date.startOf('day').toJSDate(),
							end: date.set({
								hour: parseInt(firstBoundaryFrom.split(':')[0]),
								minute: parseInt(firstBoundaryFrom.split(':')[1])
							}).toJSDate(),
							display: 'background',
							classNames: styles.closedHours,
							extendedProps: {
								closed: true,
								type: 'background',
								source: `season-${daysSeason.id}-beforeStart`
							}
						});
					}

					// Add background for time after last closing
					const lastBoundary = sortedBoundaries[sortedBoundaries.length - 1];
					const lastBoundaryTo = lastBoundary.to_;
					if (lastBoundaryTo < "23:45:00") {
						backgroundEvents.push({
							start: date.set({
								hour: parseInt(lastBoundaryTo.split(':')[0]),
								minute: parseInt(lastBoundaryTo.split(':')[1])
							}).toJSDate(),
							end: date.plus({days: 1}).startOf('day').toJSDate(),
							display: 'background',
							classNames: styles.closedHours,
							extendedProps: {
								closed: true,
								type: 'background',
								source: `season-${daysSeason.id}-afterHours`
							}
						});
					}
				}
			}
		}

		return backgroundEvents;
	}, [currentDate, seasons, viewStart, viewEnd, enabledResources, isDateCoveredBySeason]);


	useEffect(() => {

	}, [currentDate]);

	useEffect(() => {
		const convertedEvents = (events || [])
			.map((e) => FCallEventConverter(e, enabledResources, user))
			.filter(e => e.mainEvent || e.backgroundEvent);

		// Appended after the schedule events, which prioritizeEvents has already filtered: matches never go through it.
		const externalMatchEvents = (externalMatches ?? [])
			.map(match => FCallExternalMatchConverter(match, enabledResources, laneSelected))
			.filter((item): item is FCallExternalMatchEvent => item !== null);

		const allEvents: FCallBaseEvent[] = [
			...convertedEvents.map(e => e.mainEvent).filter<FCallEvent>((item): item is FCallEvent => item !== null),
			...convertedEvents.map(e => e.backgroundEvent).filter<FCallBackgroundEvent>((item): item is FCallBackgroundEvent => item !== null),
			...externalMatchEvents,
			...renderBackgroundEvents()
		];

		setCalendarEvents(allEvents);
	}, [events, externalMatches, enabledResources, laneSelected, renderBackgroundEvents, user]);

	useEffect(() => {
		if (isMobile) {
			// const newView = whichView(window.innerWidth);
			const calendarApi = calendarRef.current?.getApi(); // Access calendar API

			if (calendarApi && 'timeGridDay' !== viewMode && 'listWeek' !== viewMode && 'listDay' !== viewMode) {
				setViewMode('timeGridDay')
				// calendarApi.changeView(newView); // Change view dynamically
			}
		}
	}, [isMobile, setViewMode, viewMode]);

	function renderEventContent(eventInfo: FCEventContentArg<FCallBaseEvent>) {
		const type = eventInfo.event.extendedProps.type;


		if (type === 'background') {
			return null;
		}
		if (type === 'temporary') {
			return <EventContentTemp
				eventInfo={eventInfo as FCEventContentArg<FCallTempEvent>}
			/>
		}

		const viewType = calendarRef.current?.getApi().view.type;
		if (type === 'external_match') {
			return <EventContentExternalMatch
				eventInfo={eventInfo as FCEventContentArg<FCallExternalMatchEvent>}
				list={viewType === 'listWeek' || viewType === 'listDay'}
			/>;
		}
		if (viewType === 'listWeek' || viewType === 'listDay') {
			return <EventContentList
				eventInfo={eventInfo as FCEventContentArg<FCallEvent>}
			/>;
		}
		if (eventInfo.event.allDay) {
			return <EventContentAllDay
				eventInfo={eventInfo as FCEventContentArg<FCallEvent>}
			/>;
		}


		return <EventContent
			eventInfo={eventInfo as FCEventContentArg<FCallEvent>}
		/>
	}
	const tempEventArr = useMemo(() => Object.values(storedTempEvents), [storedTempEvents])

	// Matches a rendered calendar event against the deep-link highlight target.
	// Both id and type must match — a booking and an event can share a numeric id.
	const isHighlightMatch = useCallback((event: { id?: string | number; extendedProps?: any }) => {
		if (!highlightEvent) return false;
		return String(event.id) === String(highlightEvent.id)
			&& event.extendedProps?.type === highlightEvent.type;
	}, [highlightEvent]);

	// Scroll the highlighted entity into view once when arriving via a deep link.
	const highlightHandledRef = useRef<string | null>(null);
	useEffect(() => {
		highlightHandledRef.current = null;
	}, [highlightEvent?.type, highlightEvent?.id]);

	const handleEventDidMount = useCallback((info: { event: { id?: string | number; extendedProps?: any }; el: HTMLElement }) => {
		if (!isHighlightMatch(info.event)) return;
		const key = `${highlightEvent!.type}-${highlightEvent!.id}`;
		if (highlightHandledRef.current === key) return;
		highlightHandledRef.current = key;
		// Defer until the calendar has finished laying out the week.
		setTimeout(() => {
			info.el.scrollIntoView({behavior: 'smooth', block: 'center'});
		}, 300);
	}, [isHighlightMatch, highlightEvent]);

	const handleEventClick = useCallback((clickInfo: FCEventClickArg<FCallBaseEvent>) => {
		// Check if the clicked event is a background event
		if ('display' in clickInfo.event && clickInfo.event.display === 'background') {
			// Do not open popper for background events
			return;
		}
		// A Banedagboka match is read-only: no popper, nothing to open
		if (isExternalMatchEvent(clickInfo.event)) {
			return;
		}

		// Check if the event is a valid, interactive event
		if ('id' in clickInfo.event && clickInfo.event.id) {
			selectEvent(clickInfo.event, tempEventArr, clickInfo.el);
		}
	}, [selectEvent, tempEventArr]);

	const checkEventOverlap = useCallback((span: DateSpanApi, movingEvent: EventImpl | null): boolean => {
		const calendarApi = calendarRef.current?.getApi();
		if (!calendarApi) return false;

		const selectStart = DateTime.fromJSDate(span.start);
		const selectEnd = DateTime.fromJSDate(span.end);

		// Prevent selections in the past
		const now = DateTime.now();
		if (selectStart < now) {
			// Only show toast for actual user selection attempts, not for validation calls
			if (span.end && span.start) { // This indicates a complete user selection
				addToast({
					type: 'info',
					// title: t('bookingfrontend.error'),
					text: t('bookingfrontend.start_time_in_past'),
					autoHide: true,
					messageId: 'start_time_in_past' // Unique ID for this type of error
				});
			}
			return false;
		}

		// Check if the calendar is deactivated for the building
		if (building?.deactivate_calendar) {
			// Only show toast for actual user selection attempts
			if (span.end && span.start) {
				addToast({
					type: 'warning',
					text: t('bookingfrontend.booking_unavailable'),
					autoHide: true,
					messageId: 'calendar_deactivated'
				});
			}
			return false;
		}

		// Check if any selected resources have deactivated applications
		const selectedResources = [...enabledResources].map(Number);
		const deactivatedResources = selectedResources.filter(resourceId => {
			const resource = resources?.find(r => r.id === resourceId);
			return resource && building ? isApplicationDeactivated(resource, building) : resource?.deactivate_application;
		});

		if (deactivatedResources.length > 0) {
			// Only show toast for actual user selection attempts
			if (span.end && span.start) {
				addToast({
					type: 'warning',
					text: t('bookingfrontend.booking_unavailable'),
					autoHide: true,
					messageId: 'booking_unavailable'
				});
			}
			return false;
		}

		// Check if selection is on a day that's within a season but has no boundary defined
		const selectionDate = selectStart.startOf('day');
		const selectionWeekday = selectionDate.weekday;

		const isSelectionInClosedSeasonDay = seasons?.some(season => {
			const seasonStart = DateTime.fromISO(season.from_).startOf('day');
			const seasonEnd = DateTime.fromISO(season.to_).startOf('day');

			// Check if season has any resources that match enabled resources
			// When no resources are enabled, show all seasons
			const hasMatchingResources = enabledResources.size === 0
				? true
				: season.resources.some(seasonResource =>
					enabledResources.has(seasonResource.id.toString())
				);

			// Selection date is within season range and has matching resources
			const dateInRange = season.active &&
				selectionDate >= seasonStart &&
				selectionDate <= seasonEnd &&
				hasMatchingResources;

			// But season has no boundary defined for this weekday
			const noBoundaryForDay = !season.boundaries.some(b => b.wday === selectionWeekday);

			return dateInRange && noBoundaryForDay;
		});

		if (isSelectionInClosedSeasonDay) {
			// Only show toast for actual user selection attempts
			if (span.end && span.start) {
				addToast({
					type: 'info',
					text: t('bookingfrontend.booking_unavailable'),
					autoHide: true,
					messageId: 'season_day_closed'
				});
			}
			return false;
		}

		// Block selections on any day not covered by an active season (closed by default)
		let hasUncoveredDay = false;
		for (let date = selectStart.startOf('day'); date <= selectEnd.startOf('day'); date = date.plus({days: 1})) {
			if (!isDateCoveredBySeason(date)) {
				hasUncoveredDay = true;
				break;
			}
		}

		if (hasUncoveredDay) {
			// Only show toast for actual user selection attempts
			if (span.end && span.start) {
				addToast({
					type: 'info',
					text: t('bookingfrontend.booking_unavailable'),
					autoHide: true,
					messageId: 'no_season_closed'
				});
			}
			return false;
		}

		// Check if selection is within business hours for each specific day
		// Only do this validation if we have seasons and this is a final selection (not just validation calls)
		if (seasons && span.start && span.end && span.allDay === false) {
			const selectionStart = DateTime.fromJSDate(span.start);
			const selectionEnd = DateTime.fromJSDate(span.end);

			// Check each day in the selection span
			for (let date = selectionStart.startOf('day'); date <= selectionEnd.startOf('day'); date = date.plus({days: 1})) {
				// Find all active seasons that cover this day AND match the enabled
				// resources. A building can have several overlapping seasons covering
				// the same dates with different opening hours (e.g. one resource open
				// 09:00-14:30, another 14:30-20:00). Picking just the first season by
				// date would validate against the wrong resource's hours and wrongly
				// flag every selection as "outside opening hours".
				const daysSeasons = seasons.filter(season => {
					if (!season.active) return false;
					const seasonStart = DateTime.fromISO(season.from_);
					const seasonEnd = DateTime.fromISO(season.to_);
					if (date < seasonStart.startOf('day') || date > seasonEnd.endOf('day')) return false;

					// When no resources are enabled, consider all seasons
					return enabledResources.size === 0
						? true
						: season.resources.some(seasonResource =>
							enabledResources.has(seasonResource.id.toString())
						);
				});

				if (daysSeasons.length === 0) continue; // No matching season = allow (fallback)

				// Get boundaries for this day's weekday across all matching seasons
				const dayOfWeek = date.weekday;
				const dayBoundaries = daysSeasons.flatMap(season =>
					season.boundaries.filter(b => b.wday === dayOfWeek)
				);

				if (dayBoundaries.length === 0) continue; // No boundaries = allow (fallback)

				// Check if the selection overlaps with this day
				const dayStart = date.startOf('day');
				const dayEnd = date.endOf('day');
				const selectionStartOnDay = DateTime.max(selectionStart, dayStart);
				const selectionEndOnDay = DateTime.min(selectionEnd, dayEnd);

				if (selectionStartOnDay >= selectionEndOnDay) continue; // No overlap with this day

				// Selection overlaps with this day - check business hours
				let isWithinBusinessHours = false;

				for (const boundary of dayBoundaries) {
					const boundaryStart = date.set({
						hour: parseInt(boundary.from_.split(':')[0]),
						minute: parseInt(boundary.from_.split(':')[1]),
						second: 0
					});
					const boundaryEnd = date.set({
						hour: parseInt(boundary.to_.split(':')[0]),
						minute: parseInt(boundary.to_.split(':')[1]),
						second: 0
					});

					// Check if the selection for this day is within this boundary
					if (selectionStartOnDay >= boundaryStart && selectionEndOnDay <= boundaryEnd) {
						isWithinBusinessHours = true;
						break;
					}
				}

				if (!isWithinBusinessHours) {
					// Outside business hours - only show toast for complete selections
					if (span.end && span.start && selectionEnd.diff(selectionStart).milliseconds > 0) {
						addToast({
							type: 'info',
							text: t('bookingfrontend.outside_opening_hours') || 'Outside opening hours',
							autoHide: true,
							messageId: 'outside_business_hours'
						});
					}
					return false;
				}
			}
		}

		// Get all events in the calendar
		const allEvents = calendarApi.getEvents();

		// Filter to only get actual events (not background events)
		const relevantEvents = allEvents.filter(event => {
			const eventProps = event.extendedProps as any;
			// Skip the moving event if it exists
			if (movingEvent && event === movingEvent) {
				return false;
			}
			return eventProps.type === 'event' || eventProps.type === 'booking' || eventProps.type === 'allocation' || eventProps.closed;
		});
		const unixTime = Date.now() / 1000;
		const checkDirectBooking = (res?: IResource) => {
			if(!res || !res.direct_booking) {
				return false;
			}
			return unixTime > res.direct_booking;
		}

		// Check for resources with deny_application_if_booked flag
		// selectedResources already defined above
		let resourcesWithDenyFlagArr = events
			?.flatMap(event => event.resources)
			.filter(res => selectedResources.includes(res.id) && (resources?.find(r => r.id === res.id)?.deny_application_if_booked === 1 || checkDirectBooking(resources?.find(r => r.id === res.id))));
		const resourcesWithDenyFlag = [...new Set(resourcesWithDenyFlagArr?.map(a => a.id))];
		const hasResourceWithDenyFlag = resourcesWithDenyFlag && resourcesWithDenyFlag.length > 0;

		// Check the selection against each event's actual times. A booking on a resource that does not
		// allow overlaps is a real overlap; closed time (outside opening hours) is not, and must not be
		// reported as one, since the calendar shows no booking there (#1573).
		const overlap = findSelectionOverlap(
			relevantEvents
				.filter(event => event.extendedProps.actualStart || event.start)
				.map(event => ({
					start: (event.extendedProps.actualStart || event.start!).getTime(),
					end: (event.extendedProps.actualEnd || event.end || event.extendedProps.actualStart || event.start!).getTime(),
					type: event.extendedProps.type,
					closed: !!event.extendedProps.closed,
					title: event.title,
				})),
			selectStart.toMillis(),
			selectEnd.toMillis(),
			hasResourceWithDenyFlag
		);

		// Show a toast notification ONLY on final user selection
		if (overlap.kind === 'closed' && span.end && span.start) {
			addToast({
				type: 'info',
				text: t('bookingfrontend.outside_opening_hours') || 'Outside opening hours',
				autoHide: true,
				messageId: 'outside_business_hours'
			});
		}

		if (overlap.kind === 'booked' && span.end && span.start) {
			let message = <span>{t('bookingfrontend.resource_overlap_detected')}</span>;

			// Create a unique messageId based on the overlapping resources and event
			const resourceNames = resourcesWithDenyFlag.map(resource => {
				const res = resources?.find(r => r.id === resource);
				return res?.name || resource.toString();
			});
			if (resourceNames.length > 0) {
				message = <span>{message}<br />{t('bookingfrontend.no_overlap', {res: resourceNames.join(', ')})}</span>
			}
			const messageId = `overlap_${resourceNames.join('_')}_${overlap.title || 'unknown'}`;

			addToast({
				type: 'info',
				text: message,
				autoHide: true,
				messageId: messageId
			});
		}

		return overlap.kind === null;
	}, [enabledResources, events, resources, addToast, t, buildingId, seasons, isDateCoveredBySeason]);

	const handleEventResize = useCallback((resizeInfo: EventResizeDoneArg | EventDropArg) => {
		const newEnd = resizeInfo.event.end;
		const newStart = resizeInfo.event.start;
		if (!newEnd || !newStart) {
			// console.log("No new date")
			return;
		}

		console.log('Event resize debug:', {
			eventId: resizeInfo.event.id,
			type: resizeInfo.event.extendedProps?.type,
			isRecurringInstance: resizeInfo.event.extendedProps?.isRecurringInstance,
			hasSource: !!resizeInfo.event.extendedProps?.source,
			allProps: resizeInfo.event.extendedProps
		});
		if (resizeInfo.event.extendedProps?.type === 'temporary' &&
			'applicationId' in resizeInfo.event.extendedProps &&
			!resizeInfo.event.extendedProps?.isRecurringInstance) {
			const eventId = resizeInfo.event.extendedProps.applicationId;
			const dateId = resizeInfo.event.id;
			const existingEvent = partials?.list.find(app => +app.id === +eventId);

			if (!eventId || !dateId || !existingEvent) {
				// console.log("missing data", eventId, dateId, existingEvent)
				return;
			}

			// Check for overlap before updating
			const span: DateSpanApi = {
				start: newStart,
				end: newEnd,
				allDay: false,
				startStr: newStart.toISOString(),
				endStr: newEnd.toISOString()
			};

			// Only proceed with the update if there's no overlap
			const hasNoOverlap = checkEventOverlap(span, resizeInfo.event as EventImpl);

			if (!hasNoOverlap) {
				// If there's an overlap, revert the event to its original position
				resizeInfo.revert();
				return;
			}

			const updatedApplication: IUpdatePartialApplication = {
				id: eventId,
			}

			updatedApplication.dates = existingEvent.dates.map(date => {
				if (date.id && date && +dateId === +date.id) {
					return {
						...date,
						from_: newStart.toISOString(),
						to_: newEnd.toISOString()
					}
				}
				return date
			})

			updateMutation.mutate({id: existingEvent.id, application: updatedApplication});
		}

		// Handle recurring temp event manipulation
		else if (resizeInfo.event.extendedProps?.type === 'temporary' &&
				 resizeInfo.event.extendedProps?.isRecurringInstance &&
				 resizeInfo.event.extendedProps?.source) {

			const weekOffset = resizeInfo.event.extendedProps._weekOffset || 0;
			const originalApplicationId = resizeInfo.event.extendedProps.applicationId;

			const existingApplication = partials?.list.find(app => +app.id === +originalApplicationId);

			if (!existingApplication || !existingApplication.dates || existingApplication.dates.length === 0) {
				console.warn('Could not find original application for recurring temp event');
				resizeInfo.revert();
				return;
			}

			// Get the new times from the manipulated event
			const newStartDt = DateTime.fromJSDate(newStart);
			const newEndDt = DateTime.fromJSDate(newEnd);

			// Calculate what the original date should be by subtracting the week offset
			const newOriginalStart = newStartDt.minus({ weeks: weekOffset });
			const newOriginalEnd = newEndDt.minus({ weeks: weekOffset });

			console.log('Recurring manipulation debug:', {
				eventId: resizeInfo.event.id,
				weekOffset,
				originalApplicationId,
				manipulatedStart: newStartDt.toISO(),
				manipulatedEnd: newEndDt.toISO(),
				calculatedOriginalStart: newOriginalStart.toISO(),
				calculatedOriginalEnd: newOriginalEnd.toISO(),
				currentOriginalDate: existingApplication.dates[0]
			});

			// Check for overlap before updating
			const span: DateSpanApi = {
				start: newStart,
				end: newEnd,
				allDay: false,
				startStr: newStart.toISOString(),
				endStr: newEnd.toISOString()
			};

			const hasNoOverlap = checkEventOverlap(span, resizeInfo.event as EventImpl);

			if (!hasNoOverlap) {
				resizeInfo.revert();
				return;
			}

			// Update the original application's date
			const originalDate = existingApplication.dates[0];
			const updatedApplication: IUpdatePartialApplication = {
				id: originalApplicationId,
				dates: [{
					...originalDate,
					from_: newOriginalStart.toISO()!,
					to_: newOriginalEnd.toISO()!
				}]
			};

			updateMutation.mutate({id: originalApplicationId, application: updatedApplication});
		}

	}, [partials?.list, updateMutation, checkEventOverlap]);



	// The hours drawn only for the lane's matches look closed, on every day shown. With business hours FullCalendar has
	// greyed them already. Only a look: they are not marked `closed`, which checkEventOverlap would read.
	const laneClosedHours = useMemo<FCallBackgroundEvent[]>(() => {
		if (!viewStart || !viewEnd || businessHours.length > 0) return NO_CLOSED_HOURS;
		const days = Array.from({length: Math.round(viewEnd.diff(viewStart, 'days').days)}, (_, day) => viewStart.plus({days: day}));
		const greyed = calendarEvents.filter((event): event is FCallBackgroundEvent =>
			'display' in event && event.display === 'background' && event.classNames === styles.closedHours);
		const hours = hoursDrawnForLane({min: slotMinTime, max: slotMaxTime}, drawnSlots, days, greyed);
		return hours.length === 0 ? NO_CLOSED_HOURS : hours.map(span => ({
			...span,
			display: 'background',
			classNames: styles.closedHours,
			extendedProps: {type: 'background', source: 'lane'}
		}));
	}, [viewStart, viewEnd, businessHours, calendarEvents, slotMinTime, slotMaxTime, drawnSlots]);

	const calendarVisEvents = useMemo(() => [...calendarEvents, ...laneClosedHours, ...tempEventArr, currentTempEvent].filter(Boolean) as EventInput[], [calendarEvents, laneClosedHours, tempEventArr, currentTempEvent]);

	// The closing time is labelled only in the time-grid views, the ones that have a time axis (#1537).
	const closingLabel = viewMode.startsWith('timeGrid') ? closingAxisLabel(drawnSlots.max, DateTime.local().locale) : null;
	const calendar = (
		<FullCalendar
			ref={calendarRef}
			plugins={[interactionPlugin, dayGridPlugin, timeGridPlugin, listPlugin]}
			initialView={viewMode}
			slotMinTime={drawnSlots.min}
			slotMaxTime={drawnSlots.max}
			headerToolbar={false}
			slotDuration={"00:30:00"}
			themeSystem={'bootstrap'}
			allDayText={t('bookingfrontend.all_day')}
			firstDay={1}
			eventClick={(clickInfo) => handleEventClick(clickInfo as any)}
			datesSet={(dateInfo) => {
				props.onDateChange(dateInfo);
				setCurrentDate(DateTime.fromJSDate(dateInfo.start));
				// Update view dates for season-based calculations
				setViewStart(DateTime.fromJSDate(dateInfo.start));
				setViewEnd(DateTime.fromJSDate(dateInfo.end));
			}}
			eventContent={(eventInfo: FCEventContentArg<FCallEvent | FCallTempEvent | FCallExternalMatchEvent>) => renderEventContent(eventInfo)}
			views={{
				timeGrid: {
					slotLabelFormat: SLOT_LABEL_FORMAT
				},
				list: {
					eventClassNames: ({event: {extendedProps}}) => {
						return `clickable ${
							extendedProps.cancelled ? 'event-cancelled' : ''
						}`
					},
				},
				month: {
					eventTimeFormat: {
						hour: '2-digit',
						minute: '2-digit',
						hour12: false
					},
				},
			}}
			dayHeaderFormat={{weekday: 'long'}}
			dayHeaderContent={(args) => (
				<div className={styles.dayHeader}>
					<div>{args.date.toLocaleDateString('nb-NO', {weekday: 'long'})}</div>
					<div>{args.date.getDate()}</div>
				</div>
			)}
			weekNumbers={true}
			weekText="Uke "
			locale={DateTime.local().locale}
			selectable={!isOrg}
			height={'auto'}
			eventMaxStack={4}
			select={handleDateSelect}
			dateClick={handleDateClick}
			events={calendarVisEvents}
			eventClassNames={({event}) => {
				let classNames = '';

				if (event.extendedProps?.type === 'temporary') {
					classNames += `${styles.event} ${styles['event-temporary']}`;
				}

				// Add specific styling for partial applications from shopping cart
				if (event.extendedProps?.isPartialApplication) {
					classNames += ` ${styles['partial-application']}`;

					// Add special styling for recurring instances
					if (event.extendedProps?.isRecurringInstance) {
						classNames += ` ${styles['recurring-instance']}`;
					}
				}

				// Highlight the entity targeted by a deep link from an application's reserved times.
				if (isHighlightMatch(event)) {
					classNames += ` ${styles.highlightedEvent}`;
				}

				return classNames.trim();
			}}
			eventDidMount={handleEventDidMount}
			// editable={true}
			// selectOverlap={(stillEvent, movingEvent) => {
			//     console.log(stillEvent);
			//     return stillEvent?.extendedProps?.type !== 'event'
			// }}
			selectAllow={checkEventOverlap}
			eventResize={handleEventResize}
			eventDrop={handleEventResize}
			initialDate={currentDate.toJSDate()}

			businessHours={businessHours}
			eventConstraint={eventConstraint}
			selectConstraint={eventConstraint}

			// selectConstraint={{
			//     startTime: slotMinTime,
			//     endTime: slotMaxTime,
			//     daysOfWeek: props.seasons.map(season => (season.wday === 7 ? 0 : season.wday))
			// }}
			// style={{gridColumn: 2}}
		/>
	);

	return (
		<div className={closingLabel ? `${styles.calendarBody} ${styles.withClosingLabel}` : styles.calendarBody}>
			{calendar}
			{closingLabel && <div className={styles.closingAxisLabel}>{closingLabel}</div>}
		</div>
	);
}

export default FullCalendarView