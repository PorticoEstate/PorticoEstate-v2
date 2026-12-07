import { useEffect, RefObject } from 'react';
import { Dimensions, CanvasDrawContext, CanvasEvent } from './types';
import { formatEventTime } from "@/service/util";
import { FCEventContentArg } from "@/components/building-calendar/building-calendar.types";
import { determineLayoutType, setupCanvas, drawDebugOutline, DEBUG_CANVAS_DIMENSIONS, DEBUG_CANVAS_VISUAL } from './utils';
import { LayoutSlot, layoutSlotsForEvent } from './eventTypeComponents';
import { CIRCLE_RADIUS, resourceCirclesWidth } from './resourceCircleMetrics';
import { fittedRowHeights } from './rowFit';
import {
  componentRegistry, // New component registry
  registerAllComponents // Function to register all components
} from './renderers';

// Register all components
registerAllComponents();

interface UseCanvasRenderParams {
  canvasRef: RefObject<HTMLCanvasElement>;
  containerRef: RefObject<HTMLDivElement>;
  eventInfo: FCEventContentArg<CanvasEvent>;
  dimensions: Dimensions;
  fontLoaded: boolean;
  colours: string[];
  tInstance?: (key: string, options?: any) => string; // Translation instance
}

/**
 * Hook to handle all canvas rendering logic
 */
