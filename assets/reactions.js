// Emoji reactions shared by assets/messages.js (direct chat) and
// assets/room.js (project rooms): the chips under a bubble, the small palette
// behind React, and the round trip to message_reaction.php. The chips PHP
// renders use the same markup, so rendering only ever replaces them.
(function () {
  const EMOJI = ['❤️', '👍', '😂', '😮', '😢'];

  function token() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.content : '';
  }

  function chip(reaction) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'message-reaction' + (reaction.mine ? ' is-mine' : '');
    button.dataset.reaction = reaction.emoji;
    button.setAttribute('aria-pressed', reaction.mine ? 'true' : 'false');
    button.setAttribute('aria-label', reaction.emoji + ' ' + reaction.count + (reaction.count === 1 ? ' reaction' : ' reactions'));
    const emoji = document.createElement('span');
    emoji.className = 'message-reaction-emoji';
    emoji.setAttribute('aria-hidden', 'true');
    emoji.textContent = reaction.emoji;
    const count = document.createElement('span');
    count.className = 'message-reaction-count';
    count.textContent = String(reaction.count);
    button.append(emoji, count);
    return button;
  }

  /** Chips for one message, or null when it has no reactions. */
  function chips(reactions) {
    if (!Array.isArray(reactions) || reactions.length === 0) return null;
    const wrap = document.createElement('div');
    wrap.className = 'message-reactions';
    reactions.forEach((reaction) => wrap.appendChild(chip(reaction)));
    return wrap;
  }

  /** Replace a row's chips with the server's current state. */
  function render(row, reactions) {
    const existing = row.querySelector('.message-reactions');
    if (existing) existing.remove();
    const wrap = chips(reactions);
    if (!wrap) return;
    const bubble = row.querySelector('.message-bubble');
    if (bubble) bubble.insertAdjacentElement('afterend', wrap);
    else row.appendChild(wrap);
  }

  /** The palette a message's React control opens. */
  function picker() {
    const wrap = document.createElement('span');
    wrap.className = 'message-react-picker';
    wrap.dataset.reactPicker = '';
    wrap.hidden = true;
    EMOJI.forEach((emoji) => {
      const choice = document.createElement('button');
      choice.type = 'button';
      choice.className = 'message-react-choice';
      choice.dataset.reaction = emoji;
      choice.textContent = emoji;
      choice.setAttribute('aria-label', 'React with ' + emoji);
      wrap.appendChild(choice);
    });
    return wrap;
  }

  /** Add, change or remove the viewer's reaction; context is {with}, {group} or {project}. */
  function post(row, emoji, context) {
    const id = Number(row.dataset.messageId);
    if (!id) return;
    const body = new URLSearchParams();
    body.append('csrf_token', token());
    body.append('message_id', String(id));
    body.append('emoji', emoji);
    if (context.with) body.append('with', String(context.with));
    if (context.group) body.append('group', String(context.group));
    if (context.project) body.append('project', String(context.project));
    fetch('message_reaction.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString(),
    })
      .then((response) => (response.ok ? response.json() : null))
      .then((data) => {
        if (!data) return;
        render(row, data.reactions || []);
        const palette = row.querySelector('[data-react-picker]');
        if (palette) palette.hidden = true;
        const toggle = row.querySelector('[data-react]');
        if (toggle) toggle.setAttribute('aria-expanded', 'false');
      })
      .catch(() => { /* keep the current chips */ });
  }

  /** Apply a poll payload's [message_id => reactions] map to a thread. */
  function apply(thread, map) {
    if (!map) return;
    Object.keys(map).forEach((id) => {
      const row = thread.querySelector('[data-message-id="' + Number(id) + '"]');
      if (row) render(row, map[id]);
    });
  }

  /** A chip toggles your pick; React opens the palette. */
  function bindClick(thread, context) {
    // Only one palette is open at a time: two overlapping palettes would let a
    // click aim at the older message's emoji and toggle that reaction instead.
    function closePickers(except) {
      thread.querySelectorAll('[data-react-picker]').forEach((picker) => {
        if (picker === except || picker.hidden) return;
        picker.hidden = true;
        const row = picker.closest('[data-message-id]');
        const toggle = row ? row.querySelector('[data-react]') : null;
        if (toggle) toggle.setAttribute('aria-expanded', 'false');
      });
    }

    thread.addEventListener('click', (event) => {
      if (!event.target.closest) return;
      const choice = event.target.closest('[data-reaction]');
      if (choice) {
        const row = choice.closest('[data-message-id]');
        if (!row) return;
        event.preventDefault();
        closePickers(null);
        post(row, choice.dataset.reaction, context);
        return;
      }
      const toggle = event.target.closest('[data-react]');
      if (!toggle) return;
      const row = toggle.closest('[data-message-id]');
      const palette = row ? row.querySelector('[data-react-picker]') : null;
      if (!palette) return;
      event.preventDefault();
      const opening = palette.hidden;
      closePickers(palette);
      palette.hidden = !opening;
      toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
    });
  }

  window.KoodbookReactions = { chips, render, apply, picker, bindClick };
})();
