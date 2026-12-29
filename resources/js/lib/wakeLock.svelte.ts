/**
 * Keeps the screen on while the page that calls it is open. Call it as a marking page initialises.
 *
 * The browser drops the lock whenever the page is hidden (another app, the phone locked by hand), so
 * it's asked for again on return. It can also refuse: iOS wants a tap first on a freshly loaded page,
 * and phones say no on low battery. So any tap without a lock tries again, and if it never works the
 * screen just turns off as normal.
 */
export function keepScreenAwake() {
    $effect(() => {
        // older browsers, and plain http
        if (!("wakeLock" in navigator)) return;

        let lock: WakeLockSentinel | null = null;
        let asking = false;
        let left = false;

        async function ask() {
            if (asking || left || document.hidden || (lock && !lock.released)) return;

            asking = true;
            try {
                lock = await navigator.wakeLock.request("screen");
                // the page was left while the browser was deciding
                if (left) await lock.release();
            } catch {
                // refused: the next tap or return to the page tries again
            } finally {
                asking = false;
            }
        }

        ask();
        document.addEventListener("visibilitychange", ask);
        document.addEventListener("click", ask, true);

        return () => {
            left = true;
            document.removeEventListener("visibilitychange", ask);
            document.removeEventListener("click", ask, true);
            lock?.release().catch(() => {});
        };
    });
}
