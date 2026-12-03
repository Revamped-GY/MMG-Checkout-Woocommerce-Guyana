(function () {
  'use strict';

  var form = document.getElementById('mmgwc-settings-form');
  if (!form || !window.mmgwcSettings || !window.fetch) {
    return;
  }
  form.classList.add('is-enhanced');

  var prefix = 'woocommerce_mmg_checkout_';
  var savebar = form.querySelector('.mmgwc-savebar');
  var savebarText = document.getElementById('mmgwc-savebar-text');
  var saveButton = form.querySelector('.mmgwc-save');
  var discardButton = form.querySelector('.mmgwc-discard');
  var toast = form.querySelector('.mmgwc-toast');
  var links = Array.prototype.slice.call(form.querySelectorAll('.mmgwc-settings-nav a'));
  var panels = Array.prototype.slice.call(form.querySelectorAll('.mmgwc-panel'));
  var saved = {};
  var busy = false;
  var toastTimer;

  function wrapper(key) {
    return form.querySelector('[data-field="' + key + '"]');
  }

  function controls() {
    return Array.prototype.slice.call(form.elements).filter(function (control) {
      return control.name && control.name.indexOf(prefix) === 0 && !control.disabled;
    });
  }

  function keyOf(control) {
    return control.name.slice(prefix.length);
  }

  function read() {
    var values = {};
    controls().forEach(function (control) {
      if (control.type === 'radio') {
        if (control.checked) {
          values[keyOf(control)] = control.value;
        }
      } else {
        values[keyOf(control)] = control.type === 'checkbox' ? (control.checked ? 'yes' : 'no') : control.value;
      }
    });
    return values;
  }

  function write(values) {
    controls().forEach(function (control) {
      var key = keyOf(control);
      if (!(key in values)) {
        return;
      }
      if (control.type === 'radio') {
        control.checked = control.value === values[key];
      } else if (control.type === 'checkbox') {
        control.checked = values[key] === 'yes';
      } else {
        control.value = values[key];
      }
    });
  }

  function changedKeys() {
    var now = read();
    return Object.keys(now).filter(function (key) {
      return now[key] !== saved[key];
    });
  }

  // Sections

  function showSection(id, focus) {
    var known = panels.some(function (panel) { return panel.dataset.section === id; });
    if (!known) {
      id = panels[0].dataset.section;
    }
    panels.forEach(function (panel) {
      panel.hidden = panel.dataset.section !== id;
    });
    links.forEach(function (link) {
      if (link.hash === '#' + id) {
        link.setAttribute('aria-current', 'page');
      } else {
        link.removeAttribute('aria-current');
      }
    });
    if (focus) {
      document.getElementById('mmgwc-heading-' + id).focus({ preventScroll: true });
      if (form.getBoundingClientRect().top < 0) {
        form.scrollIntoView({ block: 'start' });
      }
    }
  }

  window.addEventListener('hashchange', function () {
    showSection(window.location.hash.slice(1), true);
  });

  // Live and Test tabs

  function selectTab(tab, focus) {
    Array.prototype.forEach.call(tab.parentNode.children, function (other) {
      var selected = other === tab;
      other.setAttribute('aria-selected', selected ? 'true' : 'false');
      other.tabIndex = selected ? 0 : -1;
      document.getElementById(other.getAttribute('aria-controls')).classList.toggle('is-active', selected);
    });
    if (focus) {
      tab.focus();
    }
  }

  Array.prototype.forEach.call(form.querySelectorAll('[role="tablist"]'), function (list) {
    list.addEventListener('click', function (event) {
      var tab = event.target.closest('[role="tab"]');
      if (tab) {
        selectTab(tab);
      }
    });
    list.addEventListener('keydown', function (event) {
      if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
        event.preventDefault();
        var current = event.target.closest('[role="tab"]');
        selectTab(current.nextElementSibling || current.previousElementSibling, true);
      }
    });
  });

  // Saved secrets stay hidden behind a Replace button

  function showSecret(field, state) {
    field.dataset.secret = state;
    field.classList.toggle('is-stored', state === 'stored' || state === 'legacy_plaintext');
  }

  form.addEventListener('click', function (event) {
    var replace = event.target.closest('[data-replace]');
    if (replace) {
      replace.closest('.mmgwc-field').classList.remove('is-stored');
      document.getElementById(replace.dataset.replace).focus();
    }
    var copy = event.target.closest('[data-copy]');
    if (copy) {
      var source = document.getElementById(copy.dataset.copy);
      source.select();
      if (navigator.clipboard) {
        navigator.clipboard.writeText(source.value).then(function () { notify('Copied.'); }, function () { notify('Press Ctrl or Cmd and C to copy.'); });
      } else {
        document.execCommand('copy');
        notify('Copied.');
      }
    }
  });

  // Messages

  function notify(message, failed) {
    window.clearTimeout(toastTimer);
    toast.textContent = message;
    toast.classList.toggle('is-error', !!failed);
    toast.classList.add('is-visible');
    toastTimer = window.setTimeout(function () {
      toast.classList.remove('is-visible');
    }, failed ? 8000 : 3500);
  }

  function setError(key, message) {
    var field = wrapper(key);
    if (!field) {
      return;
    }
    var error = field.querySelector('.mmgwc-error');
    error.textContent = message;
    error.hidden = !message;
    field.classList.toggle('has-error', !!message);
    Array.prototype.forEach.call(field.querySelectorAll('input, select, textarea'), function (control) {
      if (message) {
        control.setAttribute('aria-invalid', 'true');
      } else {
        control.removeAttribute('aria-invalid');
      }
    });
  }

  function showErrors(errors) {
    var keys = Object.keys(errors);
    keys.forEach(function (key) { setError(key, errors[key]); });
    var field = keys.length ? wrapper(keys[0]) : null;
    if (!field) {
      return;
    }
    var section = field.closest('.mmgwc-panel').dataset.section;
    if (window.location.hash.slice(1) !== section) {
      window.history.replaceState(null, '', '#' + section);
    }
    showSection(section);
    var pane = field.closest('.mmgwc-pane');
    if (pane) {
      selectTab(document.getElementById(pane.getAttribute('aria-labelledby')));
    }
    var more = field.closest('details');
    if (more) {
      more.open = true;
    }
    field.classList.remove('is-stored');
    field.querySelector('input:not([type="hidden"]), select, textarea').focus({ preventScroll: true });
    field.scrollIntoView({ block: 'center' });
  }

  function refresh() {
    var dirty = changedKeys().length > 0;
    savebar.classList.toggle('is-visible', dirty);
    savebar.inert = !dirty;

    var now = read();
    var title = form.querySelector('[data-preview="title"]');
    title.textContent = now.title || 'MMG';
    form.querySelector('[data-preview="description"]').textContent = (now.description || '').replace(/<[^>]*>/g, '');
    form.querySelector('[data-preview="checkout_guide_enabled"]').hidden = now.checkout_guide_enabled !== 'yes';
  }

  // Server state after a save or an import. Unsaved edits elsewhere are kept.
  function applyState(state, keep) {
    var values = {};
    Object.keys(state.values).forEach(function (key) {
      if (keep.indexOf(key) === -1) {
        values[key] = state.values[key];
      }
    });
    Object.keys(state.secrets).forEach(function (key) {
      if (keep.indexOf(key) === -1) {
        values[key] = '';
        showSecret(wrapper(key), state.secrets[key]);
      }
    });
    write(values);
    var now = read();
    Object.keys(now).forEach(function (key) {
      if (keep.indexOf(key) === -1) {
        saved[key] = now[key];
      } else {
        saved[key] = key in state.values ? state.values[key].replace(/\r\n/g, '\n') : '';
      }
    });
    form.querySelector('[data-mmgwc-status]').innerHTML = state.statusHtml;
    refresh();
  }

  function post(data) {
    return window.fetch(window.mmgwcSettings.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data }).then(function (response) {
      return response.text().then(function (text) {
        var body;
        try {
          body = JSON.parse(text);
        } catch (error) {
          body = null;
        }
        if (!body || typeof body !== 'object') {
          throw new Error(response.status === 403 ? 'Your session has ended. Reload the page and sign in again.' : 'The server did not answer as expected. Try again.');
        }
        return body;
      });
    }, function () {
      throw new Error('No connection. Your changes are still here, so try again.');
    });
  }

  function setBusy(state) {
    busy = state;
    saveButton.disabled = state;
    discardButton.disabled = state;
    saveButton.textContent = state ? 'Saving' : 'Save changes';
    savebarText.textContent = state ? 'Saving your changes' : 'Unsaved changes';
  }

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    var keys = changedKeys();
    if (busy || !keys.length) {
      return;
    }
    var now = read();
    var data = new FormData();
    data.append('action', 'mmgwc_save_settings');
    data.append('mmgwc_nonce', form.elements.mmgwc_nonce.value);
    data.append('mmgwc_changed', keys.join(','));
    keys.forEach(function (key) {
      var field = wrapper(key);
      var isSwitch = field && field.classList.contains('mmgwc-toggle');
      if (!isSwitch) {
        data.append(prefix + key, now[key]);
      } else if (now[key] === 'yes') {
        data.append(prefix + key, '1');
      }
      setError(key, '');
    });
    setBusy(true);
    post(data).then(function (body) {
      setBusy(false);
      if (body.success) {
        // Anything typed while the request was running is still unsaved.
        var later = read();
        applyState(body.data.state, Object.keys(later).filter(function (key) {
          return later[key] !== now[key];
        }));
        notify(body.data.message);
        return;
      }
      var errors = (body.data && body.data.errors) || {};
      notify(errors._form || (body.data && body.data.message) || 'Nothing was saved. Try again.', true);
      showErrors(errors);
    }).catch(function (error) {
      setBusy(false);
      notify(error.message, true);
    });
  });

  discardButton.addEventListener('click', function () {
    changedKeys().forEach(function (key) { setError(key, ''); });
    write(saved);
    Array.prototype.forEach.call(form.querySelectorAll('[data-secret]'), function (field) {
      showSecret(field, field.dataset.secret);
    });
    refresh();
    notify('Changes discarded.');
  });

  form.addEventListener('input', function (event) {
    if (event.target.name && event.target.name.indexOf(prefix) === 0) {
      setError(keyOf(event.target), '');
    }
    refresh();
  });

  window.addEventListener('beforeunload', function (event) {
    if (changedKeys().length) {
      event.preventDefault();
      event.returnValue = '';
    }
  });

  // MMG ZIP upload

  Array.prototype.forEach.call(form.querySelectorAll('[data-import]'), function (box) {
    var input = box.querySelector('input[type="file"]');
    var message = box.querySelector('.mmgwc-upload-message');

    function upload(file) {
      if (!file || box.classList.contains('is-busy')) {
        return;
      }
      var data = new FormData();
      data.append('action', 'mmgwc_import_package');
      data.append('mmgwc_nonce', box.dataset.nonce);
      data.append('mmgwc_mode', box.dataset.import);
      data.append('mmgwc_zip', file);
      box.classList.add('is-busy');
      message.classList.remove('is-error');
      message.textContent = 'Reading ' + file.name;
      post(data).then(function (body) {
        box.classList.remove('is-busy');
        message.classList.toggle('is-error', !body.success);
        message.textContent = (body.data && body.data.message) || 'The file could not be imported.';
        if (body.success) {
          applyState(body.data.state, changedKeys().filter(function (key) {
            return body.data.fields.indexOf(key) === -1;
          }));
        }
      }).catch(function (error) {
        box.classList.remove('is-busy');
        message.classList.add('is-error');
        message.textContent = error.message;
      });
      input.value = '';
    }

    input.addEventListener('change', function () { upload(input.files[0]); });
    ['dragover', 'dragleave', 'drop'].forEach(function (type) {
      box.addEventListener(type, function (event) {
        event.preventDefault();
        box.classList.toggle('is-over', type === 'dragover');
        if (type === 'drop') {
          upload(event.dataTransfer.files[0]);
        }
      });
    });
  });

  Array.prototype.forEach.call(form.querySelectorAll('[data-secret]'), function (field) {
    showSecret(field, field.dataset.secret);
  });
  saved = read();
  showSection(window.location.hash.slice(1));
  refresh();
}());
