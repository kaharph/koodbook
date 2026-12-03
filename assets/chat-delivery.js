// Koodbook chat delivery: the send-confirmation and HTTP fallback shared by
// direct messages (assets/messages.js) and group/project chat (assets/room.js).
//
// A socket can look open after the connection is already gone (sleep, Wi-Fi
// switch), and send() does not report that. Every send is tracked by its client
// id: the server echoes it back, and a message that is never confirmed is
// posted over HTTP instead of dropped. The id travels with the HTTP post too,
// so a resend after the socket actually stored the message returns that same
// message rather than creating a second one.
(function () {
  'use strict';

  const CONFIRM_AFTER = 8000;
  const WATCH_EVERY = 4000;
  const MAX_SEND_TRIES = 3;

  window.KoodbookDelivery = {
    create(options) {
      const {
        thread,
        input,
        status,
        appendPending,
        appendMessage,
        sendSocket,
        socketPayload,
        formData,
        endpoint,
        prefix = 'c',
      } = options;

      const unconfirmed = new Map();
      let watchTimer = null;

      function pendingRow(clientId) {
        return thread.querySelector('[data-client-id="' + clientId + '"]');
      }

      // The socket echo or the HTTP reply confirms a send.
      function resolve(clientId) {
        if (clientId) unconfirmed.delete(clientId);
      }

      // The server refused this send, so the row stops looking in flight.
      function fail(clientId) {
        const row = pendingRow(clientId);
        if (!row) return;
        row.classList.remove('is-pending');
        const meta = row.querySelector('.message-meta');
        if (meta) meta.textContent = 'Not sent';
      }

      function failPending(clientId, entry, message) {
        unconfirmed.delete(clientId);
        const row = entry.row && entry.row.isConnected ? entry.row : pendingRow(clientId);
        if (row) {
          row.classList.remove('is-pending');
          const meta = row.querySelector('.message-meta');
          if (meta) meta.textContent = 'Not sent';
        }
        // Give the text back so it can be sent again without retyping.
        if (input && !input.value.trim()) {
          input.value = entry.body;
          input.dispatchEvent(new Event('input', { bubbles: true }));
        }
        status(message || 'That message did not send. It is back in the box — try again.', 'error');
      }

      function postOverHttp(clientId, entry) {
        if (entry.posting) return;
        if (entry.tries >= MAX_SEND_TRIES) {
          failPending(clientId, entry, 'That message did not send. It is back in the box — try again.');
          return;
        }
        entry.posting = true;
        entry.tries += 1;
        entry.sentAt = Date.now();
        fetch(endpoint, {
          method: 'POST',
          body: formData(clientId, entry.body, entry.replyTo),
          credentials: 'same-origin',
          headers: { Accept: 'application/json' },
        }).then((response) => response.json()
          .catch(() => null)
          .then((data) => ({ ok: response.ok, data })))
          .then((result) => {
            if (!result.ok || !result.data || result.data.ok !== true) {
              throw new Error((result.data && result.data.error) || 'That message did not send.');
            }
            unconfirmed.delete(clientId);
            appendMessage(result.data.message, clientId);
            if (result.data.reply_dropped) {
              status('The message you replied to was deleted, so your message was sent without the quote.', 'error');
            }
          })
          .catch((error) => { entry.posting = false; failPending(clientId, entry, error.message); });
      }

      // Called when the socket drops, and again for anything the server never
      // confirmed: the post carries the client id, so it is safe to retry even
      // if the socket did store the message.
      function flush() {
        unconfirmed.forEach((entry, clientId) => postOverHttp(clientId, entry));
      }

      function startWatch() {
        if (watchTimer) return;
        watchTimer = setInterval(() => {
          const now = Date.now();
          unconfirmed.forEach((entry, clientId) => {
            if (now - entry.sentAt >= CONFIRM_AFTER) postOverHttp(clientId, entry);
          });
        }, WATCH_EVERY);
      }

      // Show the message at once, try the socket, then fall back to HTTP when
      // the socket is not open (or send() reports it just closed).
      function send(body, replyTo) {
        const clientId = prefix + Date.now() + '-' + Math.random().toString(36).slice(2, 8);
        const row = appendPending(body, clientId);
        const entry = { body, replyTo, row, sentAt: Date.now(), tries: 0 };
        unconfirmed.set(clientId, entry);
        startWatch();
        if (!sendSocket(socketPayload(clientId, body, replyTo))) postOverHttp(clientId, entry);
        return clientId;
      }

      return { send, resolve, fail, flush };
    },
  };
})();
