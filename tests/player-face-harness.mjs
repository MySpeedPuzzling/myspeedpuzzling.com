// The round face of a picker (assets/player_face.js) for each kind of person. Prints {scenario: "ok" | error}.
import assert from 'node:assert/strict';

const { playerFaceHtml } = await import('../assets/player_face.js');
const PERSON = { id: '018d0000-0000-0000-0000-00000000000b', code: 'EMMA', label: 'Émma <b>', country: 'JP', avatar: null };

const scenarios = {
    'the photo first'() {
        const face = playerFaceHtml({ ...PERSON, avatar: '/a.jpg?x="&y' }, 'copuzzler-avatar--line');
        assert.match(face, /^<img class="copuzzler-avatar copuzzler-avatar--line" src="\/a\.jpg\?x=&quot;&amp;y"/);
        assert.doesNotMatch(face, /fi-/);
    },
    'without a photo the flag, without a country the letter in the colour of the player'() {
        assert.match(playerFaceHtml(PERSON), /class="fi fis fi-jp"/);
        assert.match(playerFaceHtml({ ...PERSON, country: null }), /copuzzler-avatar--letter lb-tint-b"[^>]*>É</);
        assert.match(playerFaceHtml({ ...PERSON, country: null, label: '#emma' }), />E</);
        assert.match(playerFaceHtml({ ...PERSON, country: null, label: '<b>' }), />&lt;</);
    },
    'a private player is a hat and glasses and nothing more, on a page that brings no drawing yet a grey figure'() {
        const person = { ...PERSON, hidden: true, avatar: '/a.jpg' };
        assert.match(playerFaceHtml(person), /^<span class="copuzzler-avatar copuzzler-avatar--icon" aria-hidden="true"><i class="bi bi-person-circle"><\/i><\/span>$/);
        const asked = [];
        globalThis.document = { querySelector: (selector) => { asked.push(selector); return { innerHTML: '<i class="bi">HAT</i>' }; } };
        assert.equal(playerFaceHtml(person), '<span class="copuzzler-avatar copuzzler-avatar--icon" aria-hidden="true"><i class="bi">HAT</i></span>');
        playerFaceHtml(person, '', true);
        assert.deepEqual(asked, ['template[data-own-icon="privatesmall"]', 'template[data-own-icon="private"]']);
        delete globalThis.document;
    },
    'a name without an account: a grey figure, nothing more'() {
        for (const person of [{ ...PERSON, guest: true }, { label: 'Kim' }]) {
            assert.match(playerFaceHtml(person), /^<span class="copuzzler-avatar copuzzler-avatar--icon" aria-hidden="true"><i class="bi bi-person"><\/i><\/span>$/);
        }
    },
};

const said = {};
for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        scenario();
        said[name] = 'ok';
    } catch (error) {
        said[name] = String(error.stack ?? error);
    }
}
process.stdout.write(JSON.stringify(said));
