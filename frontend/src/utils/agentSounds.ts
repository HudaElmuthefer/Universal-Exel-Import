// Procedural sound effects for the Living Agent, generated entirely with the
// Web Audio API -- no audio files, no new libraries. The sounds are soft
// "glass chime" notes (a sine fundamental plus a quiet overtone, low-passed
// and followed by a faint echo) in the style of professional app
// notifications. Every sound stays under MAX_GAIN and lasts well under a
// second so none of them are jarring.

const MAX_GAIN = 0.15;
const STORAGE_KEY = "agentSoundsEnabled";

let audioContext: AudioContext | null = null;
let unlocked = false;

function prefersReducedMotion(): boolean {
  try {
    return window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  } catch {
    return false;
  }
}

export function isSoundEnabled(): boolean {
  try {
    const stored = localStorage.getItem(STORAGE_KEY);
    return stored === null ? true : stored === "1"; // on by default
  } catch {
    return true;
  }
}

export function setSoundEnabled(enabled: boolean): void {
  try {
    localStorage.setItem(STORAGE_KEY, enabled ? "1" : "0");
  } catch {
    // Storage unavailable -- the in-memory preference for this tab is lost
    // on reload, which is an acceptable degradation.
  }
}

/**
 * Must be called from inside a real user-gesture handler (click/keydown) so
 * the browser's autoplay policy allows audio afterwards. Safe to call many
 * times; only does real work once.
 */
export function unlockAudio(): void {
  if (unlocked) return;
  try {
    audioContext ??= new AudioContext();
    if (audioContext.state === "suspended") {
      void audioContext.resume().catch(() => {});
    }
    unlocked = true;
  } catch {
    // Web Audio unavailable in this environment -- sounds will no-op.
  }
}

function volumeScale(): number {
  if (!isSoundEnabled()) return 0;
  if (prefersReducedMotion()) return 0; // user asked for reduced stimulation -- disable entirely
  return 1;
}

interface NoteOptions {
  startTime: number;
  duration: number;
  freq: number;
  peakGain: number;
  type?: OscillatorType;
}

/** One soft chime note: fundamental + quiet 2x overtone, low-passed, with a faint echo. */
function note(ctx: AudioContext, opts: NoteOptions): void {
  const { startTime, duration, freq, peakGain, type = "sine" } = opts;

  const filter = ctx.createBiquadFilter();
  filter.type = "lowpass";
  filter.frequency.value = 3200;

  const gain = ctx.createGain();
  gain.gain.setValueAtTime(0.0001, startTime);
  gain.gain.linearRampToValueAtTime(Math.max(0.0001, peakGain), startTime + 0.012);
  gain.gain.exponentialRampToValueAtTime(0.0001, startTime + duration);

  const echo = ctx.createDelay(0.5);
  echo.delayTime.value = 0.11;
  const echoGain = ctx.createGain();
  echoGain.gain.value = 0.22;

  filter.connect(gain);
  gain.connect(ctx.destination);
  gain.connect(echo);
  echo.connect(echoGain);
  echoGain.connect(ctx.destination);

  const partials: Array<[number, number]> = [
    [1, 1],
    [2, 0.18],
  ];
  for (const [ratio, level] of partials) {
    const osc = ctx.createOscillator();
    const partialGain = ctx.createGain();
    osc.type = type;
    osc.frequency.value = freq * ratio;
    partialGain.gain.value = level;
    osc.connect(partialGain);
    partialGain.connect(filter);
    osc.start(startTime);
    osc.stop(startTime + duration + 0.05);
  }
}

function safePlay(play: (ctx: AudioContext, scale: number) => void): void {
  try {
    const ctx = audioContext;
    const scale = volumeScale();
    if (!ctx || scale <= 0) return;
    if (ctx.state === "suspended") {
      void ctx.resume().catch(() => {});
    }
    play(ctx, scale);
  } catch {
    // Fail silently -- sound is a nice-to-have, never a hard requirement.
  }
}

/** A file is hovering over the page: a soft rising two-note cue. */
export function playAware(): void {
  safePlay((ctx, scale) => {
    const now = ctx.currentTime;
    note(ctx, { startTime: now, duration: 0.22, freq: 659.25, peakGain: MAX_GAIN * 0.6 * scale });
    note(ctx, { startTime: now + 0.09, duration: 0.28, freq: 880, peakGain: MAX_GAIN * 0.6 * scale });
  });
}

/** File accepted: a short, confident two-note "received" cue. */
export function playGulp(): void {
  safePlay((ctx, scale) => {
    const now = ctx.currentTime;
    note(ctx, { startTime: now, duration: 0.2, freq: 523.25, peakGain: MAX_GAIN * 0.8 * scale });
    note(ctx, { startTime: now + 0.08, duration: 0.3, freq: 783.99, peakGain: MAX_GAIN * 0.8 * scale });
  });
}

/** Quiet stepped ticks while a file is being analyzed. */
export function playThinking(): void {
  safePlay((ctx, scale) => {
    const now = ctx.currentTime;
    [587.33, 659.25, 739.99].forEach((freq, i) => {
      note(ctx, { startTime: now + i * 0.15, duration: 0.12, freq, peakGain: MAX_GAIN * 0.35 * scale });
    });
  });
}

/** Analysis complete: a gentle ascending major arpeggio. */
export function playSuccess(): void {
  safePlay((ctx, scale) => {
    const now = ctx.currentTime;
    [523.25, 659.25, 783.99, 1046.5].forEach((freq, i) => {
      note(ctx, { startTime: now + i * 0.07, duration: 0.3, freq, peakGain: MAX_GAIN * 0.6 * scale });
    });
  });
}

/** File rejected: two soft descending low notes. */
export function playError(): void {
  safePlay((ctx, scale) => {
    const now = ctx.currentTime;
    note(ctx, { startTime: now, duration: 0.2, freq: 329.63, peakGain: MAX_GAIN * 0.7 * scale, type: "triangle" });
    note(ctx, { startTime: now + 0.13, duration: 0.28, freq: 261.63, peakGain: MAX_GAIN * 0.7 * scale, type: "triangle" });
  });
}
