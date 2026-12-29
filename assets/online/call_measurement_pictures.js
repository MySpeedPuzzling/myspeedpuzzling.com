/**
 * Made-up pictures and a made-up voice for the call's measuring page. A picture looks to an encoder like a camera above a
 * puzzle: a still table full of small pieces, and something that moves over it (hands). Never noise that changes from frame
 * to frame - no camera sends that, and no encoder keeps it small.
 */

function drawTable(canvas, seed) {
    const context = canvas.getContext('2d');
    let state = seed * 7919 + 1;
    const random = () => {
        state = (state * 48271) % 2147483647;

        return state / 2147483647;
    };
    const piece = canvas.width / 40;
    context.fillStyle = '#8a7a66';
    context.fillRect(0, 0, canvas.width, canvas.height);

    for (let index = 0; index < 700; index += 1) {
        context.save();
        context.translate(random() * canvas.width, random() * canvas.height);
        context.rotate(random() * Math.PI);
        context.fillStyle = `hsl(${Math.floor(random() * 360)} ${30 + Math.floor(random() * 50)}% ${25 + Math.floor(random() * 50)}%)`;
        context.fillRect(-piece / 2, -piece / 2, piece, piece * 0.8);
        context.fillStyle = 'rgba(255, 255, 255, 0.35)';
        context.fillRect(-piece / 4, -piece / 4, piece / 3, piece / 6);
        context.restore();
    }
}

/**
 * @returns {{track: MediaStreamTrack, stop: () => void, frames: () => number}}
 */
export function madeUpPicture({ width, height, fps, seed }) {
    const table = document.createElement('canvas');
    const canvas = document.createElement('canvas');
    table.width = canvas.width = width;
    table.height = canvas.height = height;
    drawTable(table, seed);
    const context = canvas.getContext('2d');
    let frames = 0;
    // A timer, not animation frames: a browser without a window draws none
    const timer = setInterval(() => {
        const at = performance.now() / 1000 + seed;
        context.drawImage(table, 0, 0);

        for (const side of [-1, 1]) {
            const x = width / 2 + side * width * 0.15 + Math.sin(at * 1.3 + side) * width * 0.15;
            const y = height * 0.6 + Math.cos(at * 1.7 + side) * height * 0.2;
            context.fillStyle = side < 0 ? '#e3b08c' : '#d9a27c';
            context.beginPath();
            context.ellipse(x, y, width * 0.09, height * 0.2, side * 0.4, 0, Math.PI * 2);
            context.fill();
        }

        context.fillStyle = '#fff';
        context.font = `${Math.round(height / 9)}px sans-serif`;
        context.fillText(`${seed}  ${frames}`, width * 0.03, height * 0.13);
        frames += 1;
    }, 1000 / fps);
    const [track] = canvas.captureStream(fps).getVideoTracks();

    return {
        track,
        frames: () => frames,
        stop: () => {
            clearInterval(timer);
            track.stop();
        },
    };
}

/**
 * Something with the rhythm of speech: syllables about four a second, a breath every few seconds
 */
export function madeUpVoice(audioContext) {
    const out = audioContext.createMediaStreamDestination();
    const source = audioContext.createOscillator();
    const formant = audioContext.createBiquadFilter();
    const loudness = audioContext.createGain();
    source.type = 'sawtooth';
    source.frequency.value = 130;
    formant.type = 'bandpass';
    formant.frequency.value = 700;
    formant.Q.value = 1.5;
    loudness.gain.value = 0;
    source.connect(formant).connect(loudness).connect(out);
    source.start();
    let syllable = 0;
    const timer = setInterval(() => {
        syllable += 1;
        const breathes = syllable % 20 > 15;
        loudness.gain.setTargetAtTime(breathes ? 0 : 0.9, audioContext.currentTime, 0.03);
        loudness.gain.setTargetAtTime(0.05, audioContext.currentTime + 0.14, 0.04);
        source.frequency.setTargetAtTime(110 + ((syllable * 37) % 60), audioContext.currentTime, 0.05);
    }, 240);
    const [track] = out.stream.getAudioTracks();

    return {
        track,
        stop: () => {
            clearInterval(timer);
            source.stop();
            track.stop();
        },
    };
}
