import React, {FC, memo, useEffect, useMemo, useState} from 'react';
import styles from './calender-resource-filter.module.scss';
import ColourCircle from "@/components/building-calendar/modules/colour-circle/colour-circle";
import {Checkbox, Button, Fieldset, Radio} from "@digdir/designsystemet-react";
import {
	useCurrentBuilding,
	useCurrentOrganization,
	useEnabledResources,
	useExternalMatchLane,
	useIsOrganization,
	useResourceHighlight,
	useTempEvents
} from "@/components/building-calendar/calendar-context";
import {useTrans} from "@/app/i18n/ClientTranslationProvider";
import MobileDialog from "@/components/dialog/mobile-dialog";
import {useIsMobile} from "@/service/hooks/is-mobile";
import {InformationSquareIcon} from "@navikt/aksel-icons";
import ResourceInfoModal
	from "@/components/building-calendar/modules/resource-filter/resource-info-popper/resource-info-popper";
import {useBuildingResources} from "@/service/api/building";
import ResourceLabel from "@/components/building-calendar/modules/resource-filter/resource-label";
import LaneInfo from "@/components/building-calendar/modules/resource-filter/lane-info";
import {FreeTimeSlotsResponse} from "@/service/hooks/api-hooks";
import {useQueryClient} from "@tanstack/react-query";
import {ResourceUsesTimeSlots} from "@/components/building-calendar/util/calender-helpers";
import {useBuilding} from "@/service/api/building";
import {isApplicationDeactivated} from "@/service/utils/deactivation-utils";
import {IResource} from "@/service/types/resource.types";
import {HospitalityLine} from "@/components/hospitality-notice/hospitality-notice";
import {BANEDAGBOKA_LANE_RESOURCE_ID} from "@/components/building-calendar/util/external-match-lane";
import {
	toggleAllResources,
	toggleLane,
	toggleResource
} from "@/components/building-calendar/modules/resource-filter/filter-selection";


interface GroupedResources {
	slotted: CalendarResourceFilterOption[];
	normal: CalendarResourceFilterOption[];
}

export interface CalendarResourceFilterOption {
	value: string;
	label: string;
	deactivated?: boolean;
	buildingId: number | string;
	/** Food and drink can be ordered for the room (has_hospitality of GET /buildings/{id}/resources) */
	hasHospitality?: boolean;
}

interface CalendarResourceFilterProps {
	open: boolean;
	transparent: boolean;
	setOpen: (open: boolean) => void;
	filteredResources?: IResource[];
	/** Whether the calendar has the lane «Bane (Banedagboka)», and with it the lane's checkbox. */
	hasLane?: boolean;
}


