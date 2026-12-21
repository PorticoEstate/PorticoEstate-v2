import React, {FC} from 'react';
import {useColours} from "@/service/hooks/Colours";
import {resourceColour} from "@/components/building-calendar/modules/colour-circle/resource-colour";
import styles from './colour-circle.module.scss';

interface ColourCircleProps {
    resourceId: number;
    className?: string | undefined
    size?: 'small' | 'medium' | number;
}
const ColourCircle: FC<ColourCircleProps> = (props) => {
    const colours = useColours();
    const colour = resourceColour(props.resourceId, colours);
    return (
        <span
            className={`${styles.resourceColorIndicator} ${typeof props.size === 'string' ? styles[props.size] : ''} ${props.className || ''}`}
            style={{backgroundColor: colour, ...(typeof props.size === "number" ? {width: props.size, height: props.size, minWidth: props.size} : {})}}
        />
    // <span style={{
    //     display: 'inline-block',
    //     width: '0.8rem',
    //     height: '0.8rem',
    //     borderRadius: '50%',
    //     backgroundColor: colour,
    //         marginLeft: '0.5rem',
    //     }}/>
    );
}

export default ColourCircle


