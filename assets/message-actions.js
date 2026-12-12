// Chat message actions sit in a hover-only row: the ... control opens a small
// menu, and a click elsewhere, Escape, or choosing an item closes it again.
(function () {
  // The menu opens upward, tucked against the ... control whatever the message
  // holds: a photo, a file or plain text. When the action row sits too close to
  // the top of the thread for that, it flips below the row instead.
  function placeMenu(menu, toggle) {
    menu.classList.remove('is-below');
    const gap = 8;
    const toggleRect = toggle.getBoundingClientRect();
    // The menu is clipped by the thread's scroll box, so leave room inside that
    // box rather than only below the top of the viewport: a message near the
    // top of a thread that sits low on the page would otherwise be cut off.
    const scroller = toggle.closest('.message-thread');
    const scrollerRect = scroller ? scroller.getBoundingClientRect() : null;
    const clipTop = scrollerRect ? Math.max(0, scrollerRect.top) : 0;
    const clipBottom = scrollerRect ? Math.min(window.innerHeight, scrollerRect.bottom) : window.innerHeight;
    const spaceAbove = toggleRect.top - clipTop;
    const spaceBelow = clipBottom - toggleRect.bottom;
    if (spaceAbove < menu.offsetHeight + gap && spaceBelow >= spaceAbove) {
      menu.classList.add('is-below');
    }
  }

  function closeMenus() {
    document.querySelectorAll('[data-actions-menu]').forEach((menu) => {
      if (menu.hidden) return;
      menu.hidden = true;
      menu.classList.remove('is-below');
      const wrap = menu.closest('.message-actions');
      if (!wrap) return;
      wrap.classList.remove('is-open');
      const toggle = wrap.querySelector('[data-actions-toggle]');
      if (toggle) toggle.setAttribute('aria-expanded', 'false');
    });
  }

  // An open actions menu owns the next outside click: it only dismisses the
  // menu, so clicking an image or another control in the thread does not also
  // open the viewer or fire that control. Capture phase runs before those
  // handlers; text fields are left alone so clicking into a form still focuses.
  document.addEventListener('click', (event) => {
    const target = event.target;
    if (!target || !target.closest) return;
    if (!document.querySelector('[data-actions-menu]:not([hidden])')) return;
    if (target.closest('.message-actions')) return;
    // The confirm dialog opens while the actions menu is still up; a click on
    // its buttons must work on the first press, not only close the menu.
    if (target.closest('.confirm-backdrop')) return;
    if (!target.closest('a, button, [role="button"]')) return;
    event.preventDefault();
    event.stopPropagation();
    closeMenus();
  }, true);

  document.addEventListener('click', (event) => {
    const target = event.target;
    if (!target || !target.closest) return;
    const toggle = target.closest('[data-actions-toggle]');
    const wrap = toggle ? toggle.closest('.message-actions') : null;
    const menu = wrap ? wrap.querySelector('[data-actions-menu]') : null;
    if (menu) {
      const opening = menu.hidden;
      closeMenus();
      menu.hidden = !opening;
      wrap.classList.toggle('is-open', opening);
      toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
      if (opening) placeMenu(menu, toggle);
      return;
    }
    // Reply, forward and delete run their own handlers first; this then closes.
    closeMenus();
  });

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') closeMenus();
  });
})();