const CalendarResourceFilter: FC<CalendarResourceFilterProps> = ({
																	 open,
																	 transparent,
																	 setOpen,
																	 filteredResources,
																	 hasLane = false
																 }) => {
	const buildingId = useCurrentBuilding();
	const organization = useCurrentOrganization();
	const isOrgMode = useIsOrganization();
	const isMobile = useIsMobile();
	const t = useTrans();
	const [popperResource, setPopperResource] = useState<CalendarResourceFilterOption | null>(null);
	const {setEnabledResources, enabledResources} = useEnabledResources();
	const {laneSelected, setLaneSelected} = useExternalMatchLane();
	const {resourceHighlight} = useResourceHighlight();
	const queryClient = useQueryClient();
	const {data: building} = useBuilding(buildingId);
	const {data: allResources} = useBuildingResources(buildingId);

	// Use filtered resources if provided, otherwise fall back to all building resources
	const resources = useMemo(() => {
		const resourceList = isOrgMode ? filteredResources : allResources;

		// Sort by sort field (ascending), with null values at the end
		return resourceList?.sort((a, b) => {
			if (a.sort === null && b.sort === null) return 0;
			if (a.sort === null) return 1;
			if (b.sort === null) return -1;
			return a.sort - b.sort;
		});

	}, [filteredResources, allResources, isOrgMode])


	const resourcesWithSlots = useMemo(() => {
		// Get all cached queries that match the pattern
		const freeTimeQueries = queryClient.getQueriesData<FreeTimeSlotsResponse>({
			queryKey: ['buildingFreeTime', buildingId]
		});

		const slottedResources = new Set<string>();

		// Check each cached query for resources with free time slots
		freeTimeQueries.forEach(([_key, data]) => {
			if (data) {
				Object.keys(data).forEach(resourceId => {
					if (data[resourceId]?.length > 0) {
						slottedResources.add(resourceId);
					}
				});
			}
		});

		return slottedResources;
	}, [queryClient, buildingId]);

	// console.log("resourcesWithSlots", resourcesWithSlots)

	const resourceOptions = useMemo<CalendarResourceFilterOption[]>(() => {
		return (resources || []).map((resource, index) => ({
			value: resource.id.toString(),
			label: resource.name,
			deactivated: building ? isApplicationDeactivated(resource, building) : resource.deactivate_application,
			buildingId: resource.building_id!
		}));
	}, [resources, building]);


	const groupedResources = useMemo<GroupedResources>(() => {
		const slotted: CalendarResourceFilterOption[] = [];
		const normal: CalendarResourceFilterOption[] = [];

		(resources || []).forEach(resource => {
			const option: CalendarResourceFilterOption = {
				value: resource.id.toString(),
				label: resource.name,
				deactivated: building ? isApplicationDeactivated(resource, building) : resource.deactivate_application,
				buildingId: resource.building_id!,
				hasHospitality: resource.has_hospitality
			};

			if (ResourceUsesTimeSlots(resource)) {
				slotted.push(option);
			} else {
				normal.push(option);
			}
		});
		return {slotted, normal};

		// // If there are any slotted resources selected, only show those
		// // If there are any normal resources selected, only show those
		// // If nothing is selected, default to showing normal resources
		// const hasSlottedSelected = slotted.some(r => enabledResources.has(r.value));
		// const hasNormalSelected = normal.some(r => enabledResources.has(r.value));
		//
		// if (hasSlottedSelected) {
		// 	return { slotted, normal: [] };
		// } else if (hasNormalSelected || !hasSlottedSelected) {
		// 	return { slotted: [], normal };
		// }
		//
		// return { slotted, normal: [] };
	}, [resources, building]);

	useEffect(() => {
		// Only run this once when component mounts
		setEnabledResources(prevEnabled => {
			// If nothing is enabled yet, check if we should auto-enable
			if (prevEnabled.size === 0) {
				// Special case: If building has exactly 1 resource and it's a timeslot resource, auto-select it
				if (resources && resources.length === 1 && ResourceUsesTimeSlots(resources[0])) {
					return new Set([resources[0].id.toString()]);
				}
				// Otherwise, leave empty (no resources enabled)
				// This will show all resources in the calendar but none selected
			}
			return prevEnabled;
		});
	}, [resources, setEnabledResources, groupedResources]);


	const onToggle = (resourceId: string, isSlotted: boolean) => {
		setEnabledResources(prevEnabled =>
			toggleResource(prevEnabled, resourceId, isSlotted, groupedResources.slotted.map(r => r.value)));
	};

	const onToggleAll = (resources: CalendarResourceFilterOption[]) => {
		setEnabledResources(prevEnabled => toggleAllResources(prevEnabled, resources.map(r => r.value)));
	};

	// console.log('enabled', enabledResources, resources)
	const content = (
		<div
			className={`${styles.resourceToggleContainer} ${!open ? styles.hidden : ''}  ${transparent ? styles.transparent : ''} ${resourceHighlight && open ? styles.glowNoTop : ''}`}
		>


			{groupedResources.slotted.length > 0 && (
				<Fieldset>
					<Fieldset.Legend style={{marginLeft: '0.5rem'}}>{t('bookingfrontend.timeslot_resources')}</Fieldset.Legend>
					<Fieldset.Description style={{marginLeft: '0.5rem'}}>
						{t('bookingfrontend.timeslot_resources_description')}
					</Fieldset.Description>
					{groupedResources.slotted.map(resource => (
						<div key={resource.value}
							 className={`${styles.resourceItem} ${enabledResources.has(resource.value) ? styles.active : ''} ${resource.deactivated ? styles.deactivated : ''}`}>

							<Radio
								key={resource.value}
								value={resource.value}
								name="slotted-resource"
								checked={enabledResources.has(resource.value) || false}
								onChange={() => onToggle(resource.value, true)}
								label={
									<div className={`${styles.resourceLabel} text-normal`}>
										<div className={styles.resourceLabelWrapper}>
											<ColourCircle resourceId={+resource.value} size={'medium'}/>
											<div className={styles.resourceTitle}>
												<span>{resource.label}</span>
												{resource.deactivated && (
													<span className={styles.deactivatedText}>
														({t('bookingfrontend.booking_unavailable')})
													</span>
												)}
												<HospitalityLine hasHospitality={resource.hasHospitality}/>
											</div>
										</div>
										{!isMobile && (
											<Button
												variant={'tertiary'}
												data-size={'sm'}
												onClick={() => setPopperResource(resource)}
											>
												<InformationSquareIcon fontSize={'1.5rem'}/>
											</Button>
										)}
									</div>
								}
								className={styles.resourceCheckbox}
							/>
						</div>
					))}
				</Fieldset>
			)}
			{groupedResources.normal.length > 0 && (
				<Fieldset>
					<Fieldset.Legend style={{marginLeft: '0.5rem'}}>{t('bookingfrontend.calendar_resources')}</Fieldset.Legend>
					<div className={`${styles.resourceItem} ${groupedResources.normal.every(r => enabledResources.has(r.value)) ? styles.active : ''} `}>
						<Checkbox
							value={'choose_all'}
							id={`resource-all`}
							checked={groupedResources.normal.every(r => enabledResources.has(r.value))}
							onChange={() => onToggleAll(groupedResources.normal)}
							label={<ResourceLabel resource={{label: t('bookingfrontend.select_all')}}/>}
							className={styles.resourceCheckbox}
						/>
					</div>
					{groupedResources.normal.map(resource => (
						<div key={resource.value}
							 className={`${styles.resourceItem} ${enabledResources.has(resource.value) ? styles.active : ''} ${resource.deactivated ? styles.deactivated : ''}`}>
							<Checkbox
								value={resource.value}
								id={`resource-${resource.value}`}
								checked={enabledResources.has(resource.value)}
								onChange={() => onToggle(resource.value, false)}
								label={<ResourceLabel resource={resource} onInfo={() => setPopperResource(resource)}/>}
								className={styles.resourceCheckbox}
							/>
						</div>
					))}
				</Fieldset>
			)}
			{hasLane && (
				<div className={`${styles.resourceItem} ${styles.laneItem} ${laneSelected ? styles.active : ''}`}>
					<Checkbox
						value={'external-match-lane'}
						id={'external-match-lane'}
						checked={laneSelected}
						onChange={() => setLaneSelected(toggleLane)}
						label={<ResourceLabel resource={{label: t('bookingfrontend.external_match_lane'), value: `${BANEDAGBOKA_LANE_RESOURCE_ID}`}}/>}
						description={t('bookingfrontend.external_match_lane_help')}
						className={styles.resourceCheckbox}
					/>
					<LaneInfo/>
				</div>
			)}



			{!isMobile && (
				<ResourceInfoModal resource_id={popperResource?.value || null}
								   resource_name={popperResource?.label || null} onClose={() => {
					setPopperResource(null);
				}}/>
			)}
		</div>
	);

	if (isMobile) {
		return (
			<div className={styles.resourceToggleContainer}>
				<MobileDialog
					open={open}
					onClose={() => setOpen(false)}
					dialogId={'calendar-resource-toggle'}
					aria-label={t('bookingfrontend.calendar_resources')}
					footer={(attemptClose) => (
						<Button
							variant="primary"
							data-size="md"
							onClick={attemptClose}
							style={{ width: '100%' }}
						>
							{t('common.save')}
						</Button>
					)}
				>
					{content}
				</MobileDialog>
			</div>
		)
	}

	return content
};

export default memo(CalendarResourceFilter);


