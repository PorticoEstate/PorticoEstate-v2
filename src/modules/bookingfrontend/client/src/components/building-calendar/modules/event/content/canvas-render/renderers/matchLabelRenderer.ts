import { CanvasComponentRenderer, CanvasDrawContext, ComponentRenderResult } from "../types";
import { drawTruncatedText, drawDebugOutline } from "../utils";

/**
 * The source label of a Banedagboka match (part of GH issue 1583), e.g. «Kamp (Banedagboka)».
 *
 * It fills the organizer's slot (see eventTypeComponents.ts) and has the organizer's geometry: one line of at most
 * 24px, the full width, truncated with an ellipsis. The text is drawn in the Digdir subtle text colour.
 */
export const matchLabelRenderer: CanvasComponentRenderer = {
  name: 'matchLabel',
  hasContent: (props) => !!props?.text,
  render: (
    context: CanvasDrawContext,
    props: {
      text?: string,
      maxHeight?: number // Optional max height constraint
    } | undefined,
    x: number,
    y: number,
    availableWidth: number,
    availableHeight: number
  ): ComponentRenderResult => {
    const { ctx } = context;
    const text = props?.text;
    const maxHeight = props?.maxHeight;

    if (!text) {
      return { usedWidth: 0, usedHeight: 0, xAdvance: 0, yAdvance: 0 };
    }

    const defaultHeight = 24;
    const effectiveMaxHeight = maxHeight ? Math.min(availableHeight, maxHeight) : availableHeight;
    const componentHeight = Math.min(effectiveMaxHeight, defaultHeight);
    const textY = Math.round(y + Math.floor(componentHeight / 2));

    ctx.save();
    ctx.font = `12px 'Roboto', sans-serif`;
    const subtle = getComputedStyle(ctx.canvas).getPropertyValue('--ds-color-neutral-text-subtle').trim();
    if (subtle) {
      ctx.fillStyle = subtle;
    }
    drawTruncatedText(ctx, text, x, textY, availableWidth);
    ctx.restore();

    drawDebugOutline(ctx, 'MatchLabel', x, y, availableWidth, componentHeight);

    return {
      usedWidth: availableWidth,
      usedHeight: componentHeight,
      xAdvance: 0,
      yAdvance: componentHeight
    };
  }
};
