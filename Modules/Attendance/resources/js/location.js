import { positionFix } from './lib';

/** Where the phone is now, as the API wants it; null when the person said no or it cannot tell in time. */
export function findPosition(timeout = 20000) {
    return new Promise((resolve) => {
        if (!globalThis.navigator?.geolocation) {
            resolve(null);
            return;
        }
        navigator.geolocation.getCurrentPosition(
            (position) => resolve(positionFix(position.coords)),
            () => resolve(null),
            { enableHighAccuracy: true, timeout, maximumAge: 0 },
        );
    });
}
