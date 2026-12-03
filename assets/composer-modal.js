// "New post" dialog: the same composer the feed shows inline, opened from the
// header on every other page. Native <dialog> handles focus trapping and Esc.
(function () {
  var modal = document.getElementById('composer-modal');
  if (!modal || typeof modal.showModal !== 'function') return;

  var field = modal.querySelector('textarea[name="content"]');
  var openers = document.querySelectorAll('[data-compose-open]');
  var closeButton = modal.querySelector('[data-compose-close]');
  var opener = null;

  function open() {
    if (!modal.open) modal.showModal();
    opener = document.activeElement;
    if (field) {
      // Wait for the dialog to become visible before moving focus into it.
      window.setTimeout(function () { field.focus(); }, 30);
    }
  }

  function close() {
    if (modal.open) modal.close();
  }

  openers.forEach(function (button) {
    button.addEventListener('click', open);
  });

  if (closeButton) closeButton.addEventListener('click', close);

  // Clicking the dimmed backdrop (the dialog element itself) closes it.
  modal.addEventListener('click', function (event) {
    if (event.target === modal) close();
  });

  // Native <dialog> restores focus in modern browsers; do it explicitly so a
  // programmatic close also lands back on the button that opened the composer.
  modal.addEventListener('close', function () {
    if (opener && document.contains(opener)) opener.focus();
  });
})();
