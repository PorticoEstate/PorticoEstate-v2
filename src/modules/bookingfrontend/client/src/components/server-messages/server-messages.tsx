'use client'
import React, {FC} from 'react';
import {useDeleteServerMessage, useServerMessages} from "@/service/hooks/api-hooks";
import {Alert, Button, Heading, Paragraph} from "@digdir/designsystemet-react";
import {SeverityColors} from "@digdir/designsystemet-react/colors";
import styles from "./server-messages.module.scss";
import {XMarkIcon} from "@navikt/aksel-icons";
import {useTrans} from "@/app/i18n/ClientTranslationProvider";
import {safeHtmlToReact} from "@/utils/safe-html";
interface ServerMessagesProps {
}

const ServerMessages: FC<ServerMessagesProps> = (props) => {
	const {data: messages} = useServerMessages();
	const t = useTrans();
	const deleteMessages = useDeleteServerMessage();
	if(!messages || messages.length === 0) return null;
	return (
		<section className={'py-1'}>
			{messages.map((message) => {
				let color: SeverityColors;
				if(message.type === 'error') {
					color = 'danger';
				} else {
					color = message.type
				}
				return (
					<Alert data-color={color} className={styles.messageCard} key={message.id}>
						<div>
							{message.title && <Heading level={2} data-size='xs' style={{
								marginBottom: 'var(--ds-size-2)'
							}}>
								{t(message.title)}
							</Heading>}
							{/* PHP joins a message's lines with <br/>: only the allow-list of safe-html is kept. The text is whatever
							    message_set was given, so a null or a number is made a string, as innerHTML did, instead of throwing */}
							<Paragraph>{safeHtmlToReact(String(message.text ?? ''))}</Paragraph>
						</div>
						<Button icon data-color='neutral' variant='tertiary' aria-label={t('bookingfrontend.close_message')} onClick={() => {deleteMessages.mutate(message.id)}}>
							<XMarkIcon aria-hidden />
						</Button>

					</Alert>
				)
			})}


		</section>
	);
}

export default ServerMessages
