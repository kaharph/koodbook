// Koodbook calls anywhere in the app.
// This script owns one WebSocket per page, so an incoming call rings on any
// page, not only on the chat page. Signaling goes over that socket and the audio
// and video flow peer-to-peer. The dialog markup lives in includes/call_dialog.php
// and is printed on every signed-in page by includes/footer.php.
document.addEventListener('DOMContentLoaded', () => {
  const configEl = document.getElementById('global-call-config');
  const overlay = document.querySelector('[data-call-overlay]');
  if (!configEl || !overlay) return;

  let config = null;
  try {
    config = JSON.parse(configEl.textContent || '{}');
  } catch {
    return;
  }
  const myId = Number(config.userId) || 0;
  const tokenUrl = String(config.tokenUrl || '');
  if (!myId || !tokenUrl) return;

  const iceServers = Array.isArray(config.iceServers) && config.iceServers.length
    ? config.iceServers
    : [{ urls: ['stun:stun.l.google.com:19302'] }];
  const myName = String(config.userName || 'Someone');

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

  // The group call notice is the same card, with the same buttons, as a
  // one-to-one call. It is printed on every page by includes/call_dialog.php.
  const groupOverlay = document.querySelector('[data-group-call-overlay]');
  const groupTitle = groupOverlay ? groupOverlay.querySelector('[data-group-call-title]') : null;
  const groupPlaceholder = groupOverlay ? groupOverlay.querySelector('[data-group-call-placeholder]') : null;
  const groupNote = groupOverlay ? groupOverlay.querySelector('[data-group-call-note]') : null;
  const groupJoin = groupOverlay ? groupOverlay.querySelector('[data-group-call-join]') : null;
  const groupDismiss = groupOverlay ? groupOverlay.querySelector('[data-group-call-dismiss]') : null;
  let groupInviteTimer = null;

  const IDLE = 'idle';
  const CALLING = 'calling';
  const RINGING = 'ringing';
  const CONNECTING = 'connecting';
  const ACTIVE = 'active';
  const ENDED = 'ended';
  const RING_TIMEOUT = 45000;

  let socket = null;
  let wsUrl = '';
  let token = '';
  let tokenRequest = null;
  let authenticated = false;
  let reconnectDelay = 1000;
  let reconnectTimer = null;
  let heartbeatTimer = null;
  let lastTraffic = 0;

  let pc = null;
  let localStream = null;
  let remoteStream = null;
  let callId = '';
  let state = IDLE;
  let media = 'video';
  let peerId = 0;
  let peerName = 'this developer';
  let inviteSdp = '';
  let pendingCandidates = [];
  let remoteDescriptionSet = false;
  let inviteTimer = null;
  let hideTimer = null;
  let muted = false;
  let cameraOn = true;

  /* ---------- socket ---------- */

  function send(payload) {
    if (!socket || socket.readyState !== WebSocket.OPEN) return false;
    // send() throws when the socket closes between the check and the call.
    try {
      socket.send(JSON.stringify(payload));
      return true;
    } catch {
      return false;
    }
  }

  function fetchToken() {
    if (tokenRequest) return tokenRequest;
    tokenRequest = fetch(tokenUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then((response) => (response.ok ? response.json() : null))
      .then((data) => {
        if (!data || !data.token || !data.url) return false;
        token = data.token;
        wsUrl = data.url;
        return true;
      })
      .catch(() => false)
      .finally(() => {
        tokenRequest = null;
      });
    return tokenRequest;
  }

  function connect() {
    if (socket && (socket.readyState === WebSocket.OPEN || socket.readyState === WebSocket.CONNECTING)) return;
    if (!tokenUrl) return;
    fetchToken().then((ready) => {
      if (!ready) {
        scheduleReconnect();
        return;
      }
      openSocket();
    });
  }

  function scheduleReconnect() {
    clearTimeout(reconnectTimer);
    reconnectTimer = setTimeout(connect, reconnectDelay);
    reconnectDelay = Math.min(reconnectDelay * 2, 30000);
  }

  function openSocket() {
    try {
      socket = new WebSocket(wsUrl);
    } catch {
      socket = null;
      scheduleReconnect();
      return;
    }

    socket.addEventListener('open', () => {
      send({ type: 'auth', token });
    });

    socket.addEventListener('message', (event) => {
      lastTraffic = Date.now();
      let data = null;
      try {
        data = JSON.parse(event.data);
      } catch {
        return;
      }
      handleSocket(data);
    });

    socket.addEventListener('close', () => {
      authenticated = false;
      socket = null;
      stopHeartbeat();
      // A dead socket during a call looks like a dropped network: end the call
      // and say so instead of leaving a frozen picture.
      if (state === CALLING || state === CONNECTING || state === ACTIVE) {
        hangUp('The live connection dropped, so the call ended.', state === ACTIVE || state === CALLING);
      }
      scheduleReconnect();
    });

    socket.addEventListener('error', () => {
      // The close handler runs next.
    });
  }

  // A socket can die without a close event (sleep, network switch). Ask for a
  // pong and close the socket when answers stop, so the reconnect path runs.
  function startHeartbeat() {
    stopHeartbeat();
    lastTraffic = Date.now();
    heartbeatTimer = setInterval(() => {
      if (Date.now() - lastTraffic > 45000) {
        if (socket) socket.close();
        return;
      }
      send({ type: 'ping' });
    }, 15000);
  }

  function stopHeartbeat() {
    clearInterval(heartbeatTimer);
    heartbeatTimer = null;
  }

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
    if (muteButton) {
      muteButton.hidden = !inCall;
      muteButton.classList.toggle('is-off', muted);
      muteButton.setAttribute('aria-pressed', muted ? 'true' : 'false');
      muteButton.title = muted ? 'Unmute microphone' : 'Mute microphone';
      muteButton.setAttribute('aria-label', muteButton.title);
    }
    if (cameraButton) {
      cameraButton.hidden = !inCall || media === 'audio';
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
      return 'Calls need HTTPS (or localhost). Open the site over https:// and try again.';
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
      // A blocked permission is final; a missing camera falls back to voice.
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
      if (!remoteStream) remoteStream = new MediaStream();
      remoteStream.addTrack(event.track);
      if (remoteVideo) {
        remoteVideo.srcObject = remoteStream;
        remoteVideo.play().catch(() => { /* muted-by-default remote playback */ });
        remoteVideo.hidden = event.track.kind !== 'video' && remoteStream.getVideoTracks().length === 0;
      }
      if (event.track.kind === 'video') setPlaceholder('');
    });

    pc.addEventListener('connectionstatechange', () => {
      if (!pc) return;
      if (pc.connectionState === 'connected' && (state === CONNECTING || state === CALLING)) {
        state = ACTIVE;
        setTitle(media === 'audio' ? 'Voice call with ' + peerName : 'Video call with ' + peerName);
        setNote('');
        setPlaceholder(media === 'audio' ? 'Voice call' : '');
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

  async function startCall(to, name, requestedMedia) {
    const callMedia = requestedMedia === 'audio' ? 'audio' : 'video';
    if (!to || to === myId) return;
    if (state !== IDLE) {
      // "Call ended" stays on screen for a few seconds; a Call back click then
      // starts a new call instead of doing nothing.
      if (state === ENDED) {
        clearTimeout(hideTimer);
        teardown();
      } else {
        setNote('Finish the call you are in before you call again.');
        return;
      }
    }
    if (!authenticated) {
      // The socket may still be connecting on a fresh page load.
      showOverlay();
      state = ENDED;
      setTitle('Call not started');
      setNote('The live connection is not ready yet. Wait a moment and try again.');
      setPlaceholder('');
      render();
      hideTimer = setTimeout(hideOverlay, 5000);
      return;
    }
    if (!window.isSecureContext || !navigator.mediaDevices) {
      showOverlay();
      state = ENDED;
      setTitle('Call not started');
      setNote(mediaErrorText({}));
      setPlaceholder('');
      render();
      hideTimer = setTimeout(hideOverlay, 6000);
      return;
    }

    peerId = to;
    peerName = name || 'this developer';
    callId = 'c' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
    media = callMedia;
    muted = false;
    cameraOn = true;
    state = CALLING;
    showOverlay();
    setTitle('Calling ' + peerName + '…');
    setNote('Waiting for an answer.');
    setPlaceholder('Calling…');

    try {
      localStream = await getMedia(media === 'video');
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
        // The entry in the chat names the kind of call that was started: a call
        // begun from the video button is a video call even when this device has
        // no camera to send.
        media: callMedia,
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

  function onInvite(from, data) {
    // A one-to-one call has the screen: the group notice has to go.
    hideGroupInvite();
    const offerSdp = typeof data.sdp === 'string' ? data.sdp : '';
    if (!offerSdp) return;
    if (state !== IDLE) {
      // A finished call's note must not swallow the next call.
      if (state === ENDED) {
        clearTimeout(hideTimer);
        teardown();
      } else {
        // Busy: answer immediately so the caller is not left ringing.
        send({ type: 'call', action: 'decline', to: from, call_id: String(data.call_id || '') });
        return;
      }
    }
    callId = String(data.call_id || '');
    if (!callId) return;
    peerId = from;
    peerName = String(data.from_name || 'Someone');
    media = data.media === 'audio' ? 'audio' : 'video';
    inviteSdp = offerSdp;
    state = RINGING;
    showOverlay();
    setTitle(peerName + ' is calling');
    setNote(media === 'video'
      ? 'Incoming video call. Accept to share your camera and microphone.'
      : 'Incoming voice call.');
    setPlaceholder('Incoming ' + (media === 'video' ? 'video' : 'voice') + ' call');
    // The tab may be in the background: say so in its title.
    document.title = '📞 ' + peerName + ' is calling · ' + document.title;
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
    document.title = document.title.replace(/^📞 .*? · /, '');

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
      try {
        pc.close();
      } catch {
        // already closed
      }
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
    remoteStream = null;
    if (localVideo) {
      localVideo.srcObject = null;
      localVideo.hidden = true;
    }
    pendingCandidates = [];
    remoteDescriptionSet = false;
    inviteSdp = '';
    callId = '';
    peerId = 0;
    muted = false;
    cameraOn = true;
    media = 'video';
    document.title = document.title.replace(/^📞 .*? · /, '');
  }

  function hangUp(note = '', notifyPeer = false) {
    const wasBusy = state !== IDLE || !!pc || !!localStream;
    if (notifyPeer && callId && authenticated) {
      send({ type: 'call', action: 'end', to: peerId, call_id: callId });
    }
    const keepNote = note !== '';
    teardown();
    if (keepNote) {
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
    if (callId && authenticated) {
      send({ type: 'call', action: 'decline', to: peerId, call_id: callId });
    }
    hangUp();
  }

  /* ---------- controls ---------- */

  function toggleMute() {
    if (!localStream) return;
    muted = !muted;
    localStream.getAudioTracks().forEach((track) => {
      track.enabled = !muted;
    });
    render();
  }

  function toggleCamera() {
    if (!localStream) return;
    const tracks = localStream.getVideoTracks();
    if (!tracks.length) return;
    cameraOn = !cameraOn;
    tracks.forEach((track) => {
      track.enabled = cameraOn;
    });
    if (localVideo) localVideo.classList.toggle('is-off', !cameraOn);
    render();
  }

  /* ---------- group call notices ---------- */

  function hideGroupInvite() {
    clearTimeout(groupInviteTimer);
    groupInviteTimer = null;
    if (groupOverlay) {
      groupOverlay.hidden = true;
      if (groupJoin) groupJoin.dataset.joinHere = '';
    }
  }

  // A group call started in a chat. Every member sees the same pop-up card as a
  // one-to-one call, on every page, with the same accept and decline buttons.
  function showGroupCallInvite(data) {
    if (state !== IDLE) return; // a one-to-one call already has the screen
    const previous = document.querySelector('[data-group-call-invite]');
    if (previous) previous.remove();
    let href = String(data.url || '');
    try {
      href = new URL(href, location.href).href;
    } catch { /* keep the path as sent */ }
    const isAudio = data.media === 'audio';
    const fromName = String(data.from_name || 'A member');
    const where = String(data.title || 'a group chat');
    if (data.room) {
      const toast = document.createElement('div');
      toast.className = 'alert-toast alert';
      toast.dataset.groupCallInvite = '';
      toast.dataset.conversationId = String(data.conversation_id || '');
      toast.setAttribute('role', 'status');
      const text = document.createElement('span');
      text.className = 'alert-toast-text';
      text.textContent = (data.from_name || 'A member') + ' started a group video call in '
        + (data.title || 'a group chat') + '. ';
      const link = document.createElement('a');
      link.href = href;
      link.textContent = 'Join the call';
      text.appendChild(link);
      const close = document.createElement('button');
      close.type = 'button';
      close.className = 'alert-toast-close';
      close.setAttribute('aria-label', 'Dismiss this notice');
      close.textContent = '\u00d7';
      close.addEventListener('click', () => toast.remove());
      toast.append(text, close);
      document.body.appendChild(toast);
      setTimeout(() => { toast.remove(); }, 30000);
      return;
    }
    if (!groupOverlay) return;
    // On the chat page the call panel is already open: the notice then joins
    // there, without a page load.
    let onThisChat = false;
    const roomEl = document.getElementById('room-config');
    if (roomEl) {
      try {
        const room = JSON.parse(roomEl.textContent || '{}');
        onThisChat = Number(room.conversationId) === Number(data.conversation_id);
      } catch { /* not this page's chat */ }
    }
    const roomCall = window.KoodbookRoomCall;
    if (onThisChat && roomCall && roomCall.isJoined()) return;

    groupOverlay.dataset.conversationId = String(data.conversation_id || '');
    if (groupTitle) groupTitle.textContent = isAudio ? 'Group voice call' : 'Group video call';
    if (groupPlaceholder) {
      groupPlaceholder.textContent = fromName + ' started a group '
        + (isAudio ? 'voice' : 'video') + ' call in ' + where + '.';
      groupPlaceholder.hidden = false;
    }
    if (groupNote) {
      groupNote.textContent = onThisChat
        ? 'Accept to join the call in this chat.'
        : 'Accept to open the chat and join the call.';
      groupNote.hidden = false;
    }
    if (groupJoin) {
      groupJoin.href = href;
      groupJoin.dataset.joinMedia = isAudio ? 'audio' : 'video';
      groupJoin.dataset.joinHere = onThisChat && roomCall ? '1' : '';
    }
    groupOverlay.hidden = false;
    clearTimeout(groupInviteTimer);
    groupInviteTimer = setTimeout(hideGroupInvite, 30000);
  }

  /* ---------- socket events ---------- */

  function handleSocket(data) {
    if (!data || typeof data !== 'object') return;

    if (data.type === 'auth') {
      authenticated = true;
      reconnectDelay = 1000;
      startHeartbeat();
      return;
    }
    if (data.type === 'pong') {
      lastTraffic = Date.now();
      return;
    }
    if (data.type === 'error') {
      if (data.message) setNote(data.message);
      return;
    }
    if (data.type === 'room_call' && data.action === 'invite') {
      showGroupCallInvite(data);
      return;
    }
    if (data.type === 'room_call' && data.action === 'ended') {
      // The call is over: a card still open for it must not invite anyone in.
      const endedId = String(data.conversation_id || '');
      if (groupOverlay && !groupOverlay.hidden
          && groupOverlay.dataset.conversationId === endedId) {
        hideGroupInvite();
      }
      document.querySelectorAll('[data-group-call-invite]').forEach((toast) => {
        if (toast.dataset.conversationId === endedId) toast.remove();
      });
      return;
    }
    if (data.type !== 'call') return;

    // Another tab of this account answered, declined or ended the call. Stop
    // ringing here so one answer wins everywhere.
    if (data.action === 'answered_elsewhere'
        || data.action === 'declined_elsewhere'
        || data.action === 'ended_elsewhere') {
      if (state !== RINGING) return;
      if (data.call_id && data.call_id !== callId) return;
      hangUp(data.action === 'answered_elsewhere' ? 'Answered in another tab.'
        : data.action === 'declined_elsewhere' ? 'Declined in another tab.'
        : 'The call ended before you answered.');
      return;
    }

    const from = Number(data.from) || 0;
    if (!from || from === myId) return;
    if (data.action === 'invite') {
      onInvite(from, data);
      return;
    }
    if (from !== peerId) return;
    if (!callId || (data.call_id && data.call_id !== callId)) return;
    if (data.action === 'accept') onAccepted(data);
    else if (data.action === 'signal') onCandidate(data);
    else if (data.action === 'decline') hangUp(peerName + ' declined the call.');
    else if (data.action === 'end') hangUp(peerName + ' ended the call.');
  }

  /* ---------- buttons ---------- */

  // "Start a video call" on the chat page, and "Call back" on an old call entry.
  document.addEventListener('click', (event) => {
    if (!(event.target instanceof Element)) return;
    const trigger = event.target.closest('[data-call-start], [data-voice-call-start], [data-call-back]');
    if (!trigger) return;
    event.preventDefault();
    const messagingEl = document.getElementById('messaging-config');
    if (!messagingEl) return;
    let chat = null;
    try {
      chat = JSON.parse(messagingEl.textContent || '{}');
    } catch {
      return;
    }
    const to = Number(chat.peerId) || 0;
    if (!to) return;
    const isAudio = (trigger.dataset && trigger.dataset.callMedia === 'audio')
      || trigger.hasAttribute('data-voice-call-start');
    const callMedia = isAudio ? 'audio' : 'video';
    startCall(to, String(chat.peerName || 'this developer'), callMedia);
  });

  // The group notice: join in place on the chat page, or follow the link to the
  // conversation and let it join there.
  if (groupDismiss) groupDismiss.addEventListener('click', hideGroupInvite);
  if (groupJoin) groupJoin.addEventListener('click', (event) => {
    const roomCall = window.KoodbookRoomCall;
    if (groupJoin.dataset.joinHere !== '1' || !roomCall || typeof roomCall.join !== 'function') return;
    event.preventDefault();
    const wanted = groupJoin.dataset.joinMedia === 'audio' ? 'audio' : 'video';
    hideGroupInvite();
    roomCall.join(wanted);
  });
  if (groupOverlay) {
    groupOverlay.addEventListener('click', (event) => {
      if (event.target === groupOverlay) hideGroupInvite();
    });
  }
  if (acceptButton) acceptButton.addEventListener('click', acceptCall);
  if (declineButton) declineButton.addEventListener('click', declineCall);
  if (hangupButton) hangupButton.addEventListener('click', () => hangUp('', true));
  if (muteButton) muteButton.addEventListener('click', toggleMute);
  if (cameraButton) cameraButton.addEventListener('click', toggleCamera);
  overlay.addEventListener('click', (event) => {
    if (event.target === overlay && (state === ENDED || state === IDLE)) hideOverlay();
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && groupOverlay && !groupOverlay.hidden) {
      hideGroupInvite();
      return;
    }
    if (event.key !== 'Escape' || overlay.hidden) return;
    if (state === RINGING) declineCall();
    else if (state === CALLING || state === CONNECTING || state === ACTIVE) hangUp('', true);
    else hideOverlay();
  });

  window.addEventListener('offline', () => {
    if (state === CALLING || state === CONNECTING || state === ACTIVE) {
      hangUp('You went offline, so the call ended.');
    }
  });

  // Other scripts may start a call (for example a future call button in a list).
  window.KoodbookCall = {
    start: (to, name, media) => startCall(Number(to) || 0, String(name || 'this developer'), media),
    isBusy: () => state !== IDLE,
    isLive: () => authenticated,
    userName: myName,
  };

  connect();
});
