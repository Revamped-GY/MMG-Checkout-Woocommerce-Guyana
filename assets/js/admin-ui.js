/* MMG Checkout admin pages: copy buttons, row menus, confirmations and form helpers. */
(function () {
  'use strict';

  function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) {
      return navigator.clipboard.writeText(text);
    }
    return new Promise(function (resolve, reject) {
      var field = document.createElement('textarea');
      field.value = text;
      field.setAttribute('readonly', '');
      field.style.position = 'fixed';
      field.style.opacity = '0';
      document.body.appendChild(field);
      field.select();
      var done = document.execCommand('copy');
      field.remove();
      if (done) {
        resolve();
      } else {
        reject(new Error('copy'));
      }
    });
  }

  // Copy buttons only work with JavaScript, so they start hidden.
  document.querySelectorAll('[data-mmgwc-copy][hidden]').forEach(function (button) {
    button.hidden = false;
  });

  document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-mmgwc-copy]');
    if (button) {
      event.preventDefault();
      var label = button.dataset.label || button.textContent;
      button.dataset.label = label;
      copyText(button.dataset.mmgwcCopy).then(function () {
        button.textContent = 'Copied';
      }, function () {
        button.textContent = 'Copy failed';
      });
      window.setTimeout(function () {
        button.textContent = label;
      }, 1600);
    }

    // Close row menus when something outside them is clicked.
    document.querySelectorAll('.mmgwc-menu[open]').forEach(function (menu) {
      if (!menu.contains(event.target)) {
        menu.removeAttribute('open');
      }
    });
  });

  // Row menus sit inside scrolling tables, which would cut them off,
  // so an open menu is placed against the window instead.
  function placeMenu(menu) {
    var list = menu.querySelector('.mmgwc-menu-list');
    var summary = menu.querySelector('summary');
    if (!list || !summary) {
      return;
    }
    list.classList.add('is-floating');
    var box = summary.getBoundingClientRect();
    var width = list.offsetWidth;
    var height = list.offsetHeight;
    var left = Math.max(8, Math.min(box.right - width, window.innerWidth - width - 8));
    var top = box.bottom + 4;
    if (top + height > window.innerHeight - 8 && box.top - height - 4 > 8) {
      top = box.top - height - 4;
    }
    list.style.left = left + 'px';
    list.style.top = top + 'px';
  }

  function placeOpenMenus() {
    document.querySelectorAll('.mmgwc-menu[open]').forEach(placeMenu);
  }
  window.addEventListener('scroll', placeOpenMenus, true);
  window.addEventListener('resize', placeOpenMenus);

  // One row menu open at a time.
  document.addEventListener('toggle', function (event) {
    var menu = event.target;
    if (!menu.classList || !menu.classList.contains('mmgwc-menu') || !menu.open) {
      return;
    }
    document.querySelectorAll('.mmgwc-menu[open]').forEach(function (other) {
      if (other !== menu) {
        other.removeAttribute('open');
      }
    });
    placeMenu(menu);
  }, true);

  // Parts only needed without JavaScript.
  document.querySelectorAll('[data-mmgwc-nojs]').forEach(function (element) {
    element.hidden = true;
  });

  document.addEventListener('submit', function (event) {
    var form = event.target;

    // Ask before a destructive action.
    var button = event.submitter || form.querySelector('[data-mmgwc-confirm]');
    if (button && button.dataset.mmgwcConfirm && !window.confirm(button.dataset.mmgwcConfirm)) {
      event.preventDefault();
      return;
    }

    // A second click must not send the form twice.
    if (button && button.hasAttribute('data-mmgwc-once')) {
      button.disabled = true;
    }

    // Copy the current values of a shared filter form into this form's hidden fields.
    var source = form.dataset.mmgwcFilters && document.getElementById(form.dataset.mmgwcFilters);
    if (source) {
      form.querySelectorAll('input[type="hidden"]').forEach(function (field) {
        var match = source.elements.namedItem(field.name);
        if (match && match !== field && typeof match.value === 'string') {
          field.value = match.value;
        }
      });
    }
  });

  // Show fields only when another field has a given value: data-mmgwc-when="field-id=value".
  var conditional = document.querySelectorAll('[data-mmgwc-when]');
  function updateConditional() {
    conditional.forEach(function (element) {
      var rule = element.dataset.mmgwcWhen.split('=');
      var source = document.getElementById(rule[0]);
      if (!source) {
        return;
      }
      var value = source.type === 'checkbox' ? (source.checked ? source.value : '') : source.value;
      element.hidden = value !== rule[1];
    });
  }
  conditional.forEach(function (element) {
    var source = document.getElementById(element.dataset.mmgwcWhen.split('=')[0]);
    if (source) {
      source.addEventListener('change', updateConditional);
    }
  });
  updateConditional();

  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape') {
      return;
    }
    var menu = document.querySelector('.mmgwc-menu[open]');
    if (menu) {
      menu.removeAttribute('open');
      menu.querySelector('summary').focus();
    }
  });
})();
