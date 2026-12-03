// Koodbook comments: "someone is typing" while you read one post.
// The indicator travels over the existing messaging socket; the comment text
// never leaves the browser. Signed out, or with the socket server down, this
// script does nothing and commenting works exactly as before.
document.addEventListener('DOMContentLoaded', () => {
  const configEl = document.getElementById('comment-typing-config');
  if (!configEl) return;

  let config;
  try {
    config = JSON.parse(configEl.textContent || '{}');
  } catch {
    return;
  }

  const form = document.getElementById('comment-form');
  const field = form ? form.querySelector('textarea[name="body"], input[name="comment"]') : null;
  const indicator = document.querySelector('[data-comment-typing]');
  if (!config.postId || !field || !indicator) return;

  const SEND_EVERY = 2000;
  const HIDE_AFTER = 4000;
  const typers = new Map();
  let socket = null;
  let authenticated = false;
  let reconnectDelay = 1000;
  let reconnectTimer = null;
  let tokenRequest = null;
  let lastSent = 0;

  function paint() {
    if (!typers.size) {
      indicator.hidden = true;
      indicator.textContent = '';
      return;
    }
    const names = [...typers.values()].map((entry) => entry.name);
    const who = names.length === 1 ? names[0]
      : names.length === 2 ? names[0] + ' and ' + names[1]
      : names[0] + ', ' + names[1] + ' and others';
    indicator.textContent = who + (names.length === 1 ? ' is typing…' : ' are typing…');
    indicator.hidden = false;
  }

  // Each person's indicator disappears on its own if they stop or leave.
  function note(userId, name) {
    const key = Number(userId);
    const existing = typers.get(key);
    if (existing) clearTimeout(existing.timer);
    typers.set(key, {
      name,
      timer: setTimeout(() => { typers.delete(key); paint(); }, HIDE_AFTER),
    });
    paint();
  }

  function sendSocket(payload) {
    if (!socket || socket.readyState !== WebSocket.OPEN) return false;
    try {
      socket.send(JSON.stringify(payload));
      return true;
    } catch {
      return false;
    }
  }

  // Same token rule as chat: the embedded token expires, so a reconnect asks
  // for a fresh one before opening the socket again.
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

  function handle(data) {
    if (!data || typeof data !== 'object') return;
    if (data.type === 'auth') {
      authenticated = true;
      reconnectDelay = 1000;
      // The server checks the post's visibility before it starts sending.
      sendSocket({ type: 'watch', post_id: config.postId });
      return;
    }
    if (data.type !== 'comment_typing' || Number(data.post_id) !== Number(config.postId)) return;
    if (Number(data.user_id) === Number(config.userId)) return;
    note(data.user_id, String(data.name || 'Someone'));
  }

  function connect() {
    if (socket && (socket.readyState === WebSocket.OPEN || socket.readyState === WebSocket.CONNECTING)) return;
    try {
      socket = new WebSocket(config.wsUrl);
    } catch {
      return;
    }
    socket.addEventListener('open', () => sendSocket({ type: 'auth', token: config.token }));
    socket.addEventListener('message', (event) => {
      let data = null;
      try { data = JSON.parse(event.data); } catch { return; }
      handle(data);
    });
    socket.addEventListener('close', () => {
      authenticated = false;
      socket = null;
      typers.clear();
      paint();
      clearTimeout(reconnectTimer);
      reconnectTimer = setTimeout(() => { refreshToken().finally(connect); }, reconnectDelay);
      reconnectDelay = Math.min(reconnectDelay * 2, 15000);
    });
    socket.addEventListener('error', () => { if (socket) socket.close(); });
  }

  // Only the fact that this person is writing goes out, at most every 2s.
  field.addEventListener('input', () => {
    if (!authenticated || field.value.trim() === '') return;
    const now = Date.now();
    if (now - lastSent < SEND_EVERY) return;
    lastSent = now;
    sendSocket({ type: 'typing', post_id: config.postId });
  });

  // Idle connections are swept; a quiet ping keeps this page watching so it
  // notices when someone starts typing after a pause.
  setInterval(() => sendSocket({ type: 'ping' }), 30000);
  connect();
});
