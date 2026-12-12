// Live unread badge for the header Messages icon.
// On every page except the chat page this listens on the messaging socket and
// falls back to polling messages_unread.php when the socket is unavailable.
document.addEventListener('DOMContentLoaded', () => {
  const link = document.querySelector('[data-message-link]');
  const configEl = document.getElementById('message-badge-config');
  if (!link || !configEl) return;

  let config;
  try {
    config = JSON.parse(configEl.textContent || '{}');
  } catch {
    return;
  }

  let count = Number(config.count) || 0;
  let socket = null;
  let authenticated = false;
  let reconnectDelay = 2000;
  let pollTimer = null;
  let reconnectTimer = null;
  let tokenRequest = null;
  const baseTitle = document.title;
  let baseIconHref = null;
  let iconSource = null;
  let lastIconCount = -1;

  function paint(animate) {
    let badge = link.querySelector('[data-message-badge]');
    if (count > 0) {
      if (!badge) {
        badge = document.createElement('span');
        badge.className = 'nav-count';
        badge.dataset.messageBadge = '';
        link.appendChild(badge);
      }
      badge.textContent = count > 9 ? '9+' : String(count);
      if (animate) {
        badge.classList.remove('is-new');
        void badge.offsetWidth;
        badge.classList.add('is-new');
      }
    } else if (badge) {
      badge.remove();
    }
    const label = count > 0 ? 'Messages (' + (count > 9 ? '9+' : count) + ' unread)' : 'Messages';
    link.setAttribute('aria-label', label);
    updateTitle();
    updateFavicon();
  }

  function updateTitle() {
    document.title = count > 0 ? '(' + (count > 9 ? '9+' : count) + ') ' + baseTitle : baseTitle;
  }

  // Same favicon with a small count badge, so other tabs are noticeable too.
  function updateFavicon() {
    const icon = document.querySelector('link[rel="icon"]');
    if (!icon) return;
    if (baseIconHref === null) baseIconHref = icon.getAttribute('href') || '';
    if (count <= 0) {
      if (lastIconCount !== 0) icon.setAttribute('href', baseIconHref);
      lastIconCount = 0;
      return;
    }
    if (lastIconCount === count || !baseIconHref) return;
    lastIconCount = count;
    if (!iconSource) {
      iconSource = new Image();
      iconSource.onload = drawFavicon;
      iconSource.src = baseIconHref;
      return;
    }
    drawFavicon();
  }

  function drawFavicon() {
    if (count <= 0 || !iconSource) return;
    try {
      const canvas = document.createElement('canvas');
      canvas.width = 32;
      canvas.height = 32;
      const ctx = canvas.getContext('2d');
      ctx.drawImage(iconSource, 0, 0, 32, 32);
      ctx.beginPath();
      ctx.arc(25, 25, 7.5, 0, Math.PI * 2);
      ctx.fillStyle = '#c0392b';
      ctx.fill();
      ctx.fillStyle = '#fff';
      ctx.font = 'bold 10px Arial, sans-serif';
      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillText(count > 9 ? '9+' : String(count), 25, 25.5);
      const icon = document.querySelector('link[rel="icon"]');
      if (icon) icon.href = canvas.toDataURL('image/png');
    } catch {
      // Keep the default favicon if the canvas cannot be exported.
    }
  }

  // A short falling two-note blip for a new chat message. It sits lower than
  // the notification chime (880 then 1318 Hz), so the two are easy to tell
  // apart. Made in the browser with the Web Audio API, so no sound file ships.
  // A browser starts audio only after the person used the page once; until
  // then the tone stays silent and the badge still updates.
  let audioCtx = null;
  let lastTone = 0;
  function messageTone() {
    const now = Date.now();
    if (now - lastTone < 1200) return; // one tone per arrival burst
    lastTone = now;
    const Ctor = window.AudioContext || window.webkitAudioContext;
    if (!Ctor) return;
    if (!audioCtx) {
      try {
        audioCtx = new Ctor();
      } catch {
        return;
      }
    }
    if (audioCtx.state === 'suspended') audioCtx.resume().catch(() => { /* next click */ });
    const at = audioCtx.currentTime;
    [[659.25, 0], [440, 0.09]].forEach(([freq, delay]) => {
      const start = at + delay;
      const osc = audioCtx.createOscillator();
      const gain = audioCtx.createGain();
      osc.type = 'sine';
      osc.frequency.setValueAtTime(freq, start);
      gain.gain.setValueAtTime(0.0001, start);
      gain.gain.exponentialRampToValueAtTime(0.06, start + 0.01);
      gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.14);
      osc.connect(gain);
      gain.connect(audioCtx.destination);
      osc.start(start);
      osc.stop(start + 0.16);
    });
  }

  function setCount(next) {
    next = Math.max(0, Number(next) || 0);
    const grew = next > count;
    count = next;
    if (grew) messageTone();
    paint(grew);
  }

  function fetchCount() {
    fetch(config.unreadUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then((response) => (response.ok ? response.json() : null))
      .then((data) => {
        if (data && typeof data.count === 'number') setCount(data.count);
      })
      .catch(() => { /* try again on the next tick */ });
  }

  // Fast while the socket is down, slow reconciliation once it is live.
  function startPolling(interval = 20000) {
    if (pollTimer) clearInterval(pollTimer);
    fetchCount();
    pollTimer = setInterval(fetchCount, interval);
  }

  // The embedded token expires after a few minutes; a long-lived page needs a
  // fresh one before reconnecting, or the socket would fail forever.
  function freshToken() {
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
    try {
      socket = new WebSocket(config.wsUrl);
    } catch {
      startPolling();
      return;
    }

    // Detect a socket that died without a close event (sleep, network change).
    let lastTraffic = Date.now();
    const heartbeat = setInterval(() => {
      if (Date.now() - lastTraffic > 45000) {
        if (socket) socket.close();
        return;
      }
      if (socket && socket.readyState === WebSocket.OPEN) {
        socket.send(JSON.stringify({ type: 'ping' }));
      }
    }, 15000);

    socket.addEventListener('open', () => {
      socket.send(JSON.stringify({ type: 'auth', token: config.token }));
    });

    socket.addEventListener('message', (event) => {
      lastTraffic = Date.now();
      let data;
      try { data = JSON.parse(event.data); } catch { return; }
      if (data.type === 'auth') {
        authenticated = true;
        reconnectDelay = 2000;
        startPolling(60000);
        return;
      }
      if (data.type === 'message' && data.message) {
        // Another person wrote to me (echoes of my own sends are ignored).
        if (Number(data.message.sender_id) !== Number(config.userId)) setCount(count + 1);
      }
    });

    socket.addEventListener('close', () => {
      authenticated = false;
      socket = null;
      clearInterval(heartbeat);
      startPolling();
      clearTimeout(reconnectTimer);
      reconnectTimer = setTimeout(() => {
        freshToken().finally(connect);
      }, reconnectDelay);
      reconnectDelay = Math.min(reconnectDelay * 2, 30000);
    });

    socket.addEventListener('error', () => {
      if (socket) socket.close();
    });
  }

  document.addEventListener('visibilitychange', () => {
    if (!document.hidden && !authenticated) fetchCount();
  });

  paint(false);
  connect();
  // Reconcile while the socket is still connecting.
  startPolling();
});
