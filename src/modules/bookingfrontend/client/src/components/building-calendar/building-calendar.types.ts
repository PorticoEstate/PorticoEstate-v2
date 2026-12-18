import {IEvent, IShortResource} from "@/service/pecalendar.types";
import {EventClickArg, EventContentArg} from "@fullcalendar/core";
import {EventImpl} from "@fullcalendar/core/internal";
import {IApplication} from "@/service/types/api/application.types";
import type {IExternalMatch} from "@/service/external-matches/external-match.types";


export type ValidCalendarType = IEvent['type'] | 'temporary' | 'background'

// A specific schedule entity to focus/highlight when the calendar is opened
// via a deep link (e.g. from an application's reserved times list).
export interface HighlightEntity {
    type: IEvent['type'];
    id: number;
}

export interface FCEventContentArg<T = EventImpl> extends Omit<EventContentArg, 'event'> {
    event: T
}

export interface FCEventClickArg<T = EventImpl> extends Omit<EventClickArg, 'event'> {
    event: T
}


export type FCallBaseEvent = FCallEvent | FCallTempEvent | FCallBackgroundEvent | FCallExternalMatchEvent

export interface FCallEvent {
    id: number;
    title: string;
    start: Date;
    end: Date;
    allDay?: boolean;
    className: string[] | string;
    extendedProps: {
        actualStart: Date;
        actualEnd: Date;
        isExtended: boolean;
        source: IEvent;
        type: Exclude<IEvent['type'], 'temporary'>
		isRecurringInstance?: boolean;
		isPartialApplication?: boolean;
    };
}

export interface FCallTempEvent {
    id: string;
    title: string;
    start?: Date;
    end?: Date;
    allDay: boolean
    editable: boolean,
	// className: string[] | string;
    extendedProps: {
        type: 'temporary',
        resources: (string | number)[],
        applicationId?: string | number;
        building_id: string | number;
        baseApplication?: Partial<IApplication>;
        restorePendingData?: boolean;
		isRecurringInstance?: boolean;
		isPartialApplication?: boolean;
		_weekOffset?: number;
		source?: IApplication;
    };
}

export interface FCallBackgroundEvent {
    start: Date;
    end: Date;
    display: 'background'
    allDay?: boolean;
    classNames: string[] | string;
    extendedProps: {
        closed?: boolean;
        type: 'background'
		source?: string;
		debug?: any;
    }
}

/**
 * A Banedagboka match (part of GH issue 1583). Read-only: not clickable, not editable, and kept out of
 * every overlap check, which consider only event/booking/allocation and closed time.
 */
export interface FCallExternalMatchEvent {
    id: string;
    title: string;
    start: Date;
    end: Date;
    allDay: false;
    editable: false;
    className: string[] | string;
    extendedProps: {
        type: 'external_match';
        source: IExternalMatch;
    };
}
