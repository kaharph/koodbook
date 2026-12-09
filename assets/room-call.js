// Koodbook group video calls inside a project room or a group chat.
// Signaling runs over the chat WebSocket that assets/room.js keeps open, so no
// second connection is opened. Audio and video travel peer-to-peer: every
// member connects to every other member (a mesh), which works without a media
// server. The room is kept small (config.callLimit) because each member sends
// one stream to each of the others.
document.addEventListener('DOMContentLoaded', () => {
  const panel = document.querySelector('[data-room-call]');
  const startButton = document.querySelector('[data-room-call-start]');
  const live = window.KoodbookRoomLive;
  const configEl = document.getElementById('room-config');
  if (!panel || !startButton || !configEl || !live) return;

  let config;
  try {
    config = JSON.parse(configEl.textContent || '{}');
  } catch {
    return;
  }
  const conversationId = Number(config.conversationId) || 0;
  const myId = Number(config.userId) || 0;
  if (!conversationId || !myId) return;

  const grid = panel.querySelector('[data-room-call-grid]');
  const statusEl = panel.querySelector('[data-room-call-status]');
  const closeButton = panel.querySelector('[data-room-call-close]');
  const muteButton = panel.querySelector('[data-room-call-mute]');
  const cameraButton = panel.querySelector('[data-room-call-camera]');
  const leaveButton = panel.querySelector('[data-room-call-leave]');
  const micOnIcon = panel.querySelector('[data-icon-mic]');
  const micOffIcon = panel.querySelector('[data-icon-mic-off]');
  const cameraOnIcon = panel.querySelector('[data-icon-video]');
  const cameraOffIcon = panel.querySelector('[data-icon-video-off]');

  const iceServers = Array.isArray(config.iceServers) && config.iceServers.length
    ? config.iceServers
    : [{ urls: ['stun:stun.l.google.com:19302'] }];
  const limit = Number(config.callLimit) || 6;

  const peers = new Map(); // peer id -> { pc, name, view, pending, remoteSet, state }
  let localStream = null;
  let localView = null;
  let joined = false;
  let muted = false;
  let cameraOn = true;
  let watchdog = null;

  /* ---------- status ---------- */

  function setStatus(text, isError = false) {
    if (!statusEl) return;
    statusEl.textContent = text || '';
    statusEl.classList.toggle('is-error', !!isError);
  }

  function showPanel() {
    panel.hidden = false;
    render();
    // A small panel can open below the fold; pull it into view.
    if (typeof panel.scrollIntoView === 'function') panel.scrollIntoView({ block: 'nearest' });
  }

  function paintStatus() {
    if (!joined) return;
    const total = peers.size + 1;
    setStatus(total === 1 ? 'Waiting for the team — share the room link.' : total + ' in the call');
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
    if (cameraButton) {
      cameraButton.classList.toggle('is-off', !cameraOn);
      cameraButton.setAttribute('aria-pressed', cameraOn ? 'false' : 'true');
      cameraButton.title = cameraOn ? 'Turn camera off' : 'Turn camera on';
      cameraButton.setAttribute('aria-label', cameraButton.title);
      cameraButton.hidden = !inCall || !localStream || localStream.getVideoTracks().length === 0;
    }
    if (leaveButton) leaveButton.hidden = !inCall;
    if (closeButton) closeButton.hidden = inCall;
    if (micOnIcon) micOnIcon.hidden = muted;
    if (micOffIcon) micOffIcon.hidden = !muted;
    if (cameraOnIcon) cameraOnIcon.hidden = !cameraOn;
    if (cameraOffIcon) cameraOffIcon.hidden = cameraOn;
    paintTile(localView, { muted, camera: cameraOn });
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

  async function getMedia() {
    if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
      throw new Error('mediaDevices unavailable');
    }
    try {
      return await navigator.mediaDevices.getUserMedia({ video: { width: { ideal: 640 } }, audio: true });
    } catch (error) {
      // A blocked permission is final; a missing camera falls back to voice.
      if (error && error.name === 'NotAllowedError') throw error;
      return navigator.mediaDevices.getUserMedia({ audio: true });
    }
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
    if (localStream) {
      localStream.getTracks().forEach((track) => track.stop());
      localStream = null;
    }
    if (localView) {
      localView.tile.remove();
      localView = null;
    }
    if (grid) grid.replaceChildren();
    muted = false;
    cameraOn = true;
  }

  // The call could not start or had to stop: say why, in the panel itself.
  function endCall(message) {
    teardown();
    showPanel();
    setStatus(message, true);
    render();
  }

  function closePanel() {
    teardown();
    panel.hidden = true;
    setStatus('');
    render();
  }

  async function start() {
    if (joined) return;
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
      localStream = await getMedia();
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
    joined = true;
    render();
    setStatus('Joining the call…');
    live.send({ type: 'room_call', action: 'join', conversation_id: conversationId });
    startWatchdog();
  }

  /* ---------- controls ---------- */

  function toggleMute() {
    if (!localStream) return;
    muted = !muted;
    localStream.getAudioTracks().forEach((track) => { track.enabled = !muted; });
    render();
    sendState();
  }

  function toggleCamera() {
    if (!localStream) return;
    const tracks = localStream.getVideoTracks();
    if (!tracks.length) return;
    cameraOn = !cameraOn;
    tracks.forEach((track) => { track.enabled = cameraOn; });
    render();
    sendState();
  }

  /* ---------- socket events ---------- */

  function handle(data) {
    if (!data || data.type !== 'room_call') return;
    if (Number(data.conversation_id) !== conversationId) return;

    if (data.action === 'joined') {
      // The people already in the call answer; this browser offers to each.
      (data.peers || []).forEach((peer) => offerTo(Number(peer.id), peer.name));
      sendState();
      paintStatus();
      return;
    }
    if (data.action === 'peer_joined') {
      const peer = data.peer || {};
      const id = Number(peer.id);
      if (id && id !== myId) {
        createPeer(id, peer.name);
        sendState(id);
      }
      paintStatus();
      return;
    }
    if (data.action === 'peer_left') {
      removePeer(Number(data.peer_id));
      paintStatus();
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
      return;
    }
    if (data.action === 'full') {
      endCall('The call is full (' + (data.limit || limit) + ' people). Try again when someone leaves.');
      return;
    }
    if (data.action === 'signal') onSignal(data);
  }

  startButton.addEventListener('click', start);
  if (muteButton) muteButton.addEventListener('click', toggleMute);
  if (cameraButton) cameraButton.addEventListener('click', toggleCamera);
  if (leaveButton) leaveButton.addEventListener('click', () => closePanel());
  if (closeButton) closeButton.addEventListener('click', closePanel);
  live.on(handle);

  window.addEventListener('offline', () => {
    if (joined) endCall('You went offline, so the call ended.');
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && !panel.hidden) closePanel();
  });
});
