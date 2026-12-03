// Styled confirmation dialog. Any form marked data-confirm="…" asks before it
// posts, and window.KoodbookConfirm(message, label) returns a Promise<boolean>
// for scripted confirmations. Escape cancels, focus stays inside the panel.
(function () {
  var overlay = null;
  var panel = null;
  var titleEl = null;
  var messageEl = null;
  var inputEl = null;
  var cancelBtn = null;
  var okBtn = null;
  var resolveFn = null;
  var lastFocus = null;

  function build() {
    overlay = document.createElement('div');
    overlay.className = 'confirm-backdrop';
    overlay.hidden = true;

    panel = document.createElement('div');
    panel.className = 'confirm-panel';
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-modal', 'true');
    panel.setAttribute('aria-labelledby', 'confirm-dialog-title');
    panel.setAttribute('aria-describedby', 'confirm-dialog-message');

    titleEl = document.createElement('h2');
    titleEl.className = 'confirm-title';
    titleEl.id = 'confirm-dialog-title';
    titleEl.textContent = 'Are you sure?';

    messageEl = document.createElement('p');
    messageEl.className = 'confirm-message';
    messageEl.id = 'confirm-dialog-message';

    // Shown only for a value the reader has to copy by hand.
    inputEl = document.createElement('input');
    inputEl.className = 'confirm-input';
    inputEl.type = 'text';
    inputEl.readOnly = true;
    inputEl.hidden = true;
    inputEl.setAttribute('aria-label', 'Value to copy');

    var actions = document.createElement('div');
    actions.className = 'confirm-actions';
    cancelBtn = document.createElement('button');
    cancelBtn.type = 'button';
    cancelBtn.className = 'button button-secondary';
    cancelBtn.textContent = 'Cancel';
    cancelBtn.setAttribute('data-confirm-cancel', '');
    okBtn = document.createElement('button');
    okBtn.type = 'button';
    okBtn.className = 'button button-danger';
    okBtn.setAttribute('data-confirm-ok', '');

    actions.append(cancelBtn, okBtn);
    panel.append(titleEl, messageEl, inputEl, actions);
    overlay.appendChild(panel);
    document.body.appendChild(overlay);

    cancelBtn.addEventListener('click', function () { close(false); });
    okBtn.addEventListener('click', function () { close(true); });
    overlay.addEventListener('mousedown', function (event) {
      if (event.target === overlay) close(false);
    });

    document.addEventListener('keydown', function (event) {
      if (overlay.hidden) return;
      if (event.key === 'Escape') {
        event.preventDefault();
        close(false);
        return;
      }
      if (event.key !== 'Tab') return;
      // Keep focus inside the panel, wrapping only at its first and last stop.
      var stops = [];
      if (!inputEl.hidden) stops.push(inputEl);
      if (!cancelBtn.hidden) stops.push(cancelBtn);
      stops.push(okBtn);
      var index = stops.indexOf(document.activeElement);
      if (index === -1) return;
      if (event.shiftKey && index === 0) {
        event.preventDefault();
        stops[stops.length - 1].focus();
      } else if (!event.shiftKey && index === stops.length - 1) {
        event.preventDefault();
        stops[0].focus();
      }
    }, true);
  }

  function close(result) {
    if (!overlay || overlay.hidden) return;
    overlay.hidden = true;
    document.body.classList.remove('no-scroll');
    var resolve = resolveFn;
    resolveFn = null;
    if (lastFocus && lastFocus.isConnected && typeof lastFocus.focus === 'function') lastFocus.focus();
    if (resolve) resolve(result);
  }

  // ask(message, label, { title, value, danger }): passing value shows it in a
  // read-only field selected for copying, instead of a native prompt().
  function ask(message, label, options) {
    if (!overlay) build();
    options = options || {};
    titleEl.textContent = options.title || 'Are you sure?';
    messageEl.textContent = message || 'Continue?';
    okBtn.textContent = label || 'Confirm';
    okBtn.className = options.danger === false ? 'button' : 'button button-danger';
    inputEl.hidden = options.value === undefined;
    inputEl.value = options.value === undefined ? '' : String(options.value);
    // A copy dialog has nothing to cancel; Done is the only way out.
    cancelBtn.hidden = options.value !== undefined;
    lastFocus = document.activeElement;
    overlay.hidden = false;
    document.body.classList.add('no-scroll');
    if (!inputEl.hidden) {
      inputEl.focus();
      inputEl.select();
    } else {
      // Cancel is the safe default for a destructive question.
      cancelBtn.focus();
    }
    return new Promise(function (resolve) { resolveFn = resolve; });
  }

  window.KoodbookConfirm = ask;

  // Capture runs before any page handler, so the form never posts unanswered.
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    var message = form.getAttribute('data-confirm');
    if (!message || form.dataset.confirmed === '1') return;
    event.preventDefault();
    event.stopImmediatePropagation();
    var submitter = event.submitter
      || form.querySelector('button[type="submit"], button:not([type]), input[type="submit"]');
    var label = submitter ? (submitter.textContent || submitter.value || '').trim() : '';
    ask(message, label).then(function (ok) {
      if (!ok) return;
      form.dataset.confirmed = '1';
      if (typeof form.requestSubmit === 'function') {
        form.requestSubmit(submitter && submitter.type === 'submit' ? submitter : undefined);
      } else {
        form.submit();
      }
      window.setTimeout(function () { delete form.dataset.confirmed; }, 0);
    });
  }, true);
})();
