/** A browser position as the API wants it: whole millionths of a degree and metres. */
export function positionFix(coords) {
    return {
        latitude_micro: Math.round(coords.latitude * 1000000),
        longitude_micro: Math.round(coords.longitude * 1000000),
        accuracy_m: Math.max(0, Math.round(coords.accuracy ?? 0)),
    };
}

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
