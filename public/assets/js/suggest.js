/* Auto-complétion légère pour le formulaire d'édition (§5.6).
   S'attache à tout <input data-suggest="<champ>"> ; data-suggest-sep="&" ou "," pour un champ
   multi-valeurs (on complète le DERNIER terme saisi). Saisie libre conservée : les suggestions ne
   font que proposer des valeurs déjà présentes en base. Zéro dépendance. */
(function () {
  'use strict';

  var JOIN = { '&': ' & ', ',': ', ' };

  function debounce(fn, ms) {
    var t;
    return function () {
      var ctx = this, args = arguments;
      clearTimeout(t);
      t = setTimeout(function () { fn.apply(ctx, args); }, ms);
    };
  }

  function attach(input) {
    var field = input.getAttribute('data-suggest');
    var sep = input.getAttribute('data-suggest-sep') || '';

    var wrap = document.createElement('span');
    wrap.className = 'suggest-wrap';
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);

    var box = document.createElement('ul');
    box.className = 'suggest-box';
    box.setAttribute('role', 'listbox');
    box.hidden = true;
    wrap.appendChild(box);

    input.setAttribute('autocomplete', 'off');

    var items = [], active = -1, ctrl = null;

    function currentText() {
      if (!sep) return input.value.trim();
      var parts = input.value.split(sep);
      return parts[parts.length - 1].trim();
    }

    function apply(value) {
      if (!sep) {
        input.value = value;
      } else {
        var parts = input.value.split(sep).map(function (s) { return s.trim(); });
        parts[parts.length - 1] = value;
        input.value = parts.join(JOIN[sep] || sep);
      }
      hide();
      input.focus();
    }

    function hide() {
      box.hidden = true;
      box.innerHTML = '';
      items = [];
      active = -1;
    }

    function setActive(i) {
      var lis = box.children;
      if (active >= 0 && lis[active]) lis[active].classList.remove('is-active');
      active = i;
      if (active >= 0 && lis[active]) lis[active].classList.add('is-active');
    }

    function render(list) {
      items = list;
      if (!list.length) { hide(); return; }
      box.innerHTML = '';
      list.forEach(function (v, i) {
        var li = document.createElement('li');
        li.className = 'suggest-item';
        li.setAttribute('role', 'option');
        li.textContent = v;
        li.addEventListener('mousedown', function (e) { e.preventDefault(); apply(v); });
        li.addEventListener('mouseenter', function () { setActive(i); });
        box.appendChild(li);
      });
      active = -1;
      box.hidden = false;
    }

    var run = debounce(function () {
      var q = currentText();
      if (q.length < 1) { hide(); return; }
      if (ctrl) ctrl.abort();
      ctrl = new AbortController();
      fetch('/api/suggest?field=' + encodeURIComponent(field) + '&q=' + encodeURIComponent(q),
        { signal: ctrl.signal, headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.ok ? r.json() : []; })
        .then(function (list) { if (Array.isArray(list)) render(list); })
        .catch(function () { /* réseau/annulation : on ignore, la saisie reste libre */ });
    }, 150);

    input.addEventListener('input', run);
    input.addEventListener('keydown', function (e) {
      if (box.hidden) return;
      if (e.key === 'ArrowDown') { e.preventDefault(); setActive(Math.min(active + 1, items.length - 1)); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); setActive(Math.max(active - 1, 0)); }
      else if (e.key === 'Enter' && active >= 0) { e.preventDefault(); apply(items[active]); }
      else if (e.key === 'Escape') { hide(); }
    });
    input.addEventListener('blur', function () { setTimeout(hide, 120); });
  }

  function init() {
    var inputs = document.querySelectorAll('[data-suggest]');
    for (var i = 0; i < inputs.length; i++) attach(inputs[i]);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
