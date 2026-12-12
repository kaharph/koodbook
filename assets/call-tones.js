/* Call sounds for the call cards.
 *
 * Both tones are made in the browser with the Web Audio API, so the site ships
 * no audio files. ring() is the tone for a call that comes in, dial() is the
 * ringback a caller hears while the other person's phone rings, and stop()
 * ends either one. Asking for the same tone twice changes nothing, so two
 * parts of a page can ask without a second pattern.
 *
 * A browser starts audio only after the person used the page once. Until then
 * the context stays suspended and the tone is silent; the next click resumes
 * it, and a later call rings as usual.
 */
(function () {
  'use strict';

  const RING_CYCLE = 3000; // ms from the start of one ring to the next
  const DIAL_CYCLE = 3000; // ms from the start of one ringback to the next
  const MAX_VOICES = 16;   // hard stop for a pattern that was never cleared

  let ctx = null;
  let mode = '';
  let timer = null;
  let voices = [];

  function audio() {
    if (!ctx) {
      const Ctor = window.AudioContext || window.webkitAudioContext;
      if (!Ctor) return null;
      try {
        ctx = new Ctor();
      } catch {
        return null;
      }
    }
    if (ctx.state === 'suspended') {
      ctx.resume().catch(() => { /* the next click resumes it */ });
    }
    return ctx;
  }

  // One soft tone, or a chord when freqs has more than one entry.
  // when is seconds from now: the pattern uses it for the pauses.
  function tone(freqs, seconds, when, volume) {
    const c = audio();
    if (!c || voices.length >= MAX_VOICES) return;
    const at = c.currentTime + when;
    const gain = c.createGain();
    gain.gain.setValueAtTime(0, at);
    gain.gain.linearRampToValueAtTime(volume, at + 0.015);
    gain.gain.setValueAtTime(volume, at + Math.max(0.05, seconds - 0.06));
    gain.gain.linearRampToValueAtTime(0, at + seconds);
    gain.connect(c.destination);
    freqs.forEach((freq) => {
      const osc = c.createOscillator();
      osc.type = 'sine';
      osc.frequency.setValueAtTime(freq, at);
      osc.connect(gain);
      osc.start(at);
      osc.stop(at + seconds + 0.02);
      voices.push(osc);
      osc.addEventListener('ended', () => {
        voices = voices.filter((voice) => voice !== osc);
      });
    });
  }

  function start(name, play, cycle) {
    if (mode === name) return;
    stop();
    mode = name;
    const run = () => {
      if (mode !== name) return;
      play();
    };
    run();
    timer = setInterval(run, cycle);
  }

  function stop() {
    mode = '';
    if (timer) {
      clearInterval(timer);
      timer = null;
    }
    voices.forEach((voice) => {
      try {
        voice.stop();
      } catch { /* already stopped */ }
    });
    voices = [];
  }

  window.KoodbookCallTones = {
    // A call comes in: two short chimes, then a pause, as a phone rings.
    ring() {
      start('ring', () => {
        tone([440, 554], 0.3, 0, 0.09);
        tone([440, 554], 0.3, 0.4, 0.09);
      }, RING_CYCLE);
    },
    // A call goes out: the single long ringback tone the caller waits on.
    dial() {
      start('dial', () => {
        tone([420], 1, 0, 0.06);
      }, DIAL_CYCLE);
    },
    stop,
  };
})();
