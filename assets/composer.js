// Koodbook chat composer: staged photos/files above the field, and a recording
// bar that replaces the field while the microphone is live. Uploads still go
// through the normal multipart form post, so the page works without this script.
(function () {
  const MAX_FILES = 6;
  const MAX_BYTES = 25 * 1024 * 1024;
  const MAX_SECONDS = 120;
  const PREFERRED_TYPES = [
    'audio/webm;codecs=opus',
    'audio/webm',
    'audio/ogg;codecs=opus',
    'audio/mp4',
  ];

  function formatSize(bytes) {
    if (!bytes) return '';
    const units = ['B', 'KB', 'MB', 'GB'];
    let value = bytes;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
      value /= 1024;
      unit += 1;
    }
    return (unit === 0 || value >= 10 ? Math.round(value) : value.toFixed(1)) + ' ' + units[unit];
  }

  function pickMimeType() {
    if (typeof MediaRecorder === 'undefined' || typeof MediaRecorder.isTypeSupported !== 'function') return '';
    return PREFERRED_TYPES.find((type) => MediaRecorder.isTypeSupported(type)) || '';
  }

  function extensionFor(type) {
    if (type.indexOf('mp4') !== -1) return 'm4a';
    if (type.indexOf('ogg') !== -1) return 'ogg';
    return 'webm';
  }

  function microphoneError(error) {
    const name = error && error.name;
    if (name === 'NotAllowedError' || name === 'SecurityError') {
      return 'Microphone access is blocked. Allow the microphone for this site in your browser settings, then try again.';
    }
    if (name === 'NotFoundError' || name === 'OverconstrainedError') {
      return 'No microphone was found on this device.';
    }
    if (name === 'NotReadableError') {
      return 'The microphone is already in use by another app.';
    }
    return 'The microphone could not be started.';
  }

  function enhance(form) {
    if (!form) return;
    const fileInput = form.querySelector('input[type="file"][name="attachments[]"], input[type="file"][name="attachment"]');
    const kindInput = form.querySelector('[data-attachment-kind]');
    const stage = form.querySelector('[data-composer-stage]');
    const listEl = form.querySelector('[data-composer-files]');
    const addMore = form.querySelector('.composer-add');
    const attachControl = form.querySelector('.message-attach');
    const inputRow = form.querySelector('[data-composer-input]');
    const recordingBar = form.querySelector('[data-composer-recording]');
    const timeEl = form.querySelector('[data-record-time]');
    const recordButton = form.querySelector('[data-voice-record]');
    const stopButton = form.querySelector('[data-record-stop]');
    const recordSend = form.querySelector('[data-record-send]');
    const recordCancel = form.querySelector('[data-record-cancel]');
    const statusEl = form.querySelector('[data-voice-status]');
    if (!fileInput) return;

    const baseAttachTitle = attachControl ? attachControl.title : '';
    let staged = [];          // File objects currently in the form input
    let previewUrls = new Map(); // File => object URL, revoked when the file leaves
    let recorder = null;
    let stream = null;
    let chunks = [];
    let timer = null;
    let seconds = 0;
    let sendWhenStopped = false; // the recording bar's send was pressed
    let discardRecording = false; // the x was pressed: keep nothing
    let starting = false;        // getUserMedia is still pending

    function say(text) {
      if (!statusEl) return;
      statusEl.textContent = text || '';
      statusEl.hidden = !text;
    }

    /* ---------- staged files ---------- */

    function urlFor(file) {
      let url = previewUrls.get(file);
      if (!url) {
        url = URL.createObjectURL(file);
        previewUrls.set(file, url);
      }
      return url;
    }

    function forget(file) {
      const url = previewUrls.get(file);
      if (url) URL.revokeObjectURL(url);
      previewUrls.delete(file);
    }

    function syncInput() {
      const transfer = new DataTransfer();
      staged.forEach((file) => transfer.items.add(file));
      fileInput.files = transfer.files;
    }

    function removeAt(index) {
      const [file] = staged.splice(index, 1);
      if (file) forget(file);
      // Removing the last file leaves a plain composer again.
      if (!staged.length) {
        if (kindInput) kindInput.value = '';
        say('');
      }
      syncInput();
      render();
    }

    function itemFor(file, index) {
      const item = document.createElement('div');
      item.className = 'composer-file';

      const type = file.type || '';
      let media;
      if (type.indexOf('image/') === 0) {
        media = document.createElement('img');
        media.className = 'composer-file-thumb';
        media.alt = file.name;
        media.src = urlFor(file);
      } else if (type.indexOf('audio/') === 0) {
        media = document.createElement('audio');
        media.className = 'composer-file-audio';
        media.controls = true;
        media.preload = 'metadata';
        media.src = urlFor(file);
      } else if (type.indexOf('video/') === 0) {
        media = document.createElement('video');
        media.className = 'composer-file-thumb';
        media.muted = true;
        media.preload = 'metadata';
        media.src = urlFor(file);
      } else {
        media = document.createElement('span');
        media.className = 'composer-file-badge';
        const dot = file.name.lastIndexOf('.');
        media.textContent = (dot > 0 ? file.name.slice(dot + 1) : 'file').toUpperCase().slice(0, 4);
      }
      item.title = file.name + (file.size ? ' · ' + formatSize(file.size) : '');

      const remove = document.createElement('button');
      remove.type = 'button';
      remove.className = 'composer-file-remove';
      remove.setAttribute('aria-label', 'Remove ' + file.name);
      remove.title = 'Remove';
      remove.innerHTML = '<svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>';
      remove.addEventListener('click', () => removeAt(index));

      item.append(media, remove);
      return item;
    }

    function render() {
      if (!stage || !listEl) return;
      listEl.textContent = '';
      staged.forEach((file, index) => listEl.appendChild(itemFor(file, index)));

      stage.hidden = staged.length === 0;
      const voice = !!kindInput && kindInput.value === 'voice';
      const full = staged.length >= MAX_FILES;
      if (addMore) addMore.hidden = voice || full;

      if (attachControl) {
        const count = staged.length;
        attachControl.title = count ? count + (count === 1 ? ' file attached' : ' files attached') : baseAttachTitle;
        attachControl.setAttribute('aria-label', attachControl.title);
        attachControl.classList.toggle('has-file', count > 0);
      }
    }

    function addFiles(files) {
      const incoming = Array.from(files || []);
      if (!incoming.length) return;
      // Choosing files replaces a voice note that is waiting to be sent.
      if (kindInput && kindInput.value === 'voice') {
        staged.forEach(forget);
        staged = [];
        kindInput.value = '';
      }
      let rejected = 0;
      incoming.forEach((file) => {
        if (staged.length >= MAX_FILES) { rejected += 1; return; }
        if (file.size > MAX_BYTES) { rejected += 1; return; }
        const duplicate = staged.some((other) => other.name === file.name && other.size === file.size && other.lastModified === file.lastModified);
        if (duplicate) return;
        staged.push(file);
      });
      syncInput();
      render();
      say(rejected
        ? 'Skipped ' + rejected + ' file(s): up to ' + MAX_FILES + ' files and 25 MB each.'
        : '');
    }

    fileInput.addEventListener('change', () => {
      const chosen = Array.from(fileInput.files || []);
      if (!chosen.length) return;
      addFiles(chosen);
    });

    render();

    /* ---------- voice recording ---------- */

    const mimeType = pickMimeType();
    if (recordButton && mimeType && navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
      recordButton.hidden = false;
    }

    function setRecording(active) {
      if (inputRow) inputRow.hidden = active;
      if (recordingBar) recordingBar.hidden = !active;
      if (timeEl) timeEl.textContent = '0:' + String(seconds).padStart(2, '0');
    }

    function releaseStream() {
      if (stream) stream.getTracks().forEach((track) => track.stop());
      stream = null;
    }

    function resetRecorder() {
      if (timer) clearInterval(timer);
      timer = null;
      seconds = 0;
      releaseStream();
      recorder = null;
      starting = false;
      sendWhenStopped = false;
      discardRecording = false;
      setRecording(false);
    }

    function stageVoice(blob) {
      const type = (mimeType.split(';')[0] || 'audio/webm');
      const stamp = new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-');
      const file = new File([blob], 'voice-' + stamp + '.' + extensionFor(type), { type });
      staged.forEach(forget);
      staged = [file];
      if (kindInput) kindInput.value = 'voice';
      syncInput();
      render();
      say('Voice note ready — send it when you like.');
    }

    function startRecording() {
      if (!recordButton || starting || (recorder && recorder.state === 'recording')) return;
      if (staged.length) {
        staged.forEach(forget);
        staged = [];
        if (kindInput) kindInput.value = '';
        syncInput();
        render();
      }
      if (!window.isSecureContext) {
        say('Voice notes need HTTPS (or localhost) so the browser can use the microphone.');
        return;
      }
      starting = true;
      say('Requesting microphone permission…');
      navigator.mediaDevices.getUserMedia({ audio: true }).then((granted) => {
        starting = false;
        stream = granted;
        say('');
        chunks = [];
        seconds = 0;
        try {
          recorder = new MediaRecorder(stream, { mimeType });
        } catch (error) {
          releaseStream();
          say('Voice notes are not supported in this browser.');
          return;
        }
        recorder.addEventListener('dataavailable', (event) => {
          if (event.data && event.data.size) chunks.push(event.data);
        });
        recorder.addEventListener('stop', () => {
          const shouldSend = sendWhenStopped;
          const shouldDiscard = discardRecording;
          const blob = new Blob(chunks, { type: (mimeType.split(';')[0] || 'audio/webm') });
          chunks = [];
          resetRecorder();
          if (shouldDiscard) {
            say('');
            return;
          }
          if (!blob.size) {
            say('Nothing was recorded.');
            return;
          }
          stageVoice(blob);
          if (shouldSend) form.requestSubmit();
        });
        recorder.start();
        setRecording(true);
        timer = setInterval(() => {
          seconds += 1;
          if (timeEl) timeEl.textContent = Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
          if (seconds >= MAX_SECONDS && recorder && recorder.state === 'recording') recorder.stop();
        }, 1000);
      }).catch((error) => {
        starting = false;
        setRecording(false);
        say(microphoneError(error));
      });
    }

    // Stop stages the take for review, send posts it at once, x throws it away.
    function endRecording(send, discard) {
      if (!recorder || recorder.state !== 'recording') return;
      sendWhenStopped = !!send;
      discardRecording = !!discard;
      recorder.stop();
    }

    if (recordButton) recordButton.addEventListener('click', startRecording);
    if (stopButton) stopButton.addEventListener('click', () => endRecording(false, false));
    if (recordSend) recordSend.addEventListener('click', () => endRecording(true, false));
    if (recordCancel) recordCancel.addEventListener('click', () => endRecording(false, true));

    // A user who leaves the page mid-recording does not keep the microphone on.
    window.addEventListener('pagehide', () => {
      if (recorder && recorder.state === 'recording') recorder.stop();
      releaseStream();
    });
  }

  window.KoodbookComposer = { enhance };
})();