export function useCanvasRender({
  canvasRef,
  containerRef,
  eventInfo,
  dimensions,
  fontLoaded,
  colours,
  tInstance
}: UseCanvasRenderParams): void {
  // Draw the event content on canvas whenever dimensions change or font loads
  useEffect(() => {
    if (!canvasRef.current || !dimensions.width || !dimensions.height || !fontLoaded) return;

    const canvas = canvasRef.current;
    const ctx = canvas.getContext('2d', { alpha: true });
    if (!ctx) return;

    // Get container dimensions
    const containerRect = containerRef.current?.getBoundingClientRect();

    // Get actual container dimensions
    const containerWidth = Math.round(containerRect?.width || dimensions.width);
    const containerHeight = Math.round(containerRect?.height || dimensions.height);

    // Get device pixel ratio for high DPI displays
    const devicePixelRatio = window.devicePixelRatio || 1;

    // Setup canvas with proper dimensions
    const actualDimensions = setupCanvas(canvas, containerWidth, containerHeight, devicePixelRatio);

    if (DEBUG_CANVAS_DIMENSIONS) {
      console.log(`Canvas render triggered:`, {
        eventTitle: eventInfo.event.title,
        eventId: eventInfo.event.id,
        containerSize: { width: containerWidth, height: containerHeight },
        actualDimensions,
        devicePixelRatio
      });
    }

    // Scale for high DPI displays
    ctx.scale(devicePixelRatio, devicePixelRatio);

    // Enable font smoothing
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';

    // Clear canvas
    ctx.clearRect(0, 0, actualDimensions.width, actualDimensions.height);

    // Determine layout based on container height
    const { layoutType, components: layoutSlotNames, layoutConfig } = determineLayoutType(actualDimensions.height);

    // The rule's slots, each with the component that fills it for this event type (see eventTypeComponents.ts)
    const slots = layoutSlotsForEvent(layoutSlotNames, eventInfo.event.extendedProps.type, layoutType);
    const components = slots.map(slot => slot.component);

    // Get event data
    const eventData = eventInfo.event.extendedProps.source;
    const timeText = formatEventTime(eventInfo.event);

    // Set text styling
    ctx.font = `12px 'Roboto', sans-serif`;
    ctx.fillStyle = '#000';
    ctx.textBaseline = 'middle';

    // Create drawing context
    const drawContext: CanvasDrawContext = {
      ctx,
      dimensions: actualDimensions,
      colours,
      layoutType,
      layoutComponents: components,
      layoutConfig, // Pass the full layout configuration
      devicePixelRatio,
      event: eventInfo.event, // Pass the full event
      tInstance // Pass the translation instance
    };

    if (DEBUG_CANVAS_DIMENSIONS) {
      console.log(`Canvas rendering components for event "${eventInfo.event.title}"`, {
        eventId: eventInfo.event.id,
        enabledComponents: components,
        layout: layoutType,
        actualDimensions,
        hasResources: !!eventInfo.event.extendedProps.source.resources?.length
      });
    }

    // --- NEW DYNAMIC RENDERING SYSTEM ---

    // Position trackers
    let currentX = 0;
    let currentY = 0;

    // Prepare component props
    const componentProps = {
      time: { timeText },
      title: {
        title: eventInfo.event.title,
        displayTime: timeText,
        // Used only in a horizontal layout, where the resource circles follow the title on its line
        circlesWidth: resourceCirclesWidth(eventInfo.event.extendedProps.source.resources?.length ?? 0)
      },
      organizer: { eventData },
      resourceCircles: {
        resources: eventInfo.event.extendedProps.source.resources,
        timeText,
        title: eventInfo.event.title,
        maxHeight: 24 // Add consistent maxHeight to match text components
      },
      resourceList: {
        resources: eventInfo.event.extendedProps.source.resources
      },
      customBadge: {
        text: 'NEW',
        backgroundColor: '#4a86e8',
        color: '#ffffff'
      },
      matchLabel: {
        text: eventInfo.event.extendedProps.type === 'external_match' && tInstance
          ? tInstance('bookingfrontend.external_match_label')
          : ''
      }
    };

    // A component's props, with the custom props the layout config gives its slot
    const layoutPropsFor = ({ slot, component }: LayoutSlot) => {
      const props = (componentProps as any)[component];
      const fromLayout = layoutConfig.componentProps?.[slot];
      return props && fromLayout ? { ...props, ...fromLayout } : props;
    };

    // The rows are fitted into the tile so that none is drawn past its bottom (rowFit.ts); undefined keeps the
    // layout's row heights, as whenever they fit. A component with nothing to draw takes no row.
    const rowHeights = fittedRowHeights({
      components,
      drawn: slots.map(slot => componentRegistry.get(slot.component)?.hasContent?.(layoutPropsFor(slot)) ?? true),
      horizontal: layoutConfig.horizontalRendering === true,
      height: actualDimensions.height,
      resourceCount: eventInfo.event.extendedProps.source.resources?.length ?? 0,
      circleDiameter: CIRCLE_RADIUS * 2
    });

    // A component's props, with its row's fitted height
    const propsFor = (slot: LayoutSlot, index: number) => {
      const merged = layoutPropsFor(slot);
      const rowHeight = rowHeights?.[index];
      if (rowHeight === undefined || !merged) {
        return merged;
      }
      return { ...merged, maxHeight: Math.min(merged.maxHeight ?? rowHeight, rowHeight) };
    };

    // Process components in order
    for (let i = 0; i < slots.length; i++) {
      const componentName = slots[i].component;
      const component = componentRegistry.get(componentName);

      if (!component) {
        if (DEBUG_CANVAS_DIMENSIONS) {
          console.warn(`Component "${componentName}" not found in registry`);
        }
        continue;
      }

      // Check if we're in horizontal rendering mode
      const isHorizontalRendering = layoutConfig.horizontalRendering === true;

      // Calculate available space
      const availableWidth = actualDimensions.width - currentX;
      const availableHeight = actualDimensions.height - currentY;

      // On a horizontal line, a component with no room left is not drawn
      if (isHorizontalRendering && availableWidth <= 0) {
        continue;
      }

      if (DEBUG_CANVAS_DIMENSIONS) {
        console.log(`Rendering component ${componentName}`, {
          currentX,
          currentY,
          availableWidth,
          availableHeight,
          horizontalRendering: isHorizontalRendering,
          componentProps: propsFor(slots[i], i)
        });
      }

      // Render the component
      const result = component.render(
        drawContext,
        propsFor(slots[i], i),
        currentX,
        currentY,
        availableWidth,
        availableHeight
      );

      // Update position based on render result and rendering mode
      if (isHorizontalRendering) {
        // In horizontal mode, advance X position
        currentX += result.xAdvance;
      } else {
        // In vertical mode, reset X and advance Y
        currentX = 0;
        currentY += result.yAdvance;
      }

      if (DEBUG_CANVAS_DIMENSIONS) {
        console.log(`Component ${componentName} rendered`, {
          usedWidth: result.usedWidth,
          usedHeight: result.usedHeight,
          xAdvance: result.xAdvance,
          yAdvance: result.yAdvance,
          newX: currentX,
          newY: currentY
        });
      }
    }

    // --- END NEW RENDERING SYSTEM ---

    // Draw overall canvas debug outline
    if (DEBUG_CANVAS_VISUAL) {
      drawDebugOutline(
        ctx,
        `${layoutType} (${actualDimensions.width}x${actualDimensions.height})`,
        0,
        0,
        actualDimensions.width,
        actualDimensions.height
      );
    }

  }, [canvasRef, containerRef, eventInfo, colours, fontLoaded, dimensions.width, dimensions.height, tInstance]);
}