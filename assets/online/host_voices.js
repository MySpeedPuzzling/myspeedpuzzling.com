/**
 * Which hosts' microphones a page in the hall plays (docs/features/online-competitions/venue-parts.md §3 "Whose microphone is
 * heard") - the one place that decides it. A host's microphone is one of two things, told by the id its page has in the hall:
 *
 * - **call** (`h:{random}call`): push-to-talk from the control room. Always heard, by everybody, whatever the stage does.
 * - **stage** (`h:{random}`): everything else. Heard only while the server's last answer lists it in the stage's `voices`
 *   (a host standing on the Stage) - while somebody solves the page asks for that answer too (lounge_talk_panel.js); the
 *   simple timer only after "Hear the hosts". "Sound off" (hosts_voice.js) silences both kinds. No answer yet = not heard, not even received.
 *
 * The id is our server's, made with the key (LiveVideoIdentity::call()): nobody but a host gets a key with either, and
 * nothing a page says in the room changes it. The control room asks for its key as a call; a page that does not say is the
 * stage - a call nobody hears is repeated, a stranger's talk in the ears of 150 people who solve cannot be taken back.
 *
 * One host in both (stage and control room open at once) is two ids of one person: while the call is open their stage
 * microphone is played at volume 0 - the same voice never twice, and no gap when they let go.
 */

// Never the end of a random id: those are hexadecimal
const CALL = /^(h:[0-9a-z]+)call$/i;

export function isCall(identity) {
    return typeof identity === 'string' && CALL.test(identity);
}

/** The host's own id, whichever of their pages it is: what `people` and the stage know them by - others unchanged */
export function hostPerson(identity) {
    return typeof identity === 'string' ? identity.replace(CALL, '$1') : identity;
}

/** A participant's second screen (`…:screen`) is the same person, a host calling from the control room the same host */
export function withoutDevice(identity) {
    return hostPerson(String(identity).toLowerCase().replace(/:screen$/, ''));
}

/**
 * Whether the server's voices list a participant's identity (`*` or the identity itself) - hosts are played anyway
 */
export function mayBeHeardIn(identity, voices) {
    return typeof identity === 'string' && (voices.includes('*') || voices.includes(identity));
}

const isOpen = (entry) => entry.microphone.isMuted !== true;

/**
 * Whether a stage microphone (not a call) is played: `stage` is either the server's list of the stage's voices (the
 * stage answer's `voices`, venue-parts.md §3 "As built: A - Stage" - the hosts standing on the Stage, never one who only
 * has a page in the hall) or, from a page that has no list (the control room, the hosts' Lounge), true = every host
 */
function stageHeard(identity, stage) {
    return Array.isArray(stage) ? stage.includes(identity) : stage === true;
}

/**
 * @param {object[]} hosts             the hall's moderators (session entries)
 * @param {boolean|string[]} stage     the server's `voices` of the stage (only those), or true / false for every host
 * @returns {Map<object, {silent: boolean}>}  whom the page receives - `silent`: at volume 0
 */
export function hostVoices(hosts, stage) {
    const withVoice = hosts.filter((entry) => entry.microphone);
    const calling = new Set(withVoice.filter((entry) => isCall(entry.identity) && isOpen(entry)).map((entry) => hostPerson(entry.identity)));

    return new Map(withVoice
        .filter((entry) => isCall(entry.identity) || stageHeard(entry.identity, stage))
        .map((entry) => [entry, { silent: !isCall(entry.identity) && calling.has(entry.identity) }]));
}

/** The names of the hosts whose voice this page plays right now, each once */
export function speakingHosts(hosts, stage) {
    const open = [...hostVoices(hosts, stage)].filter(([entry, { silent }]) => isOpen(entry) && !silent);

    return [...new Set(open.map(([entry]) => entry.name || '').filter((name) => name !== ''))];
}
