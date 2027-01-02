/*
 * Is the player's live stream open at this moment. The stream itself is mercure_hub_controller.js, which brings Turbo's streams with it: a
 * script that only wants to know asks here. Without a stream on the page: no
 */
let answer = () => false;

export function answeredBy(isOpen) {
    answer = isOpen;
}

export function isLive() {
    return answer();
}
