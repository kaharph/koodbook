// Koodbook 1:1 video calls.
// Signaling uses the chat WebSocket opened by messages.js (window.KoodbookMessaging);
// audio and video travel peer-to-peer over WebRTC. When the socket is not live
// the call button explains that instead of starting a call that cannot ring.
document.addEventListener('DOMContentLoaded', () => {
  const configEl = document.getElementById('messaging-config');
  const overlay = document.querySelector('[data-call-overlay]');
  const startButton = document.querySelector('[data-call-start]');
  if (!configEl || !overlay || !startButton) return;

  let config = null;
  try {
    config = JSON.parse(configEl.textContent || '{}');
  } catch {
    return;
  }
  if (!config.peerId) return;

  const api = window.KoodbookMessaging;
  if (!api || typeof api.send !== 'function' || typeof api.onMessage !== 'function') return;

  const peerId = Number(config.peerId);
  const peerName = String(config.peerName || 'this developer');
  const iceServers = Array.isArray(config.callIceServers) && config.callIceServers.length
    ? config.callIceServers
    : [{ urls: ['stun:stun.l.google.com:19302'] }];

  const remoteVideo = overlay.querySelector('[data-call-remote]');
  const localVideo = overlay.querySelector('[data-call-local]');
  const titleEl = overlay.querySelector('[data-call-title]');
  const noteEl = overlay.querySelector('[data-call-note]');
  const placeholder = overlay.querySelector('[data-call-placeholder]');
  const acceptButton = overlay.querySelector('[data-call-accept]');
  const declineButton = overlay.querySelector('[data-call-decline]');
  const hangupButton = overlay.querySelector('[data-call-hangup]');
  const muteButton = overlay.querySelector('[data-call-mute]');
  const cameraButton = overlay.querySelector('[data-call-camera]');
  const micOnIcon = overlay.querySelector('[data-icon-mic]');
  const micOffIcon = overlay.querySelector('[data-icon-mic-off]');
  const cameraOnIcon = overlay.querySelector('[data-icon-video]');
  const cameraOffIcon = overlay.querySelector('[data-icon-video-off]');

  const IDLE = 'idle';
  const CALLING = 'calling';
  const RINGING = 'ringing';
  const CONNECTING = 'connecting';
  const ACTIVE = 'active';
  const ENDED = 'ended';
  const RING_TIMEOUT = 45000;

  let pc = null;
  let localStream = null;
  let callId = '';
  let state = IDLE;
  let media = 'video';
  let pendingCandidates = [];
  let remoteDescriptionSet = false;
  let inviteTimer = null;
  let hideTimer = null;
  let inviteSdp = '';
  let muted = false;
  let cameraOn = true;

  /* ---------- overlay ---------- */

  function setTitle(text) {
    if (titleEl) titleEl.textContent = text || '';
  }

  function setNote(text) {
    if (!noteEl) return;
    noteEl.textContent = text || '';
    noteEl.hidden = !text;
  }

  function setPlaceholder(text) {
    if (!placeholder) return;
    placeholder.textContent = text || '';
    placeholder.hidden = !text;
  }

  function render() {
    const ringing = state === RINGING;
    const inCall = state === CALLING || state === CONNECTING || state === ACTIVE;
    if (acceptButton) acceptButton.hidden = !ringing;
    if (declineButton) declineButton.hidden = !ringing;
    if (hangupButton) hangupButton.hidden = !inCall;
    if (muteButton) muteButton.hidden = !inCall;
    if (cameraButton) cameraButton.hidden = !inCall || media === 'audio';
    if (muteButton) {
      muteButton.classList.toggle('is-off', muted);
      muteButton.setAttribute('aria-pressed', muted ? 'true' : 'false');
      muteButton.title = muted ? 'Unmute microphone' : 'Mute microphone';
      muteButton.setAttribute('aria-label', muteButton.title);
    }
    if (cameraButton) {
      cameraButton.classList.toggle('is-off', !cameraOn);
      cameraButton.setAttribute('aria-pressed', cameraOn ? 'false' : 'true');
      cameraButton.title = cameraOn ? 'Turn camera off' : 'Turn camera on';
      cameraButton.setAttribute('aria-label', cameraButton.title);
    }
    if (micOnIcon) micOnIcon.hidden = muted;
    if (micOffIcon) micOffIcon.hidden = !muted;
    if (cameraOnIcon) cameraOnIcon.hidden = !cameraOn;
    if (cameraOffIcon) cameraOffIcon.hidden = cameraOn;
  }

  function showOverlay() {
    clearTimeout(hideTimer);
    hideTimer = null;
    overlay.hidden = false;
    render();
  }

  function hideOverlay() {
    clearTimeout(hideTimer);
    hideTimer = null;
    overlay.hidden = true;
    state = IDLE;
    setTitle('');
    setNote('');
    setPlaceholder('');
    render();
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
    return 'Camera and microphone could not be started.';
  }

  async function getMedia(wantVideo) {
    if (!navigator.mediaDevices || typeof navigator.mediaDevices.getUserMedia !== 'function') {
      throw new Error('mediaDevices unavailable');
    }
    if (!wantVideo) return navigator.mediaDevices.getUserMedia({ audio: true });
    try {
      return await navigator.mediaDevices.getUserMedia({ video: { width: { ideal: 640 } }, audio: true });
    } catch (error) {
      // Permission problems are final; a missing camera falls back to voice.
      if (error && error.name === 'NotAllowedError') throw error;
      return navigator.mediaDevices.getUserMedia({ audio: true });
    }
  }

  function attachLocal() {
    if (!localVideo || !localStream) return;
    localVideo.srcObject = localStream;
    localVideo.hidden = localStream.getVideoTracks().length === 0;
    localVideo.play().catch(() => { /* autoplay can wait for a tap */ });
  }

  /* ---------- peer connection ---------- */

  function send(payload) {
    if (!api.isLive()) return false;
    return api.send(payload);
  }

  function createPeer() {
    pc = new RTCPeerConnection({ iceServers });

    pc.addEventListener('icecandidate', (event) => {
      if (!event.candidate) return;
      send({
        type: 'call',
        action: 'signal',
        to: peerId,
        call_id: callId,
        payload: {
          candidate: event.candidate.candidate,
          sdpMid: event.candidate.sdpMid,
          sdpMLineIndex: event.candidate.sdpMLineIndex,
        },
      });
    });

    pc.addEventListener('track', (event) => {
      const stream = event.streams[0] || new MediaStream([event.track]);
      if (remoteVideo) {
        remoteVideo.srcObject = stream;
        remoteVideo.hidden = false;
        remoteVideo.play().catch(() => { /* muted-by-default remote playback */ });
      }
      if (event.track.kind === 'video') setPlaceholder('');
    });

    pc.addEventListener('connectionstatechange', () => {
      if (!pc) return;
      if (pc.connectionState === 'connected' && (state === CONNECTING || state === CALLING)) {
        state = ACTIVE;
        setTitle(media === 'audio' ? 'Voice call with ' + peerName : 'Video call with ' + peerName);
        setNote('');
        setPlaceholder('');
        render();
      }
      if (pc.connectionState === 'failed') {
        hangUp('The call could not connect. A TURN relay may be needed on this network.', true);
      }
    });

    if (localStream) {
      localStream.getTracks().forEach((track) => pc.addTrack(track, localStream));
    }
    return pc;
  }

  async function flushCandidates() {
    const queued = pendingCandidates;
    pendingCandidates = [];
    for (const candidate of queued) {
      try {
        await pc.addIceCandidate(candidate);
      } catch {
        // A candidate that arrives after a hang-up is harmless.
      }
    }
  }

  /* ---------- call lifecycle ---------- */

  async function startCall() {
    if (state !== IDLE) return;
    if (!api.isLive()) {
      setStatusMessage('Calls need the live connection. Wait for "Live — messages arrive instantly" and try again.');
      return;
    }
    if (!window.isSecureContext || !navigator.mediaDevices) {
      setStatusMessage('Video calls need HTTPS (or localhost). Open the site over https:// and try again.');
      return;
    }

    callId = 'c' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
    media = 'video';
    muted = false;
    cameraOn = true;
    state = CALLING;
    showOverlay();
    setTitle('Calling ' + peerName + '…');
    setNote('Waiting for an answer.');
    setPlaceholder('Calling…');

    try {
      localStream = await getMedia(true);
    } catch (error) {
      hangUp(mediaErrorText(error));
      return;
    }
    if (state !== CALLING) {
      teardown();
      return;
    }
    if (localStream.getVideoTracks().length === 0) media = 'audio';
    attachLocal();
    createPeer();

    try {
      const offer = await pc.createOffer();
      await pc.setLocalDescription(offer);
      const sent = send({
        type: 'call',
        action: 'invite',
        to: peerId,
        call_id: callId,
        media,
        sdp: pc.localDescription ? pc.localDescription.sdp : offer.sdp,
      });
      if (!sent) {
        hangUp('The live connection dropped before the call could ring.');
        return;
      }
    } catch {
      hangUp('The call could not be started.');
      return;
    }

    inviteTimer = setTimeout(() => {
      if (state === CALLING) hangUp('No answer from ' + peerName + '.', true);
    }, RING_TIMEOUT);
  }

  function onInvite(data) {
    if (state !== IDLE) {
      // Busy: answer immediately so the caller is not left ringing.
      send({ type: 'call', action: 'decline', to: peerId, call_id: data.call_id });
      return;
    }
    callId = String(data.call_id || '');
    if (!callId) return;
    media = data.media === 'audio' ? 'audio' : 'video';
    state = RINGING;
    showOverlay();
    setTitle(peerName + ' is calling');
    setNote(media === 'video' ? 'Incoming video call. Accept to share your camera and microphone.' : 'Incoming voice call.');
    setPlaceholder('Incoming ' + (media === 'video' ? 'video' : 'voice') + ' call');
    inviteTimer = setTimeout(() => {
      if (state === RINGING) {
        send({ type: 'call', action: 'decline', to: peerId, call_id: callId });
        hangUp('Missed call from ' + peerName + '.');
      }
    }, RING_TIMEOUT);
  }

  async function acceptCall() {
    if (state !== RINGING) return;
    clearTimeout(inviteTimer);
    inviteTimer = null;
    const offerSdp = inviteSdp;
    inviteSdp = '';
    state = CONNECTING;
    render();
    setTitle('Connecting to ' + peerName + '…');
    setNote('Allow camera and microphone if your browser asks.');
    setPlaceholder('Connecting…');

    try {
      localStream = await getMedia(media === 'video');
      if (localStream.getVideoTracks().length === 0) media = 'audio';
      attachLocal();
      createPeer();
      await pc.setRemoteDescription({ type: 'offer', sdp: offerSdp });
      remoteDescriptionSet = true;
      await flushCandidates();
      const answer = await pc.createAnswer();
      await pc.setLocalDescription(answer);
      send({
        type: 'call',
        action: 'accept',
        to: peerId,
        call_id: callId,
        media,
        sdp: pc.localDescription ? pc.localDescription.sdp : answer.sdp,
      });
      render();
    } catch (error) {
      send({ type: 'call', action: 'decline', to: peerId, call_id: callId });
      hangUp(error && error.name ? mediaErrorText(error) : 'The call could not be answered.');
    }
  }

  async function onAccepted(data) {
    if (!pc || state === IDLE) return;
    clearTimeout(inviteTimer);
    inviteTimer = null;
    state = CONNECTING;
    render();
    setTitle('Connecting to ' + peerName + '…');
    setNote('');
    try {
      await pc.setRemoteDescription({ type: 'answer', sdp: data.sdp });
      remoteDescriptionSet = true;
      await flushCandidates();
    } catch {
      hangUp('The call could not be connected.');
    }
  }

  async function onCandidate(data) {
    const payload = data.payload || {};
    if (!payload.candidate) return;
    const candidate = {
      candidate: payload.candidate,
      sdpMid: payload.sdpMid === undefined ? null : payload.sdpMid,
      sdpMLineIndex: payload.sdpMLineIndex === undefined ? null : payload.sdpMLineIndex,
    };
    if (!pc || !remoteDescriptionSet) {
      pendingCandidates.push(candidate);
      return;
    }
    try {
      await pc.addIceCandidate(candidate);
    } catch {
      // Late or duplicate candidates are safe to ignore.
    }
  }

  function teardown() {
    clearTimeout(inviteTimer);
    inviteTimer = null;
    if (pc) {
      try { pc.close(); } catch { /* already closed */ }
      pc = null;
    }
    if (localStream) {
      localStream.getTracks().forEach((track) => track.stop());
      localStream = null;
    }
    if (remoteVideo) {
      remoteVideo.srcObject = null;
      remoteVideo.hidden = true;
    }
    if (localVideo) {
      localVideo.srcObject = null;
      localVideo.hidden = true;
    }
    pendingCandidates = [];
    remoteDescriptionSet = false;
    inviteSdp = '';
    callId = '';
    muted = false;
    cameraOn = true;
    media = 'video';
  }

  function hangUp(note = '', notifyPeer = false) {
    const wasBusy = state !== IDLE || !!pc || !!localStream;
    if (notifyPeer && callId && api.isLive()) {
      api.send({ type: 'call', action: 'end', to: peerId, call_id: callId });
    }
    teardown();
    if (note) {
      state = ENDED;
      showOverlay();
      setTitle('Call ended');
      setNote(note);
      setPlaceholder('');
      render();
      hideTimer = setTimeout(hideOverlay, 5000);
      return;
    }
    if (wasBusy) hideOverlay();
  }

  function declineCall() {
    if (callId && api.isLive()) {
      api.send({ type: 'call', action: 'decline', to: peerId, call_id: callId });
    }
    hangUp();
  }

  function setStatusMessage(text) {
    const status = document.querySelector('[data-connection-status]');
    if (!status) return;
    status.textContent = text;
    status.dataset.state = 'error';
  }

  /* ---------- controls ---------- */

  function toggleMute() {
    if (!localStream) return;
    muted = !muted;
    localStream.getAudioTracks().forEach((track) => { track.enabled = !muted; });
    render();
  }

  function toggleCamera() {
    if (!localStream) return;
    const tracks = localStream.getVideoTracks();
    if (!tracks.length) return;
    cameraOn = !cameraOn;
    tracks.forEach((track) => { track.enabled = cameraOn; });
    if (localVideo) localVideo.classList.toggle('is-off', !cameraOn);
    render();
  }

  startButton.addEventListener('click', startCall);

  // "Call back" on a call entry in the thread starts a fresh call to the same
  // person. Delegated, because the entries are added after the page loads.
  document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target.closest('[data-call-back]') : null;
    if (!target) return;
    event.preventDefault();
    startCall();
  });
  if (acceptButton) acceptButton.addEventListener('click', acceptCall);
  if (declineButton) declineButton.addEventListener('click', declineCall);
  if (hangupButton) hangupButton.addEventListener('click', () => hangUp('', true));
  if (muteButton) muteButton.addEventListener('click', toggleMute);
  if (cameraButton) cameraButton.addEventListener('click', toggleCamera);
  overlay.addEventListener('click', (event) => {
    if (event.target === overlay && (state === ENDED || state === IDLE)) hideOverlay();
  });
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || overlay.hidden) return;
    if (state === RINGING) declineCall();
    else if (state === CALLING || state === CONNECTING || state === ACTIVE) hangUp('', true);
    else hideOverlay();
  });

  // The socket closing mid-call is what a dropped network looks like.
  window.addEventListener('offline', () => {
    if (state === CALLING || state === CONNECTING || state === ACTIVE) hangUp('You went offline, so the call ended.');
  });

  api.onMessage((data) => {
    if (!data || data.type !== 'call' || Number(data.from) !== peerId) return;
    if (data.action === 'invite') {
      inviteSdp = typeof data.sdp === 'string' ? data.sdp : '';
      if (!inviteSdp) return;
      onInvite(data);
      return;
    }
    if (!callId || data.call_id !== callId) return;
    if (data.action === 'accept') onAccepted(data);
    else if (data.action === 'signal') onCandidate(data);
    else if (data.action === 'decline') hangUp(peerName + ' declined the call.');
    else if (data.action === 'end') hangUp(peerName + ' ended the call.');
  });
});
