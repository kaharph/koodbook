// Koodbook group video calls inside a project room or a group chat.
// Signaling runs over the chat WebSocket that assets/room.js keeps open, so no
// second connection is opened. Audio and video travel peer-to-peer: every
// member connects to every other member (a mesh), which works without a media
// server. The call is kept small (config.callLimit) because each member sends
// one stream to each of the others.
document.addEventListener('DOMContentLoaded', () => {
  const panel = document.querySelector('[data-room-call]');
  // A group chat opens the panel inside the call modal; a room has no modal.
  const overlay = document.querySelector('[data-room-call-overlay]');
  const startButtons = Array.from(document.querySelectorAll('[data-room-call-start]'));
  const configEl = document.getElementById('room-config');
  if (!panel || !configEl) return;

  // A group chat and a project room signal over the chat socket that
  // assets/room.js keeps open. A one-to-one chat page has no chat socket, so the
  // call socket from assets/call-global.js carries the group call there.
  function bridge() {
    return window.KoodbookRoomLive || window.KoodbookCallLive || null;
  }
  const live = {
    send: (payload) => {
      const socket = bridge();
      return !!(socket && typeof socket.send === 'function' && socket.send(payload));
    },
    isLive: () => {
      const socket = bridge();
      return !!(socket && typeof socket.isLive === 'function' && socket.isLive());
    },
    on: (listener) => {
      const socket = bridge();
      if (socket && typeof socket.on === 'function') socket.on(listener);
    },
  };

  let config;
  try {
    config = JSON.parse(configEl.textContent || '{}');
  } catch {
    return;
  }
  // A one-to-one call that moves into a group chat changes this id in place.
  let conversationId = Number(config.conversationId) || 0;
  const myId = Number(config.userId) || 0;
  if (!conversationId || !myId) return;
  const autoJoin = new URLSearchParams(location.search).has('joincall');
  const autoMedia = new URLSearchParams(location.search).get('media') === 'audio' ? 'audio' : 'video';
  let autoJoinAttempted = false;
  // A group call is a video call unless it was started as a voice call.
  let media = autoMedia;

  const grid = panel.querySelector('[data-room-call-grid]');
  const statusEl = panel.querySelector('[data-room-call-status]');
  const titleEl = panel.querySelector('[data-room-call-title]');
  const closeButton = panel.querySelector('[data-room-call-close]');
  const joinButton = panel.querySelector('[data-room-call-join]');
  const muteButton = panel.querySelector('[data-room-call-mute]');
  const cameraButton = panel.querySelector('[data-room-call-camera]');
  const leaveButton = panel.querySelector('[data-room-call-leave]');
  const micOnIcon = panel.querySelector('[data-icon-mic]');
  const micOffIcon = panel.querySelector('[data-icon-mic-off]');
  const cameraOnIcon = panel.querySelector('[data-icon-video]');
  const cameraOffIcon = panel.querySelector('[data-icon-video-off]');
  const peopleList = panel.querySelector('[data-room-call-people-list]');
  const peopleCount = panel.querySelector('[data-room-call-count]');
  const toastsEl = panel.querySelector('[data-room-call-toasts]');
  // Adding more people to a running group call.
  const addButton = panel.querySelector('[data-room-call-add]');
  const addPanel = panel.querySelector('[data-room-call-add-people]');
  const addSearch = panel.querySelector('[data-room-call-people-search]');
  const addList = panel.querySelector('[data-room-call-add-list]');
  const addStatus = panel.querySelector('[data-room-call-add-status]');

  const iceServers = Array.isArray(config.iceServers) && config.iceServers.length
    ? config.iceServers
    : [{ urls: ['stun:stun.l.google.com:19302'] }];
  const limit = Number(config.callLimit) || 6;
  // A speaking dot must follow a voice, not a bump: it switches on above
  // SPEAK_ON and off only below SPEAK_OFF, so it does not flicker. The browser
  // already sends the sound quietly after its own audio processing, so a high
  // level would never be reached.
  const SPEAK_ON = 0.02;
  const SPEAK_OFF = 0.008;

  const peers = new Map(); // peer id -> { pc, name, view, pending, remoteSet, state, speaking }
  let localStream = null;
  let localView = null;
  let joined = false;
  let invited = false;
  let muted = false;
  let cameraOn = true;
  let hostId = 0;
  let localSpeaking = false;
  let watchdog = null;
  let audioCtx = null;
  let speakingTimer = null;
  const monitors = new Map(); // member id -> { analyser, samples, source }

  /* ---------- status and notices ---------- */

  function setStatus(text, isError = false) {
    if (!statusEl) return;
    statusEl.textContent = text || '';
    statusEl.classList.toggle('is-error', !!isError);
  }

  function showPanel() {
    if (overlay) overlay.hidden = false;
    panel.hidden = false;
    render();
    // A small panel can open below the fold; pull it into view.
    if (typeof panel.scrollIntoView === 'function') panel.scrollIntoView({ block: 'nearest' });
  }

  function paintStatus() {
    if (!joined) return;
    const total = peers.size + 1;
    // A project room has a link to share; a chat group call does not.
    const waiting = Number(config.projectId) > 0
      ? 'Waiting for the team — share the room link.'
      : 'Waiting for the others to join.';
    setStatus(total === 1 ? waiting : (total === 2 ? 'In the call' : total + ' in the call'));
  }

  // Short notice over the tiles when somebody joins or leaves.
  function announce(text) {
    if (!toastsEl || !text) return;
    const toast = document.createElement('span');
    toast.className = 'room-call-toast';
    toast.textContent = text;
    toastsEl.appendChild(toast);
    setTimeout(() => {
      toast.remove();
    }, 4000);
  }

  function render() {
    const inCall = joined;
    if (muteButton) {
      muteButton.classList.toggle('is-off', muted);
      muteButton.setAttribute('aria-pressed', muted ? 'true' : 'false');
      muteButton.title = muted ? 'Unmute microphone' : 'Mute microphone';
      muteButton.setAttribute('aria-label', muteButton.title);
      muteButton.hidden = !inCall;
    }
    if (titleEl) {
      // Two people read as a one-to-one call, as they do in Messenger.
      const other = joined && peers.size === 1 ? [...peers.values()][0].name : '';
      titleEl.textContent = other
        ? (media === 'audio' ? 'Voice call with ' : 'Video call with ') + other
        : (media === 'audio' ? 'Group voice call' : 'Group video call');
    }
    if (cameraButton) {
      cameraButton.classList.toggle('is-off', !cameraOn);
      cameraButton.setAttribute('aria-pressed', cameraOn ? 'false' : 'true');
      cameraButton.title = cameraOn ? 'Turn camera off' : 'Turn camera on';
      cameraButton.setAttribute('aria-label', cameraButton.title);
      cameraButton.hidden = !inCall || media === 'audio' || !localStream
        || localStream.getVideoTracks().length === 0;
    }
    if (leaveButton) leaveButton.hidden = !inCall;
    // Only a group chat takes a new member; a project room has its own list.
    if (addButton) addButton.hidden = !inCall || Number(config.projectId) > 0;
    if (!inCall) closeAddPeople();
    if (joinButton) joinButton.hidden = inCall || !invited;
    if (closeButton) closeButton.hidden = inCall;
    if (micOnIcon) micOnIcon.hidden = muted;
    if (micOffIcon) micOffIcon.hidden = !muted;
    if (cameraOnIcon) cameraOnIcon.hidden = !cameraOn;
    if (cameraOffIcon) cameraOffIcon.hidden = cameraOn;
    paintTile(localView, { muted, camera: cameraOn });
    const total = joined ? peers.size + 1 : 0;
    if (grid) grid.dataset.count = String(total);
    // Two people read as a one-to-one call: no people list, plain view.
    panel.dataset.size = String(total);
    if (peopleCount) peopleCount.textContent = String(total);
    renderPeople();
  }

  /* ---------- add people to the call ---------- */

  function setAddStatus(text) {
    if (!addStatus) return;
    addStatus.textContent = text || '';
    addStatus.hidden = !text;
  }

  function closeAddPeople() {
    if (!addPanel) return;
    addPanel.hidden = true;
    if (addButton) addButton.setAttribute('aria-expanded', 'false');
  }

  let addTimer = null;
  // People this page has asked to add, until the server answers. Their names
  // show as "Added" and cannot be clicked twice, even after a new search.
  const pendingAdds = new Set();

  // With no query the list is the people this member follows; a query searches
  // all active developers. People already in the chat are left out.
  // keepStatus leaves a message that is already shown ("X was asked to join")
  // alone while the list behind it is refreshed.
  function loadAddPeople(keepStatus = false) {
    if (!addList) return;
    const query = addSearch ? addSearch.value.trim() : '';
    if (!keepStatus) setAddStatus(query === '' ? 'Looking for the people you follow…' : 'Searching…');
    fetch('call_search.php?group=' + encodeURIComponent(String(conversationId))
      + '&q=' + encodeURIComponent(query), {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
      .then((response) => (response.ok ? response.json() : null))
      .then((data) => {
        if (!data || !Array.isArray(data.people)) throw new Error('unreadable');
        addList.replaceChildren();
        if (!data.people.length) {
          if (!keepStatus) {
            setAddStatus(query === ''
              ? 'The people you follow are already in this chat. Type a name to find anyone.'
              : 'No developer matches that name.');
          }
          return;
        }
        if (!keepStatus) setAddStatus(query === '' ? 'People you follow. Type a name to find anyone.' : '');
        data.people.forEach((person) => {
          const button = document.createElement('button');
          button.type = 'button';
          button.className = 'call-people-item';
          paintAddItem(button, person);
          button.addEventListener('click', () => addToCall(Number(person.id) || 0, String(person.name || ''), button));
          addList.appendChild(button);
        });
      })
      .catch(() => {
        if (!keepStatus) setAddStatus('The people could not be loaded. Try again.');
      });
  }

  // A name that was already asked for shows as Added and cannot be clicked
  // again, so one person is never added twice.
  function paintAddItem(button, person) {
    const id = Number(person.id) || 0;
    const name = String(person.name || 'Developer');
    button.dataset.userId = String(id);
    const added = pendingAdds.has(id);
    button.disabled = added;
    button.classList.toggle('is-added', added);
    button.textContent = added ? name + ' · Added' : name;
    return button;
  }

  function addToCall(id, name, button) {
    if (!id || !joined || pendingAdds.has(id)) return;
    pendingAdds.add(id);
    live.send({ type: 'room_call', action: 'add', conversation_id: conversationId, user_id: id });
    if (button) paintAddItem(button, { id, name });
    setAddStatus('Adding ' + (name || 'this person') + ' to the call…');
  }

  function toggleAddPeople() {
    if (!addPanel) return;
    if (!addPanel.hidden) {
      closeAddPeople();
      return;
    }
    addPanel.hidden = false;
    if (addButton) addButton.setAttribute('aria-expanded', 'true');
    if (addSearch) {
      addSearch.value = '';
      addSearch.focus();
    }
    loadAddPeople();
  }

  /* ---------- media ---------- */

  function mediaErrorText(error) {
    if (!window.isSecureContext) {
      return 'Video calls need HTTPS (or localhost). Open the site over https:// and try again.';
    }
    const name = error && error.name;
    if (name === 'NotAllowedError' || name === 'SecurityError') {
      return 'Camera and microphone access was blocked. Allow it in your browser and try again.';
    }
    if (name === 'NotFoundError' || name === 'OverconstrainedError') {
      return 'No camera or microphone was found on this device.';
    }
    if (name === 'NotReadableError') {
      return 'The camera or microphone is already in use by another app.';
    }
    return 'Camera and microphone could not be started. Try again.';
  }

  async function getMedia(wantVideo) {
    if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
      throw new Error('mediaDevices unavailable');
    }
    if (!wantVideo) return navigator.mediaDevices.getUserMedia({ audio: true });
    try {
      return await navigator.mediaDevices.getUserMedia({ video: { width: { ideal: 640 } }, audio: true });
    } catch (error) {
      // A blocked permission is final; a missing camera falls back to voice.
      if (error && error.name === 'NotAllowedError') throw error;
      return navigator.mediaDevices.getUserMedia({ audio: true });
    }
  }

  /* ---------- who is speaking ---------- */

  function audioContext() {
    if (audioCtx) return audioCtx;
    const Ctx = window.AudioContext || window.webkitAudioContext;
    if (!Ctx) return null;
    try {
      audioCtx = new Ctx();
    } catch {
      audioCtx = null;
    }
    return audioCtx;
  }

  function setSpeaking(id, on) {
    const key = Number(id);
    if (key === myId) {
      if (localSpeaking === on) return;
      localSpeaking = on;
    } else {
      const entry = peers.get(key);
      if (!entry || entry.speaking === on) return;
      entry.speaking = on;
    }
    if (grid) {
      const tile = grid.querySelector('[data-peer-id="' + key + '"]');
      if (tile) tile.classList.toggle('is-speaking', on);
    }
    if (peopleList) {
      const row = peopleList.querySelector('[data-person-id="' + key + '"]');
      if (row) row.classList.toggle('is-speaking', on);
    }
  }

  function isSpeakingNow(id) {
    const key = Number(id);
    if (key === myId) return localSpeaking;
    const entry = peers.get(key);
    return !!(entry && entry.speaking);
  }

  function startSpeakingLoop() {
    if (speakingTimer) return;
    speakingTimer = setInterval(() => {
      monitors.forEach((monitor, id) => {
        const { analyser, samples } = monitor;
        analyser.getByteTimeDomainData(samples);
        let sum = 0;
        for (let i = 0; i < samples.length; i++) {
          const value = (samples[i] - 128) / 128;
          sum += value * value;
        }
        const level = Math.sqrt(sum / samples.length);
        setSpeaking(id, isSpeakingNow(id) ? level > SPEAK_OFF : level > SPEAK_ON);
      });
    }, 250);
  }

  function stopSpeakingLoop() {
    clearInterval(speakingTimer);
    speakingTimer = null;
  }

  function startMonitor(id, stream) {
    if (!stream || !stream.getAudioTracks().length) return;
    const ctx = audioContext();
    if (!ctx) return;
    if (ctx.state === 'suspended') ctx.resume().catch(() => { /* waits for a tap */ });
    stopMonitor(id);
    try {
      const source = ctx.createMediaStreamSource(stream);
      const analyser = ctx.createAnalyser();
      analyser.fftSize = 512;
      source.connect(analyser);
      monitors.set(Number(id), {
        analyser,
        samples: new Uint8Array(analyser.fftSize),
        source,
      });
      startSpeakingLoop();
    } catch {
      // A stream without sound cannot be measured; the call still works.
    }
  }

  function stopMonitor(id) {
    const key = Number(id);
    const monitor = monitors.get(key);
    setSpeaking(key, false);
    if (!monitor) return;
    monitors.delete(key);
    try {
      monitor.source.disconnect();
    } catch {
      // already disconnected
    }
    if (!monitors.size) stopSpeakingLoop();
  }

  /* ---------- tiles ---------- */

  // Every tile shows who it belongs to. When that person turns the camera off
  // the picture is replaced by their initial, and a badge names each state, so
  // a frozen black frame is never left without an explanation.
  function paintTile(view, state) {
    if (!view) return;
    view.tile.classList.toggle('is-muted', !!(state && state.muted));
    view.tile.classList.toggle('is-camera-off', !!(state && state.camera === false));
  }

  function createTile(id, name, mine) {
    const tile = document.createElement('div');
    tile.className = 'room-call-tile' + (mine ? ' is-local' : '');
    tile.dataset.peerId = String(id);

    const video = document.createElement('video');
    video.autoplay = true;
    video.playsInline = true;
    video.muted = !!mine;
    tile.appendChild(video);

    const avatar = document.createElement('span');
    avatar.className = 'room-call-avatar';
    avatar.setAttribute('aria-hidden', 'true');
    avatar.textContent = (name || 'Member').trim().charAt(0).toUpperCase() || '?';
    tile.appendChild(avatar);

    const flags = document.createElement('span');
    flags.className = 'room-call-flags';
    const flagMuted = document.createElement('span');
    flagMuted.dataset.flagMuted = '';
    flagMuted.textContent = 'Muted';
    const flagCamera = document.createElement('span');
    flagCamera.dataset.flagCamera = '';
    flagCamera.textContent = 'Camera off';
    flags.append(flagMuted, flagCamera);
    tile.appendChild(flags);

    const label = document.createElement('span');
    label.className = 'room-call-name';
    label.textContent = name || 'Member';
    tile.appendChild(label);

    if (grid) grid.appendChild(tile);
    return { tile, video, label, avatar };
  }

  /* ---------- people list ---------- */

  function people() {
    const list = [];
    if (joined) {
      list.push({
        id: myId,
        name: 'You',
        mine: true,
        host: hostId === myId,
        muted,
        camera: cameraOn,
        speaking: localSpeaking,
      });
    }
    peers.forEach((entry, id) => {
      list.push({
        id: Number(id),
        name: entry.name,
        mine: false,
        host: hostId === Number(id),
        muted: !!entry.state.muted,
        camera: entry.state.camera !== false,
        speaking: !!entry.speaking,
      });
    });
    return list;
  }

  function personRow(person) {
    const row = document.createElement('li');
    row.className = 'room-call-person' + (person.mine ? ' is-you' : '');
    row.dataset.personId = String(person.id);
    row.classList.toggle('is-speaking', !!person.speaking);
    row.classList.toggle('is-muted', !!person.muted);
    row.classList.toggle('is-camera-off', person.camera === false);

    const dot = document.createElement('span');
    dot.className = 'room-call-speaking';
    dot.setAttribute('aria-hidden', 'true');
    row.appendChild(dot);

    const name = document.createElement('span');
    name.className = 'room-call-person-name';
    name.textContent = person.name;
    row.appendChild(name);

    const flags = document.createElement('span');
    flags.className = 'room-call-person-flags';
    const parts = [];
    if (person.host) parts.push('Host');
    if (person.mine) parts.push('You');
    if (person.muted) parts.push('Muted');
    if (person.camera === false) parts.push('Camera off');
    flags.textContent = parts.join(' · ');
    row.appendChild(flags);

    // The host can mute or unmute anybody, or remove them from the call.
    if (joined && hostId === myId && !person.mine) {
      const actions = document.createElement('span');
      actions.className = 'room-call-person-actions';
      const mute = document.createElement('button');
      mute.type = 'button';
      mute.className = 'room-call-person-action';
      if (person.muted) {
        mute.dataset.unmutePeer = String(person.id);
        mute.textContent = 'Unmute';
        mute.title = 'Unmute ' + person.name;
        mute.setAttribute('aria-label', 'Unmute ' + person.name);
      } else {
        mute.dataset.mutePeer = String(person.id);
        mute.textContent = 'Mute';
        mute.title = 'Mute ' + person.name;
        mute.setAttribute('aria-label', 'Mute ' + person.name);
      }
      actions.appendChild(mute);
      const kick = document.createElement('button');
      kick.type = 'button';
      kick.className = 'room-call-person-action';
      kick.dataset.kickPeer = String(person.id);
      kick.textContent = 'Remove';
      kick.title = 'Remove ' + person.name + ' from the call';
      kick.setAttribute('aria-label', 'Remove ' + person.name + ' from the call');
      actions.appendChild(kick);
      row.appendChild(actions);
    }
    return row;
  }

  function renderPeople() {
    if (!peopleList) return;
    peopleList.replaceChildren(...people().map(personRow));
  }

  /* ---------- peer connections ---------- */

  function sendSignal(to, payload) {
    live.send({
      type: 'room_call',
      action: 'signal',
      conversation_id: conversationId,
      to,
      payload,
    });
  }

  // Tell the other members about this microphone and camera. Sent to one member
  // when they join, to everyone when this member changes a track.
  function sendState(to = 0) {
    if (!joined) return;
    const payload = {
      type: 'room_call',
      action: 'state',
      conversation_id: conversationId,
      payload: { muted, camera: cameraOn },
    };
    if (to > 0) payload.to = to;
    live.send(payload);
  }

  function createPeer(id, name) {
    const existing = peers.get(id);
    if (existing) {
      if (name && existing.name === 'Member') {
        existing.name = name;
        existing.view.label.textContent = name;
        existing.view.avatar.textContent = name.trim().charAt(0).toUpperCase() || '?';
      }
      return existing;
    }
    const view = createTile(id, name, false);
    const pc = new RTCPeerConnection({ iceServers });
    const entry = {
      pc,
      name: name || 'Member',
      view,
      pending: [],
      remoteSet: false,
      state: { muted: false, camera: true },
      speaking: false,
    };
    peers.set(id, entry);
    paintTile(view, entry.state);

    if (localStream) {
      localStream.getTracks().forEach((track) => pc.addTrack(track, localStream));
    }

    pc.addEventListener('icecandidate', (event) => {
      if (!event.candidate) return;
      sendSignal(id, {
        kind: 'candidate',
        candidate: event.candidate.candidate,
        sdpMid: event.candidate.sdpMid,
        sdpMLineIndex: event.candidate.sdpMLineIndex,
      });
    });

    pc.addEventListener('track', (event) => {
      const stream = event.streams[0] || new MediaStream([event.track]);
      view.video.srcObject = stream;
      view.video.play().catch(() => { /* autoplay can wait for a tap */ });
      if (event.track.kind === 'audio') startMonitor(id, stream);
    });

    pc.addEventListener('connectionstatechange', () => {
      if (pc.connectionState === 'failed' || pc.connectionState === 'closed') removePeer(id);
    });

    return entry;
  }

  function removePeer(id) {
    const entry = peers.get(id);
    if (!entry) return;
    peers.delete(id);
    stopMonitor(id);
    try {
      entry.pc.close();
    } catch {
      // already closed
    }
    if (entry.view.video) entry.view.video.srcObject = null;
    entry.view.tile.remove();
    paintStatus();
    render();
  }

  async function offerTo(id, name) {
    if (!joined) return;
    const entry = createPeer(id, name);
    try {
      const offer = await entry.pc.createOffer();
      await entry.pc.setLocalDescription(offer);
      sendSignal(id, {
        kind: 'offer',
        sdp: entry.pc.localDescription ? entry.pc.localDescription.sdp : offer.sdp,
      });
    } catch {
      removePeer(id);
    }
  }

  async function onSignal(data) {
    const from = Number(data.from);
    if (!from || from === myId || !joined) return;
    const payload = data.payload || {};

    if (payload.kind === 'offer' || payload.kind === 'answer') {
      const entry = createPeer(from, data.from_name);
      try {
        await entry.pc.setRemoteDescription({ type: payload.kind, sdp: payload.sdp });
        entry.remoteSet = true;
        const queued = entry.pending.splice(0);
        for (const candidate of queued) {
          try {
            await entry.pc.addIceCandidate(candidate);
          } catch {
            // A candidate that arrives too late is harmless.
          }
        }
        if (payload.kind === 'offer') {
          const answer = await entry.pc.createAnswer();
          await entry.pc.setLocalDescription(answer);
          sendSignal(from, {
            kind: 'answer',
            sdp: entry.pc.localDescription ? entry.pc.localDescription.sdp : answer.sdp,
          });
          // The new member cannot know this seat's state yet.
          sendState(from);
        }
      } catch {
        removePeer(from);
      }
      return;
    }

    if (payload.kind === 'candidate') {
      const entry = peers.get(from);
      if (!entry || !payload.candidate) return;
      const candidate = {
        candidate: payload.candidate,
        sdpMid: payload.sdpMid === undefined ? null : payload.sdpMid,
        sdpMLineIndex: payload.sdpMLineIndex === undefined ? null : payload.sdpMLineIndex,
      };
      if (!entry.remoteSet) {
        entry.pending.push(candidate);
        return;
      }
      try {
        await entry.pc.addIceCandidate(candidate);
      } catch {
        // Late or duplicate candidates are safe to ignore.
      }
    }
  }

  /* ---------- join and leave ---------- */

  function startWatchdog() {
    stopWatchdog();
    watchdog = setInterval(() => {
      if (joined && !live.isLive()) {
        endCall('The live connection dropped, so the call ended.');
      }
    }, 5000);
  }

  function stopWatchdog() {
    clearInterval(watchdog);
    watchdog = null;
  }

  // Close everything that belongs to a call. The panel is left alone, so a
  // failure can keep it open and explain what happened.
  function teardown() {
    if (joined) {
      live.send({ type: 'room_call', action: 'leave', conversation_id: conversationId });
    }
    joined = false;
    stopWatchdog();
    [...peers.keys()].forEach(removePeer);
    peers.clear();
    stopMonitor(myId);
    stopSpeakingLoop();
    if (localStream) {
      localStream.getTracks().forEach((track) => track.stop());
      localStream = null;
    }
    if (localView) {
      localView.tile.remove();
      localView = null;
    }
    if (grid) {
      grid.replaceChildren();
      grid.dataset.count = '0';
    }
    if (peopleList) peopleList.replaceChildren();
    if (peopleCount) peopleCount.textContent = '0';
    if (toastsEl) toastsEl.replaceChildren();
    muted = false;
    cameraOn = true;
    hostId = 0;
    localSpeaking = false;
  }

  // The call could not start or had to stop: say why, in the panel itself.
  function endCall(message) {
    teardown();
    showPanel();
    setStatus(message, true);
    render();
  }

  function closePanel() {
    try {
      teardown();
    } catch (error) {
      console.error('room call teardown failed', error);
    }
    panel.hidden = true;
    if (overlay) overlay.hidden = true;
    setStatus('');
    render();
  }

  function setMuted(value) {
    muted = !!value;
    if (localStream) {
      localStream.getAudioTracks().forEach((track) => {
        track.enabled = !muted;
      });
    }
    render();
  }

  // A one-to-one call and a group call cannot share the camera, so one call at
  // a time: joining a group call ends the call that still holds the screen.
  function endOtherCall() {
    const other = window.KoodbookCall;
    if (!other || typeof other.isBusy !== 'function' || !other.isBusy()) return;
    if (typeof other.hangUp === 'function') other.hangUp();
  }

  async function start(requestedMedia) {
    if (joined) return;
    if (requestedMedia === 'audio' || requestedMedia === 'video') media = requestedMedia;
    endOtherCall();
    if (!live.isLive()) {
      showPanel();
      setStatus('The live connection is not ready. Wait until the chat shows "Live" and try again.', true);
      return;
    }
    if (!window.isSecureContext || !navigator.mediaDevices) {
      showPanel();
      setStatus('Video calls need HTTPS (or localhost). Open the site over https:// and try again.', true);
      return;
    }

    showPanel();
    setStatus('Allow camera and microphone if the browser asks…');
    try {
      localStream = await getMedia(media === 'video');
    } catch (error) {
      setStatus(mediaErrorText(error), true);
      render();
      return;
    }
    if (!localStream || !localStream.getTracks().length) {
      setStatus('No camera or microphone was found on this device.', true);
      render();
      return;
    }

    muted = false;
    cameraOn = localStream.getVideoTracks().length > 0;
    localView = createTile(myId, 'You', true);
    localView.video.srcObject = localStream;
    localView.video.play().catch(() => { /* local preview */ });
    startMonitor(myId, localStream);
    joined = true;
    invited = false;
    // The card that offered this call has done its job.
    if (window.KoodbookCall && typeof window.KoodbookCall.hideGroupNotice === 'function') {
      window.KoodbookCall.hideGroupNotice();
    }
    render();
    setStatus('Joining the call…');
    live.send({ type: 'room_call', action: 'join', conversation_id: conversationId, media });
    startWatchdog();
  }

  /* ---------- controls ---------- */

  function toggleMute() {
    if (!localStream) return;
    setMuted(!muted);
    sendState();
  }

  function toggleCamera() {
    if (!localStream) return;
    const tracks = localStream.getVideoTracks();
    if (!tracks.length) return;
    cameraOn = !cameraOn;
    tracks.forEach((track) => {
      track.enabled = cameraOn;
    });
    render();
    sendState();
  }

  /* ---------- host controls ---------- */

  function hostAction(action, peerIdToChange) {
    if (!joined || hostId !== myId || !peerIdToChange) return;
    live.send({
      type: 'room_call',
      action,
      conversation_id: conversationId,
      peer_id: peerIdToChange,
    });
  }

  panel.addEventListener('click', (event) => {
    if (!(event.target instanceof Element)) return;
    const kick = event.target.closest('[data-kick-peer]');
    if (kick) {
      hostAction('kick', Number(kick.dataset.kickPeer));
      return;
    }
    const unmute = event.target.closest('[data-unmute-peer]');
    if (unmute) {
      hostAction('unmute', Number(unmute.dataset.unmutePeer));
      return;
    }
    const mute = event.target.closest('[data-mute-peer]');
    if (mute) hostAction('mute', Number(mute.dataset.mutePeer));
  });

  /* ---------- socket events ---------- */

  function handle(data) {
    if (!data || data.type !== 'room_call') return;
    if (Number(data.conversation_id) !== conversationId) return;

    if (data.action === 'ended') {
      // The call finished before this member answered: take the card away
      // instead of leaving a join offer for a call that is over.
      if (joined) return;
      invited = false;
      autoJoinAttempted = true;
      closePanel();
      return;
    }
    if (data.action === 'joined') {
      hostId = Number(data.host) || myId;
      // The people already in the call answer; this browser offers to each.
      (data.peers || []).forEach((peer) => offerTo(Number(peer.id), peer.name));
      sendState();
      announce('You joined the call');
      paintStatus();
      render();
      return;
    }
    if (data.action === 'peer_joined') {
      const peer = data.peer || {};
      const id = Number(peer.id);
      if (id && id !== myId) {
        createPeer(id, peer.name);
        sendState(id);
        announce((peer.name || 'A member') + ' joined the call');
      }
      paintStatus();
      render();
      return;
    }
    if (data.action === 'peer_left') {
      const id = Number(data.peer_id);
      const entry = peers.get(id);
      const name = entry ? entry.name : 'A member';
      removePeer(id);
      announce(data.reason === 'kicked' ? name + ' was removed by the host' : name + ' left the call');
      paintStatus();
      render();
      return;
    }
    if (data.action === 'state') {
      const entry = peers.get(Number(data.from));
      if (!entry) return;
      entry.state = {
        muted: !!(data.payload && data.payload.muted),
        camera: !!(data.payload && data.payload.camera),
      };
      paintTile(entry.view, entry.state);
      render();
      return;
    }
    if (data.action === 'status') {
      // The answer to "is a call running here?", asked when the chat opens.
      if (joined) return;
      if (!data.active) {
        if (invited) {
          invited = false;
          render();
        }
        return;
      }
      invited = true;
      if (data.media === 'audio') media = 'audio';
      showPanel();
      const names = Array.isArray(data.names) ? data.names.filter(Boolean) : [];
      const who = names.length ? String(names[0]) : 'A member';
      const count = Number(data.count) || names.length || 1;
      // A join that already started keeps its own message (the permission
      // request, or the error that stopped it), so this answer does not hide it.
      if (!(autoJoin && autoJoinAttempted)) {
        setStatus(who + (count > 1 ? ' and ' + (count - 1) + ' more are' : ' is') + ' in the call.');
      }
      render();
      if (autoJoin && !autoJoinAttempted) {
        autoJoinAttempted = true;
        try {
          const u = new URL(location.href);
          u.searchParams.delete('joincall');
          history.replaceState(null, '', u.pathname + u.search + u.hash);
        } catch { /* ignore */ }
        start();
      }
      return;
    }
    if (data.action === 'invite') {
      // Somebody started a group call in this conversation.
      if (joined) return;
      invited = true;
      if (data.media === 'audio') media = 'audio';
      showPanel();
      if (!(autoJoin && autoJoinAttempted)) {
        setStatus((data.from_name || 'A member') + ' started a group '
          + (media === 'audio' ? 'voice' : 'video') + ' call.');
      }
      render();
      if (autoJoin && !autoJoinAttempted) {
        autoJoinAttempted = true;
        try {
          const u = new URL(location.href);
          u.searchParams.delete('joincall');
          history.replaceState(null, '', u.pathname + u.search + u.hash);
        } catch { /* ignore */ }
        start();
      }
      return;
    }
    if (data.action === 'host') {
      hostId = Number(data.peer_id) || 0;
      const entry = peers.get(hostId);
      announce((hostId === myId ? 'You are' : (entry ? entry.name : 'Someone') + ' is') + ' now the host');
      render();
      return;
    }
    if (data.action === 'mute') {
      if (Number(data.peer_id) !== myId) return;
      setMuted(true);
      sendState();
      announce('The host muted your microphone');
      return;
    }
    if (data.action === 'unmute') {
      if (Number(data.peer_id) !== myId) return;
      setMuted(false);
      sendState();
      announce('The host turned your microphone back on');
      return;
    }
    if (data.action === 'kicked') {
      endCall('The host removed you from the call.');
      return;
    }
    if (data.action === 'full') {
      endCall('The call is full (' + (data.limit || limit) + ' people). Try again when someone leaves.');
      return;
    }
    if (data.action === 'added') {
      // The new member is in the chat now, so the list behind the message is
      // refreshed without hiding the confirmation. The name stays out of it.
      pendingAdds.delete(Number(data.user_id) || 0);
      setAddStatus((String(data.name || 'A developer')) + ' was asked to join the call.');
      loadAddPeople(true);
      return;
    }
    if (data.action === 'add_failed') {
      // The name goes back so it can be tried again.
      pendingAdds.delete(Number(data.user_id) || 0);
      setAddStatus(String(data.message || 'That person could not be added.'));
      loadAddPeople(true);
      return;
    }
    if (data.action === 'signal') onSignal(data);
  }

  // A member who opens this chat during a call must see the Join button, so ask
  // the server for the call state as soon as the socket is live.
  // Only a chat or room page starts a call here; a one-to-one page joins one
  // that is already running, when the call moves into the group chat.
  if (startButtons.length) {
    const statusTimer = setInterval(() => {
      if (!live.isLive()) return;
      clearInterval(statusTimer);
      live.send({ type: 'room_call', action: 'status', conversation_id: conversationId });
    }, 1200);
  }

  // The chat page has a voice button and a video button; the room has one.
  startButtons.forEach((button) => {
    button.addEventListener('click', () => start(button.dataset.callMedia));
  });
  if (addButton) addButton.addEventListener('click', toggleAddPeople);
  if (addSearch) addSearch.addEventListener('input', () => {
    clearTimeout(addTimer);
    addTimer = setTimeout(loadAddPeople, 250);
  });
  if (muteButton) muteButton.addEventListener('click', toggleMute);
  if (cameraButton) cameraButton.addEventListener('click', toggleCamera);
  if (joinButton) joinButton.addEventListener('click', start);
  if (leaveButton) leaveButton.addEventListener('click', (event) => {
    event.preventDefault();
    closePanel();
  });
  if (closeButton) closeButton.addEventListener('click', closePanel);

  // In the call card the title and every control sit in one bar, as they do in
  // a one-to-one call, so Join call and Close move out of the title line. The
  // room keeps its panel exactly as it was.
  if (overlay) {
    const bar = panel.querySelector('.room-call-bar');
    if (bar) {
      if (joinButton) bar.insertBefore(joinButton, bar.firstChild);
      if (closeButton && joinButton) bar.insertBefore(closeButton, joinButton.nextSibling);
      else if (closeButton) bar.insertBefore(closeButton, bar.firstChild);
    }
  }

  // The socket may not exist yet when this file runs, so the listener is added
  // again when a call moves in.
  let listening = false;
  function listen() {
    if (listening) return;
    listening = true;
    live.on(handle);
  }
  listen();

  // A running one-to-one call moves into a new group chat: the same camera and
  // microphone carry on here, and the panel becomes the group call. The
  // one-to-one chat is not changed.
  function adopt(options) {
    const opts = options || {};
    const nextId = Number(opts.conversationId) || 0;
    const stream = opts.stream || null;
    if (!nextId || joined || !stream || !stream.getTracks().length) return false;
    conversationId = nextId;
    media = opts.media === 'audio' ? 'audio' : 'video';
    localStream = stream;
    muted = false;
    cameraOn = localStream.getVideoTracks().length > 0;
    localView = createTile(myId, 'You', true);
    localView.video.srcObject = localStream;
    localView.video.play().catch(() => { /* local preview */ });
    startMonitor(myId, localStream);
    joined = true;
    invited = false;
    listen();
    showPanel();
    render();
    setStatus('Joining the call…');
    live.send({ type: 'room_call', action: 'join', conversation_id: conversationId, media });
    startWatchdog();
    return true;
  }

  // The group call notice in assets/call-global.js joins through this panel,
  // so a member on the chat page joins without a page load.
  window.KoodbookRoomCall = {
    join: (wanted) => start(wanted === 'audio' ? 'audio' : 'video'),
    leave: () => closePanel(),
    isJoined: () => joined,
    adopt,
  };

  window.addEventListener('offline', () => {
    if (joined) endCall('You went offline, so the call ended.');
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && !panel.hidden) closePanel();
  });
});
