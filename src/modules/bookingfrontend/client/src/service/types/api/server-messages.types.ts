export interface IServerMessage {
	type: "error" | 'success';
	text: string;
	title?: string;
	translatable?: boolean;
	/** Values for a translatable text's {{placeholders}} */
	params?: Record<string, string>;
	class: string; // unused in new impl
	id: string;
}