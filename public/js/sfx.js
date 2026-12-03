// Coin sounds synthesized with Web Audio: no audio files to load.
// Browsers start an AudioContext suspended until a user gesture: call unlock() from a click handler.
let ctx;
const ac = () => (ctx ??= new AudioContext());
export const unlock = () => ac().resume();
export const state = () => ctx?.state ?? 'none';
// any click/key on the page unlocks audio, so a result that arrives later (e.g. after a reload while waiting) can play
for (const ev of ['pointerdown', 'keydown']) addEventListener(ev, unlock, { capture: true });

/** Play sfx[name] once the context runs; skipped (not queued) if the browser still blocks audio, so it never plays late. */
export async function play(name) {
    const c = ac();
    if (c.state !== 'running') await Promise.race([c.resume(), new Promise((r) => setTimeout(r, 300))]);
    if (c.state === 'running') sfx[name]();
    else console.warn('[ergoflip] audio blocked until you click the page');
}

function tone(freq, at, dur, { type = 'sine', gain = 0.2, to } = {}) {
    const c = ac(), o = c.createOscillator(), g = c.createGain(), t = c.currentTime + at;
    o.type = type;
    o.frequency.setValueAtTime(freq, t);
    if (to) o.frequency.exponentialRampToValueAtTime(to, t + dur);
    g.gain.setValueAtTime(gain, t);
    g.gain.exponentialRampToValueAtTime(0.0001, t + dur);
    o.connect(g).connect(c.destination);
    o.start(t);
    o.stop(t + dur);
}

// metal "ting": a few inharmonic partials that die out fast, like a struck coin
const ting = (at, base, gain) => [1, 2.76, 5.4].forEach((m, i) => tone(base * m, at, 0.6 / (i + 1), { gain: gain / (i + 1) }));

export const sfx = {
    // thumb flick + the coin whirring up
    toss() {
        ting(0, 2200, 0.15);
        for (let i = 1; i <= 8; i++) tone(420 + i * 70, i * 0.06, 0.05, { type: 'triangle', gain: 0.04 });
    },
    // coin hits the table and bounces twice
    land() {
        ting(0, 1800, 0.2);
        ting(0.13, 1850, 0.08);
        ting(0.22, 1900, 0.035);
    },
    win() {
        [523, 659, 784, 1047].forEach((f, i) => tone(f, 0.35 + i * 0.1, 0.35, { type: 'triangle', gain: 0.15 }));
    },
    // prize collected: coins dropping into a pile, each a little higher
    claim() {
        [0, 0.09, 0.17, 0.24, 0.3].forEach((at, i) => ting(at, 1900 + i * 160, 0.16 - i * 0.02));
        [784, 1047, 1319].forEach((f, i) => tone(f, 0.38 + i * 0.08, 0.3, { type: 'triangle', gain: 0.1 }));
    },
    lose() {
        tone(392, 0.35, 0.3, { type: 'sawtooth', gain: 0.05 });
        tone(330, 0.62, 0.55, { type: 'sawtooth', gain: 0.05, to: 247 });
    },
};
