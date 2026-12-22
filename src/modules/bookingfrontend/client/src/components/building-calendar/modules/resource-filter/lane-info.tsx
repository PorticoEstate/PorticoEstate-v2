import {FC, useEffect, useRef, useState} from "react";
import {Button, Paragraph} from "@digdir/designsystemet-react";
import {InformationSquareIcon} from "@navikt/aksel-icons";
import {useTrans} from "@/app/i18n/ClientTranslationProvider";
import ColourCircle from "@/components/building-calendar/modules/colour-circle/colour-circle";
import MobileDialog from "@/components/dialog/mobile-dialog";
import {BANEDAGBOKA_LANE_RESOURCE_ID} from "@/components/building-calendar/util/external-match-lane";
import styles from "@/components/building-calendar/modules/event/popper/event-popper.module.scss";

/**
 * The ⓘ of the lane «Bane (Banedagboka)» in the resource filter, and the explanation it opens. The lane is not a
 * resource, so there is nothing to fetch. It belongs beside the lane's checkbox, never in its label: in the label the
 * button's name would become a part of the checkbox's name, and a click in the dialog would tick the box.
 */
const LaneInfo: FC = () => {
	const t = useTrans();
	const [open, setOpen] = useState(false);
	const buttonRef = useRef<HTMLButtonElement>(null);
	const laneName = t('bookingfrontend.external_match_lane');
	const close = () => setOpen(false);

	// MobileDialog leaves the page without closing its <dialog>, so the browser does not give the focus back. It can
	// only be given back once the dialog is gone: until then everything behind it is inert.
	useEffect(() => {
		if (!open) {
			return;
		}
		const button = buttonRef.current;
		return () => button?.focus();
	}, [open]);

	return (
		<>
			<Button
				ref={buttonRef}
				variant={'tertiary'}
				data-size={'sm'}
				aria-label={`${t('bookingfrontend.more info')}: ${laneName}`}
				onClick={() => setOpen(true)}
			>
				<InformationSquareIcon fontSize={'1.5rem'} aria-hidden/>
			</Button>
			{open && (
				<MobileDialog
					open
					size={'hd'}
					dialogId={'external-match-lane-info'}
					onClose={close}
					title={<h3 className={styles.eventName}>
						<ColourCircle resourceId={BANEDAGBOKA_LANE_RESOURCE_ID} size={'medium'}/> {laneName}
					</h3>}
					footer={<Button variant={'tertiary'} className={'default'} data-size={'sm'} onClick={close}>{t('common.ok')}</Button>}
				>
					<Paragraph>{t('bookingfrontend.external_match_lane_info')}</Paragraph>
				</MobileDialog>
			)}
		</>
	);
};

export default LaneInfo;
