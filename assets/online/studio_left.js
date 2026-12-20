/**
 * "Leave the studio" the server has not heard of yet, kept on the device: a reload or another page must not lose it - the
 * hosts would see somebody on air who left (compete_video_page.js tellLeft(); venue-parts.md §3 "As built"). By the link's
 * participant, only the invitations' ids: each request ends its own invitation, never a newer one (LeaveStudio).
 */

export const STORAGE_PREFIX = 'msp-compete-studio-left:';
// One is open at a time - the rest only bounds a storage nobody empties
export const KEPT = 5;

/** @returns {string[]} the newest last */
export function storedLeft(storage, participantId) {
    if (typeof participantId !== 'string' || participantId === '') {
        return [];
    }

    try {
        const ids = JSON.parse(storage?.getItem(STORAGE_PREFIX + participantId) ?? '[]');

        return Array.isArray(ids) ? ids.filter((id) => typeof id === 'string' && id !== '').slice(-KEPT) : [];
    } catch (e) {
        return [];
    }
}

export function keepLeft(storage, participantId, inviteId) {
    write(storage, participantId, [...storedLeft(storage, participantId).filter((id) => id !== inviteId), inviteId]);
}

export function forgetLeft(storage, participantId, inviteId) {
    const ids = storedLeft(storage, participantId);

    if (ids.includes(inviteId)) {
        write(storage, participantId, ids.filter((id) => id !== inviteId));
    }
}

function write(storage, participantId, ids) {
    if (typeof participantId !== 'string' || participantId === '') {
        return;
    }

    try {
        if (ids.length === 0) {
            storage?.removeItem(STORAGE_PREFIX + participantId);
        } else {
            storage?.setItem(STORAGE_PREFIX + participantId, JSON.stringify(ids.slice(-KEPT)));
        }
    } catch (e) {
        // Told by this page only, as long as it is open
    }
}
