// Koodbook live messaging: WebSocket delivery with a polling fallback.
// Without JavaScript (or with the socket down) the page's normal POST form
// still sends messages; this only adds live updates on top.
document.addEventListener('DOMContentLoaded', () => {
  const configEl = document.getElementById('messaging-config');
  if (!configEl) return;

  let config;
  try {
    config = JSON.parse(configEl.textContent || '{}');
  } catch {
    return;
  }
  if (!config.peerId) return;

  const thread = document.querySelector('[data-message-thread]');
  const form = document.querySelector('[data-message-form]');
  const input = form ? form.querySelector('textarea[name="body"]') : null;
  const fileInput = form ? form.querySelector('input[type="file"]') : null;
  const typingEl = document.querySelector('[data-typing]');
  const statusEl = document.querySelector('[data-connection-status]');
  const presenceDot = document.querySelector('[data-peer-presence]');
  const statusText = document.querySelector('[data-peer-status-text]');
  const badge = document.querySelector('[data-message-badge]');
  const replyBar = document.querySelector('[data-reply-bar]');
  const replyInput = form ? form.querySelector('[data-reply-input]') : null;

  if (!thread || !form || !input) return;

  // Reactions live in assets/reactions.js, shared with project rooms. The
  // fallback keeps chat working if that script ever fails to load.
  const reactions = window.KoodbookReactions
    || { chips: () => null, picker: () => null, apply: () => {}, bindClick: () => {} };

  // Staged files and voice recording live in assets/composer.js.
  if (window.KoodbookComposer) window.KoodbookComposer.enhance(form);
  if (window.KoodbookEmoji) window.KoodbookEmoji.enhance(form);

  const online = new Set();
  let socket = null;
  let authenticated = false;
  let reconnectDelay = 1000;
  let reconnectTimer = null;
  let pollTimer = null;
  let lastId = Number(config.lastMessageId) || 0;
  let typingHideTimer = null;
  let lastTypingSent = 0;
  let replyPollTimer = null;
  let heartbeatTimer = null;
  let lastTraffic = 0;
  let tokenRequest = null;

  // Small surface for other page scripts that need the same socket without
  // opening a second one. Calls use assets/call-global.js and its own socket.
  const socketHandlers = new Set();
  window.KoodbookMessaging = {
    isLive: () => authenticated && !!socket && socket.readyState === WebSocket.OPEN,
    send: (payload) => sendSocket(payload),
    onMessage: (handler) => {
      socketHandlers.add(handler);
      return () => socketHandlers.delete(handler);
    },
    peerOnline: () => online.has(Number(config.peerId)),
  };

  // A socket can die without a close event (sleep, network switch), leaving the
  // page believing it is live while polling is stopped. Ask for a pong, and
  // close the socket when answers stop so the reconnect path runs.
  function startHeartbeat() {
    stopHeartbeat();
    lastTraffic = Date.now();
    heartbeatTimer = setInterval(() => {
      if (Date.now() - lastTraffic > 45000) {
        if (socket) socket.close();
        return;
      }
      sendSocket({ type: 'ping' });
      // Attachments are uploaded over HTTP, not the socket, so catch them up.
      poll(true);
    }, 15000);
  }

  function stopHeartbeat() {
    if (!heartbeatTimer) return;
    clearInterval(heartbeatTimer);
    heartbeatTimer = null;
  }

  function setStatus(text, state) {
    if (!statusEl) return;
    statusEl.textContent = text;
    statusEl.dataset.state = state;
  }

  function setPeerOnline(isOnline) {
    if (presenceDot) presenceDot.classList.toggle('is-online', isOnline);
    if (statusText) statusText.textContent = isOnline ? 'Online' : 'Offline';
  }

  function formatTime(createdAt) {
    // MySQL returns "YYYY-MM-DD HH:MM:SS" in the site timezone.
    return typeof createdAt === 'string' && createdAt.length >= 16 ? createdAt.slice(11, 16) : '';
  }

  function reportHref(id) {
    const back = location.pathname.split('/').pop() + location.search;
    return 'report.php?type=message&id=' + encodeURIComponent(id) + '&return=' + encodeURIComponent(back);
  }

  function scrollToLatest() {
    thread.scrollTop = thread.scrollHeight;
  }

  let jumpTimer = null;
  // Clicking a reply quote jumps to the message it answers and marks it briefly.
  function jumpToMessage(id) {
    if (!id) return;
    const row = thread.querySelector('[data-message-id="' + id + '"]');
    if (!row) return;
    const rowRect = row.getBoundingClientRect();
    const threadRect = thread.getBoundingClientRect();
    const target = thread.scrollTop + rowRect.top - threadRect.top - (thread.clientHeight - rowRect.height) / 2;
    const reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    thread.scrollTo({ top: Math.max(0, target), behavior: reduce ? 'auto' : 'smooth' });
    thread.querySelectorAll('.message-row.is-jump-target').forEach((el) => el.classList.remove('is-jump-target'));
    row.classList.add('is-jump-target');
    clearTimeout(jumpTimer);
    jumpTimer = setTimeout(() => row.classList.remove('is-jump-target'), 2000);
  }

  function moveSeenMarker() {
    document.querySelectorAll('[data-seen]').forEach((el) => el.remove());
    const mine = thread.querySelectorAll('.message-row.from-me');
    const last = mine[mine.length - 1];
    if (!last) return;
    const meta = last.querySelector('.message-meta');
    if (!meta) return;
    const seen = document.createElement('span');
    seen.className = 'message-seen';
    seen.dataset.seen = '';
    seen.textContent = 'Seen';
    meta.appendChild(seen);
  }

  /* ---------- replies, forwarding and deletion ---------- */

  // A chat message can end with a GIPHY GIF on its own line: the bubble shows
  // the image and previews show the caption (or "GIF") instead of the URL.
  const GIF_LINE = /(https:\/\/(?:[a-z0-9-]+\.)*giphy\.com\/\S+)\s*$/i;
  function splitGif(body) {
    const text = typeof body === 'string' ? body : '';
    const match = text.match(GIF_LINE);
    if (!match) return { text: text.trim(), gif: '' };
    return { text: text.slice(0, match.index).trim(), gif: match[1] };
  }

  function replySnippet(message) {
    const parts = splitGif(message.body);
    const body = parts.text;
    if (body) return body.length > 80 ? body.slice(0, 80) + '…' : body;
    if (parts.gif) return 'GIF';
    return message.attachment_html ? 'Attachment' : '';
  }

  // The quote at the top of a reply: label, quoted sender and a muted preview
  // of the text, photo, voice note or file it points at.
  function makeReplyQuote(reply, mine) {
    const quote = document.createElement('button');
    quote.type = 'button';
    quote.className = 'message-reply';
    quote.dataset.replyId = reply.id;
    quote.title = 'Go to the original message';
    quote.setAttribute('aria-label', 'Go to the original message' + (reply.sender_name ? ' from ' + reply.sender_name : ''));
    const label = document.createElement('span');
    label.className = 'message-reply-label';
    label.textContent = (mine ? 'You reply to ' : 'Reply to ') + (reply.sender_name || 'this message');
    const preview = document.createElement('span');
    preview.className = 'message-reply-preview';
    if (reply.deleted) {
      const gone = document.createElement('span');
      gone.className = 'message-reply-text';
      gone.textContent = 'Deleted message';
      preview.appendChild(gone);
    } else {
      if (reply.attachment_kind === 'image' && reply.attachment_url) {
        const thumb = document.createElement('img');
        thumb.className = 'message-reply-thumb';
        thumb.src = reply.attachment_url;
        thumb.alt = reply.attachment_name || 'Photo';
        thumb.loading = 'lazy';
        preview.appendChild(thumb);
      } else if (reply.attachment_kind === 'audio' || reply.attachment_kind === 'video' || reply.attachment_kind === 'file') {
        const kind = document.createElement('span');
        kind.className = 'message-reply-kind';
        kind.textContent = reply.attachment_kind === 'audio' ? 'Voice message'
          : reply.attachment_kind === 'video' ? 'Video'
          : (reply.attachment_name || 'Attachment');
        preview.appendChild(kind);
      }
      if (reply.text) {
        const text = document.createElement('span');
        text.className = 'message-reply-text';
        text.textContent = reply.text;
        preview.appendChild(text);
      }
    }
    quote.append(label, preview);
    return quote;
  }

  // Small icons for the hover-only action row; assets/message-actions.js opens
  // the menu they sit in.
  const ACTION_ICONS = {
    more: '<svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="1.7"/><circle cx="12" cy="12" r="1.7"/><circle cx="19" cy="12" r="1.7"/></svg>',
    react: '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8.3 14.1a4.3 4.3 0 0 0 7.4 0"/><circle cx="9.2" cy="9.8" r=".5"/><circle cx="14.8" cy="9.8" r=".5"/></svg>',
    forward: '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.6 13.5 6.8 4M15.4 6.5l-6.8 4"/></svg>',
  };

  function makeActions(message) {
    if (!message.id || message.deleted) return null;
    const wrap = document.createElement('span');
    wrap.className = 'message-actions';

    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'message-action-icon message-actions-toggle';
    toggle.dataset.actionsToggle = '';
    toggle.title = 'Message options';
    toggle.setAttribute('aria-label', 'Message options');
    toggle.setAttribute('aria-haspopup', 'menu');
    toggle.setAttribute('aria-expanded', 'false');
    toggle.innerHTML = ACTION_ICONS.more;
    wrap.appendChild(toggle);

    const react = document.createElement('button');
    react.type = 'button';
    react.className = 'message-action-icon';
    react.dataset.react = message.id;
    react.setAttribute('aria-expanded', 'false');
    react.title = 'React';
    react.setAttribute('aria-label', 'React');
    react.innerHTML = ACTION_ICONS.react;
    wrap.appendChild(react);

    const forward = document.createElement('a');
    forward.className = 'message-action-icon';
    forward.href = 'forward.php?id=' + encodeURIComponent(message.id) + '&with=' + encodeURIComponent(config.peerId);
    forward.title = 'Forward';
    forward.setAttribute('aria-label', 'Forward');
    forward.innerHTML = ACTION_ICONS.forward;
    wrap.appendChild(forward);

    const menu = document.createElement('span');
    menu.className = 'message-actions-menu';
    menu.dataset.actionsMenu = '';
    menu.setAttribute('role', 'menu');
    menu.hidden = true;

    const reply = document.createElement('button');
    reply.type = 'button';
    reply.className = 'message-menu-item';
    reply.setAttribute('role', 'menuitem');
    reply.dataset.reply = message.id;
    reply.dataset.replyName = message.sender_name || '';
    reply.dataset.replySnippet = replySnippet(message);
    const replyParts = splitGif(message.body);
    reply.dataset.replyText = replyParts.text.slice(0, 90) || (replyParts.gif ? 'GIF' : '');
    const replyAttachment = (message.attachments || [])[0] || null;
    reply.dataset.replyKind = message.attachment_kind || '';
    reply.dataset.replyThumb = message.attachment_kind === 'image' && replyAttachment ? replyAttachment.url : '';
    reply.dataset.replyFile = replyAttachment ? (replyAttachment.name || '') : '';
    reply.textContent = 'Reply';
    menu.appendChild(reply);

    if (Number(message.sender_id) === Number(config.userId)) {
      const csrf = document.querySelector('meta[name="csrf-token"]');
      const deleteForm = document.createElement('form');
      deleteForm.className = 'message-action-form';
      deleteForm.method = 'post';
      deleteForm.action = 'message_action.php';
      deleteForm.dataset.deleteForm = '';
      deleteForm.dataset.confirm = 'Delete this message for everyone? It cannot be undone.';
      deleteForm.innerHTML = '<input type="hidden" name="csrf_token" value="' + (csrf ? csrf.content : '') + '">'
        + '<input type="hidden" name="action" value="delete">'
        + '<input type="hidden" name="message_id" value="' + Number(message.id) + '">'
        + '<input type="hidden" name="with" value="' + Number(config.peerId) + '">';
      const remove = document.createElement('button');
      remove.type = 'submit';
      remove.className = 'message-menu-item message-menu-danger';
      remove.setAttribute('role', 'menuitem');
      remove.textContent = 'Delete';
      deleteForm.appendChild(remove);
      menu.appendChild(deleteForm);
    } else {
      const report = document.createElement('a');
      report.className = 'message-menu-item';
      report.setAttribute('role', 'menuitem');
      report.href = reportHref(message.id);
      report.textContent = 'Report';
      menu.appendChild(report);
    }
    wrap.appendChild(menu);

    const palette = reactions.picker();
    if (palette) wrap.appendChild(palette);
    return wrap;
  }

  function markDeleted(id) {
    const row = thread.querySelector('[data-message-id="' + id + '"]');
    if (row) {
      const bubble = row.querySelector('.message-bubble');
      if (bubble) {
        bubble.textContent = '';
        const gone = document.createElement('em');
        gone.className = 'message-deleted';
        gone.textContent = 'This message was deleted';
        bubble.appendChild(gone);
      }
      row.querySelectorAll('.message-actions').forEach((el) => el.remove());
      const chips = row.querySelector('.message-reactions');
      if (chips) chips.remove();
    }
    // Quotes of this message elsewhere in the thread lose their text too.
    thread.querySelectorAll('[data-reply-id="' + id + '"]').forEach((quote) => {
      const preview = quote.querySelector('.message-reply-preview');
      if (!preview) return;
      preview.textContent = '';
      const gone = document.createElement('span');
      gone.className = 'message-reply-text';
      gone.textContent = 'Deleted message';
      preview.appendChild(gone);
    });
    // A reply being drafted to this message can no longer be sent.
    if (replyInput && Number(replyInput.value) === Number(id)) cancelReply();
  }

  function applyDeleted(ids) {
    (ids || []).forEach((id) => markDeleted(Number(id)));
  }

  // The bar mirrors the quote a sent reply carries: a label, then the photo,
  // a voice-note/file label, or the text it pointed at.
  function fillReplyBar(data) {
    if (!replyBar) return;
    const labelEl = replyBar.querySelector('.message-reply-label');
    if (labelEl) labelEl.textContent = 'You reply to ' + (data.replyName || 'this message');
    const previewEl = replyBar.querySelector('[data-reply-bar-preview]');
    if (!previewEl) return;
    previewEl.textContent = '';
    const kind = data.replyKind || '';
    if (kind === 'image' && data.replyThumb) {
      const thumb = document.createElement('img');
      thumb.className = 'message-reply-thumb';
      thumb.src = data.replyThumb;
      thumb.alt = data.replyFile || 'Photo';
      previewEl.appendChild(thumb);
    } else if (kind === 'audio' || kind === 'video' || kind === 'file') {
      const label = document.createElement('span');
      label.className = 'message-reply-kind';
      label.textContent = kind === 'audio' ? 'Voice message'
        : kind === 'video' ? 'Video'
        : (data.replyFile || 'Attachment');
      previewEl.appendChild(label);
    }
    const text = data.replyText || (kind === '' ? data.replySnippet : '');
    if (text) {
      const span = document.createElement('span');
      span.className = 'message-reply-text';
      span.textContent = text;
      previewEl.appendChild(span);
    }
  }

  function startReply(data) {
    if (!replyBar || !replyInput) return;
    replyInput.value = data.reply;
    fillReplyBar(data);
    replyBar.hidden = false;
    input.focus();
    // Notice the quoted message being deleted before this reply is sent.
    clearInterval(replyPollTimer);
    replyPollTimer = setInterval(() => poll(true), 5000);
  }

  function cancelReply() {
    if (replyInput) replyInput.value = '';
    if (replyBar) replyBar.hidden = true;
    clearInterval(replyPollTimer);
    replyPollTimer = null;
  }

  // A finished call is stored as a message whose body is this prefix plus a
  // small JSON record; the socket server writes it when the call ends.
  const CALL_PREFIX = '[[koodbook-call]]';
  const CALL_ICONS = {
    video: '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="6" width="13" height="12" rx="2"/><path d="m15.5 10.5 6-3.5v10l-6-3.5z"/></svg>',
    audio: '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="2.5" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0"/><path d="M12 18v3.5"/><path d="M8.5 21.5h7"/></svg>',
  };

  function parseCallLog(body) {
    if (typeof body !== 'string' || body.indexOf(CALL_PREFIX) !== 0) return null;
    let data;
    try {
      data = JSON.parse(body.slice(CALL_PREFIX.length));
    } catch {
      return null;
    }
    if (!data || !data.status) return null;
    return {
      media: data.media === 'audio' ? 'audio' : 'video',
      status: String(data.status),
      seconds: Math.max(0, Math.floor(Number(data.seconds) || 0)),
      people: Math.max(0, Math.floor(Number(data.people) || 0)),
    };
  }

  function callDuration(seconds) {
    const total = Math.max(0, Math.floor(seconds));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const rest = total % 60;
    const pad = (value) => String(value).padStart(2, '0');
    return hours > 0 ? hours + ':' + pad(minutes) + ':' + pad(rest) : minutes + ':' + pad(rest);
  }

  // The caller and the person who was called read the same record differently.
  function callText(call, mine) {
    const noun = call.media === 'audio' ? 'Voice call' : 'Video call';
    const lower = noun.toLowerCase();
    switch (call.status) {
      case 'answered': return [noun, callDuration(call.seconds)];
      case 'declined': return mine ? ['Call declined', ''] : ['Declined call', 'You declined this call'];
      case 'failed': return [noun, 'Did not connect'];
      default: return ['Missed call', mine ? 'No answer' : 'You did not answer'];
    }
  }

  function makeCallLog(call, mine) {
    const [title, detail] = callText(call, mine);
    const iconMarkup = CALL_ICONS[call.media] || CALL_ICONS.video;
    const wrap = document.createElement('span');
    wrap.className = 'call-log';
    wrap.dataset.callLog = call.status;
    const iconBox = document.createElement('span');
    iconBox.className = 'call-log-icon';
    iconBox.innerHTML = iconMarkup;
    const text = document.createElement('span');
    text.className = 'call-log-text';
    const strong = document.createElement('strong');
    strong.textContent = title;
    text.appendChild(strong);
    if (detail) {
      const small = document.createElement('small');
      small.textContent = detail;
      text.appendChild(small);
    }
    wrap.append(iconBox, text);
    // A group call has no single person to call back.
    if (!call.people) {
      const back = document.createElement('button');
      back.type = 'button';
      back.className = 'call-log-back';
      back.dataset.callBack = '';
      back.setAttribute('aria-label', 'Call back');
      back.innerHTML = iconMarkup + '<span>Call back</span>';
      wrap.append(back);
    }
    return wrap;
  }

  function makeRow(message) {
    const mine = Number(message.sender_id) === Number(config.userId);
    const row = document.createElement('div');
    row.className = 'message-row ' + (mine ? 'from-me' : 'from-peer');
    row.dataset.messageId = message.id;
    const bubble = document.createElement('div');
    bubble.className = 'message-bubble';
    const call = message.deleted ? null : parseCallLog(message.body);
    if (message.deleted) {
      const gone = document.createElement('em');
      gone.className = 'message-deleted';
      gone.textContent = 'This message was deleted';
      bubble.appendChild(gone);
    } else {
      if (message.reply) bubble.appendChild(makeReplyQuote(message.reply, mine));
      if (call) bubble.appendChild(makeCallLog(call, mine));
      else if (message.body) {
        const parts = splitGif(message.body);
        if (parts.text) bubble.appendChild(document.createTextNode(parts.text));
        if (parts.gif) {
          const gif = document.createElement('img');
          gif.className = 'message-media message-gif';
          gif.src = parts.gif;
          gif.alt = 'GIF';
          gif.loading = 'lazy';
          bubble.appendChild(gif);
        }
      }
      if (message.attachment_html) {
        const attachment = document.createElement('div');
        attachment.className = 'message-attachment';
        attachment.innerHTML = message.attachment_html;
        bubble.appendChild(attachment);
      }
    }
    const meta = document.createElement('div');
    meta.className = 'message-meta';
    meta.textContent = formatTime(message.created_at);
    const actions = call ? null : makeActions(message);
    if (actions) bubble.appendChild(actions);
    row.append(bubble);
    const chips = reactions.chips(message.reactions);
    if (chips) row.appendChild(chips);
    row.append(meta);
    return row;
  }

  function appendMessage(message, clientId) {
    if (!message) return;
    if (message.sender_id !== config.userId && message.sender_id !== config.peerId) return;
    const id = Number(message.id);
    if (id && thread.querySelector('[data-message-id="' + id + '"]')) return;

    const empty = thread.querySelector('.message-thread-empty');
    if (empty) empty.remove();

    if (clientId) {
      const pendingRow = thread.querySelector('[data-client-id="' + clientId + '"]');
      if (pendingRow) {
        // Re-render the confirmed row so it gains its reply quote and actions.
        pendingRow.replaceWith(makeRow(message));
        if (id) lastId = Math.max(lastId, id);
        scrollToLatest();
        return;
      }
    }

    thread.appendChild(makeRow(message));
    if (id) lastId = Math.max(lastId, id);
    scrollToLatest();
  }

  function appendPending(body, clientId) {
    const row = makeRow({ id: '', sender_id: config.userId, body, created_at: new Date().toISOString() });
    row.classList.add('is-pending');
    row.dataset.clientId = clientId;
    const meta = row.querySelector('.message-meta');
    if (meta) meta.textContent = 'Sending…';
    thread.appendChild(row);
    scrollToLatest();
    return row;
  }

  /* ---------- delivery confirmation ---------- */

  // Confirmation, retry and the HTTP fallback live in assets/chat-delivery.js,
  // shared with group and project chat. If that script is missing the composer
  // falls back to the plain form post instead of sending into a void.
  const delivery = window.KoodbookDelivery ? window.KoodbookDelivery.create({
    thread,
    input,
    prefix: 'm',
    status: setStatus,
    appendPending,
    appendMessage,
    sendSocket,
    endpoint: form.action,
    socketPayload: (clientId, body, replyTo) => ({
      type: 'send',
      to: config.peerId,
      body,
      client_id: clientId,
      reply_to: replyTo,
    }),
    formData: (clientId, body, replyTo) => {
      const data = new FormData();
      const token = form.querySelector('input[name="csrf_token"]');
      if (token) data.append('csrf_token', token.value);
      data.append('to', config.peerId);
      data.append('body', body);
      data.append('reply_to', replyTo || 0);
      data.append('client_id', clientId);
      return data;
    },
  }) : null;

  /* ---------- polling fallback ---------- */

  function poll(force = false) {
    if (authenticated && !force) return;
    const url = config.pollUrl + '?with=' + encodeURIComponent(config.peerId) + '&after=' + encodeURIComponent(lastId);
    fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then((response) => (response.ok ? response.json() : null))
      .then((data) => {
        if (!data) return;
        (data.messages || []).forEach((message) => appendMessage(message));
        applyDeleted(data.deleted_ids);
        reactions.apply(thread, data.reactions);
      })
      .catch(() => { /* try again on the next tick */ });
  }

  function startPolling() {
    if (pollTimer) return;
    poll();
    pollTimer = setInterval(poll, 7000);
  }

  function stopPolling() {
    if (!pollTimer) return;
    clearInterval(pollTimer);
    pollTimer = null;
  }

  /* ---------- socket ---------- */

  function sendSocket(payload) {
    if (!socket || socket.readyState !== WebSocket.OPEN) return false;
    // send() throws when the socket closes between the check and the call.
    try {
      socket.send(JSON.stringify(payload));
      return true;
    } catch {
      return false;
    }
  }

  function handleSocketMessage(data) {
    if (!data || typeof data !== 'object') return;
    // Calls run on assets/call-global.js with its own socket; relay anything a
    // listener registered here asked for, and nothing else.
    if (data.type === 'call') {
      socketHandlers.forEach((handler) => {
        try { handler(data); } catch (error) { console.error(error); }
      });
      return;
    }
    if (data.type === 'auth') {
      authenticated = true;
      reconnectDelay = 1000;
      setStatus('Live — messages arrive instantly', 'online');
      // Catch up on anything sent while the socket was down, then poll only
      // if the connection drops again.
      poll(true);
      stopPolling();
      startHeartbeat();
      (data.online || []).forEach((id) => online.add(Number(id)));
      setPeerOnline(online.has(Number(config.peerId)));
      sendSocket({ type: 'read', peer_id: config.peerId });
      return;
    }
    if (data.type === 'presence') {
      const id = Number(data.user_id);
      if (data.online) online.add(id);
      else online.delete(id);
      if (id === Number(config.peerId)) setPeerOnline(!!data.online);
      return;
    }
    if (data.type === 'message') {
      // The echo confirms (or replaces) the row this browser is holding.
      if (delivery) delivery.resolve(data.client_id);
      appendMessage(data.message, data.client_id);
      if (data.message && Number(data.message.sender_id) === Number(config.peerId)) {
        sendSocket({ type: 'read', peer_id: config.peerId });
        setTimeout(() => { if (document.hidden) return; sendSocket({ type: 'read', peer_id: config.peerId }); }, 400);
        if (badge && !document.hidden) badge.remove();
      }
      return;
    }
    if (data.type === 'typing') {
      if (Number(data.from) !== Number(config.peerId) || !typingEl) return;
      typingEl.hidden = false;
      clearTimeout(typingHideTimer);
      typingHideTimer = setTimeout(() => { typingEl.hidden = true; }, 3000);
      return;
    }
    if (data.type === 'read') {
      if (Number(data.by) === Number(config.peerId)) moveSeenMarker();
      return;
    }
    if (data.type === 'reply_dropped') {
      // The quoted message was deleted while this reply was on its way.
      markDeleted(Number(data.message_id));
      setStatus('The message you replied to was deleted, so your reply was sent without the quote.', 'error');
      return;
    }
    if (data.type === 'pong') {
      lastTraffic = Date.now();
      return;
    }
    if (data.type === 'error') {
      if (delivery) delivery.fail(data.client_id);
      setStatus(data.message || 'Something went wrong.', 'error');
    }
  }

  // The embedded token expires after a few minutes, and a page can sit idle
  // longer than that (sleep, background tab). A reconnect has to ask for a
  // fresh one, or it keeps retrying with a credential the server rejects.
  function refreshToken() {
    if (!config.tokenUrl) return Promise.resolve(false);
    if (!tokenRequest) {
      tokenRequest = fetch(config.tokenUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then((response) => (response.ok ? response.json() : null))
        .then((data) => {
          if (!data || !data.token) return false;
          config.token = data.token;
          return true;
        })
        .catch(() => false)
        .finally(() => { tokenRequest = null; });
    }
    return tokenRequest;
  }

  function connect() {
    if (socket && (socket.readyState === WebSocket.OPEN || socket.readyState === WebSocket.CONNECTING)) return;
    setStatus('Connecting…', 'connecting');
    try {
      socket = new WebSocket(config.wsUrl);
    } catch {
      startPolling();
      setStatus('Live connection unavailable — messages still send', 'offline');
      return;
    }

    socket.addEventListener('open', () => {
      sendSocket({ type: 'auth', token: config.token });
    });

    socket.addEventListener('message', (event) => {
      lastTraffic = Date.now();
      let data = null;
      try { data = JSON.parse(event.data); } catch { return; }
      handleSocketMessage(data);
    });

    socket.addEventListener('close', () => {
      authenticated = false;
      socket = null;
      stopHeartbeat();
      setPeerOnline(false);
      setStatus('Live connection lost — retrying', 'offline');
      startPolling();
      // Anything that was in flight when the socket died goes out over HTTP.
      if (delivery) delivery.flush();
      clearTimeout(reconnectTimer);
      reconnectTimer = setTimeout(() => { refreshToken().finally(connect); }, reconnectDelay);
      reconnectDelay = Math.min(reconnectDelay * 2, 15000);
    });

    socket.addEventListener('error', () => {
      if (socket) socket.close();
    });
  }

  /* ---------- composer ---------- */

  form.addEventListener('submit', (event) => {
    // A chosen file has to go through the form post so PHP can validate it.
    if (fileInput && fileInput.files.length > 0) return;
    // Without the shared delivery script, let the plain form post run.
    if (!delivery) return;
    event.preventDefault();
    // A chosen GIF goes out with the typed caption, on its own last line.
    const gifField = form.querySelector('[data-gif-input]');
    const gif = gifField ? gifField.value.trim() : '';
    const text = input.value.trim();
    const body = gif ? (text ? text + '\n' + gif : gif) : text;
    if (!body) return;
    const replyTo = replyInput ? Number(replyInput.value) || 0 : 0;
    delivery.send(body, replyTo);
    input.value = '';
    input.style.height = '';
    if (gif && window.KoodbookGifs) window.KoodbookGifs.clear(form);
    cancelReply();
    input.focus();
  });

  input.addEventListener('input', () => {
    if (!authenticated) return;
    const now = Date.now();
    if (now - lastTypingSent < 2000) return;
    lastTypingSent = now;
    sendSocket({ type: 'typing', peer_id: config.peerId });
  });

  // Reply bar: filled by the Reply control on any message.
  if (replyBar) {
    const cancelButton = replyBar.querySelector('[data-reply-cancel]');
    if (cancelButton) cancelButton.addEventListener('click', cancelReply);
  }

  thread.addEventListener('click', (event) => {
    const quote = event.target.closest ? event.target.closest('.message-reply[data-reply-id]') : null;
    if (quote && thread.contains(quote)) {
      event.preventDefault();
      jumpToMessage(Number(quote.dataset.replyId));
      return;
    }
    const button = event.target.closest ? event.target.closest('[data-reply]') : null;
    if (!button || !thread.contains(button)) return;
    event.preventDefault();
    startReply(button.dataset);
  });

  reactions.bindClick(thread, { with: config.peerId });

  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) sendSocket({ type: 'read', peer_id: config.peerId });
  });

  connect();
  startPolling();
  scrollToLatest();
});
