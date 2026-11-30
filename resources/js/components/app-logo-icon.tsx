import type { SVGAttributes } from 'react';

/**
 * The onse mark: a ring (the holding) with a node orbiting it (an entity).
 * Drawn with currentColor so it follows the surrounding text color.
 */
export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg
            viewBox="0 0 32 32"
            xmlns="http://www.w3.org/2000/svg"
            aria-hidden="true"
            {...props}
        >
            <path
                fillRule="evenodd"
                d="M14 6.5a11.5 11.5 0 1 0 0 23a11.5 11.5 0 1 0 0-23Zm0 5a6.5 6.5 0 1 1 0 13a6.5 6.5 0 1 1 0-13Z"
            />
            <circle cx="25.5" cy="6.5" r="4.5" />
        </svg>
    );
}
