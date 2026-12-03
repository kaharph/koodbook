// Emoji picker shared by chat, post composers and comment forms. The panel is
// filled here so pages stay light; without JavaScript, emoji can still be typed
// from the keyboard.
(function () {
  const GROUPS = [
    ['Smileys', ['😀', '😄', '😁', '😊', '🙂', '😉', '😍', '🥰', '😘', '😎', '🤓', '🤔', '🤨', '😐', '🙄', '😴', '😅', '😬', '😢', '😭', '😤', '😡', '🤯', '😱', '🥳', '🤗', '🤫', '🤐', '😷', '🤒', '🥱', '😇']],
    ['Gestures', ['👍', '👎', '👏', '🙌', '🙏', '🤝', '💪', '✌️', '👌', '🤞', '👋', '🖐️', '☝️', '🫡', '🤙', '👀']],
    ['Hearts', ['❤️', '🧡', '💛', '💚', '💙', '💜', '🖤', '🤍', '💔', '💖', '💯', '🔥', '✨', '🎉', '🎊', '⭐', '🌟', '💡']],
    ['Work', ['💻', '🖥️', '📱', '⌨️', '🐛', '🚀', '⚙️', '🔧', '🛠️', '📦', '📝', '📌', '📎', '🔗', '🧪', '✅', '❌', '⚠️', '⏰', '📅', '☕', '🍕', '🎯', '🙈']],
  ];

  function insertEmoji(field, emoji) {
    const max = Number(field.getAttribute('maxlength')) || 0;
    const start = field.selectionStart == null ? field.value.length : field.selectionStart;
    const end = field.selectionEnd == null ? start : field.selectionEnd;
    const next = field.value.slice(0, start) + emoji + field.value.slice(end);
    if (max > 0 && next.length > max) return;
    field.value = next;
    const caret = start + emoji.length;
    field.setSelectionRange(caret, caret);
    // Lets composers notice the change (autosize, typing indicator, drafts).
    field.dispatchEvent(new Event('input', { bubbles: true }));
    field.focus();
  }

  function buildPanel() {
    const panel = document.createElement('div');
    GROUPS.forEach(([title, emoji]) => {
      const group = document.createElement('div');
      group.className = 'emoji-group';
      const label = document.createElement('p');
      label.className = 'emoji-group-title';
      label.textContent = title;
      const grid = document.createElement('div');
      grid.className = 'emoji-grid';
      emoji.forEach((char) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'emoji-item';
        button.dataset.emoji = char;
        button.textContent = char;
        grid.appendChild(button);
      });
      group.append(label, grid);
      panel.appendChild(group);
    });
    return panel;
  }

  // Title, content and comment fields carry data-emoji-input. Remember which
  // one was focused last so one picker can serve a whole composer form.
  function bindFormTargets(form) {
    if (!form || form.dataset.emojiFocusBound) return;
    form.dataset.emojiFocusBound = '1';
    form.addEventListener('focusin', (event) => {
      const field = event.target.closest ? event.target.closest('[data-emoji-input]') : null;
      if (field && form.contains(field)) form._emojiTarget = field;
    });
  }

  function targetFor(toggle) {
    const form = toggle.closest('form');
    if (!form) return null;
    if (form._emojiTarget && form.contains(form._emojiTarget)) return form._emojiTarget;
    return form.querySelector('textarea[name="body"]')
      || form.querySelector('textarea[name="comment"]')
      || form.querySelector('input[name="comment"]')
      || form.querySelector('textarea[name="content"]');
  }

  /** Wire every picker in the given scope. Safe to call more than once. */
  function enhance(root) {
    const scope = root || document;
    scope.querySelectorAll('[data-emoji-toggle]').forEach((toggle) => {
      const wrap = toggle.closest('.emoji-picker-wrap');
      const panel = wrap ? wrap.querySelector('[data-emoji-picker]') : null;
      if (!panel || panel.dataset.ready) return;
      panel.dataset.ready = '1';
      panel.appendChild(buildPanel());
      bindFormTargets(toggle.closest('form'));

      function positionPanel() {
        if (panel.hidden) return;
        // Open toward the side with room, so a picker at the left of an answer
        // form or the right of a comment form stays inside the viewport.
        panel.style.left = 'auto';
        panel.style.right = '0';
        const rect = wrap.getBoundingClientRect();
        const spaceRight = window.innerWidth - rect.left - 12;
        if (spaceRight >= panel.offsetWidth) {
          panel.style.left = '0';
          panel.style.right = 'auto';
        }
      }

      function close(returnFocus) {
        if (panel.hidden) return;
        panel.hidden = true;
        toggle.setAttribute('aria-expanded', 'false');
        if (returnFocus) {
          const field = targetFor(toggle);
          if (field) field.focus();
        }
      }

      toggle.addEventListener('click', () => {
        const opening = panel.hidden;
        panel.hidden = !opening;
        toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
        if (opening) positionPanel();
        if (!opening) {
          const field = targetFor(toggle);
          if (field) field.focus();
        }
      });

      window.addEventListener('resize', positionPanel);

      panel.addEventListener('click', (event) => {
        const item = event.target.closest ? event.target.closest('[data-emoji]') : null;
        if (!item) return;
        event.preventDefault();
        const field = targetFor(toggle);
        if (field) insertEmoji(field, item.dataset.emoji);
      });

      document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || panel.hidden) return;
        event.preventDefault();
        close(true);
      });

      document.addEventListener('click', (event) => {
        if (panel.hidden || !event.target.closest) return;
        if (panel.contains(event.target) || toggle.contains(event.target)) return;
        close(false);
      });
    });
  }

  window.KoodbookEmoji = { enhance };
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => enhance(document));
  } else {
    enhance(document);
  }
})();
