// An app from 1.2.0 for the script harnesses: the `picture-share` component as both shells answer it
// (docs/features/mobile-apps/share-studio.md "Messages"). Puts the pictures together from their parts and remembers them.

export function pictureShell({ can = { saves: true, stories: true }, picture = () => 'received', share = ['opened', 'completed'], save = ['saved'], story = ['opened'], tells = true } = {}) {
    const batches = new Map();
    let current = null;
    const shell = {
        // What the page asked for, with the pictures it meant: ['share', [['image/jpeg', 'picture']]]
        asked: [],
        parts: 0,
        // Two batches at once: the real apps refuse both
        mixed: false,
        // The most bytes of base64 in one message
        largest: 0,
        appId: null,
        // Answers after the first one, for a test to give: the share window closed, Photos allowed
        later: [],
        receive({ event, data, callback }) {
            const answer = (reply) => callback?.({ data: reply });

            if (event === 'connect') {
                if (can !== null) {
                    answer(can);
                }

                return;
            }

            if (event === 'picture') {
                const result = picture(data, shell);
                shell.parts += 1;
                shell.largest = Math.max(shell.largest, data.data.length);

                // As PictureInbox: one batch at a time, and parts in their order
                if (data.batch !== current) {
                    if (data.index !== 0 || data.part !== 0) {
                        shell.mixed = true;
                        answer({ result: 'refused' });

                        return;
                    }

                    current = data.batch;
                    batches.clear();
                }

                if (result === 'received') {
                    const pictures = batches.get(data.batch) ?? Array.from({ length: data.count }, () => ({ type: null, bytes: [] }));
                    batches.set(data.batch, pictures);
                    pictures[data.index].type = data.type;
                    pictures[data.index].bytes[data.part] = Buffer.from(data.data, 'base64');
                }

                if (result !== null) {
                    answer({ result });
                }

                return;
            }

            shell.mixed ||= !batches.has(data.batch);
            shell.appId = data.appId ?? shell.appId;
            shell.asked.push([event, (batches.get(data.batch) ?? []).map(({ type, bytes }) => [type, Buffer.concat(bytes).toString('latin1')])]);
            const [first, ...later] = { share, save, story }[event];
            shell.later = later.map((result) => () => answer({ result }));

            if (first !== null) {
                answer(first === 'opened' && event === 'share' ? { result: first, tells } : { result: first });
            }
        },
    };

    return shell;
}
